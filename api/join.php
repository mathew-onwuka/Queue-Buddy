<?php
/**
 * POST /api/join.php   (R1, R2, R3, R7, R17, R19, R22)
 *
 * The join transaction. Everything that must be true before a place is handed
 * out is checked here, inside one lock:
 *
 *   - the service exists and is open
 *   - the presence code matches (or matched, within the swap grace window)
 *   - this email/phone is not banned
 *   - this email/phone does not already hold an active place
 *   - a seq can be issued without colliding
 *
 * The service row is locked FOR UPDATE, so thirty simultaneous joins queue up
 * and receive 1..30 in order. The unique indexes are the backstop: if this code
 * were ever wrong, MySQL would still refuse a duplicate.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/lib/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    qb_fail(405, 'METHOD_NOT_ALLOWED', 'Use POST.');
}

$in = qb_input();

$serviceKey = qb_str($in, 'service');
$name       = qb_require($in, 'name', 'full name');
$phoneRaw   = qb_require($in, 'phone', 'phone number');
$emailRaw   = qb_require($in, 'email', 'email address');
$codeInput  = qb_require($in, 'presence_code', 'presence code');

// ---- shape validation -----------------------------------------------------
if (!preg_match('/^[A-Za-z0-9 .,\'\-]{2,120}$/u', $name)) {
    qb_fail(422, 'MISSING_DETAILS', 'Please enter your full name.');
}

$phoneNorm = qb_norm_phone($phoneRaw);
if (strlen($phoneNorm) < 10) {
    qb_fail(422, 'MISSING_DETAILS', 'That phone number does not look right.');
}

if (!filter_var($emailRaw, FILTER_VALIDATE_EMAIL)) {
    qb_fail(422, 'MISSING_DETAILS', 'That email address does not look right.');
}
$emailNorm = qb_norm_email($emailRaw);

// ---- service --------------------------------------------------------------
$service = qb_find_service($serviceKey);
if ($service === null) {
    qb_fail(404, 'INVALID_SERVICE', 'That queue does not exist.');
}

$serviceId = (int) $service['service_id'];

if (!(int) $service['is_open']) {
    qb_fail(409, 'QUEUE_CLOSED', 'This queue is closed right now.');
}

// ---- presence code (with swap grace, v5) ----------------------------------
$codeGiven  = strtoupper(preg_replace('/\s+/', '', $codeInput) ?? '');
$codeActive = strtoupper((string) $service['presence_code']);
$codePrev   = strtoupper((string) ($service['presence_prev'] ?? ''));
$prevUntil  = $service['presence_prev_until'] ?? null;

$graceOpen = $prevUntil !== null && strtotime((string) $prevUntil) >= time();

$matches = $codeGiven === $codeActive
    || ($graceOpen && $codePrev !== '' && $codeGiven === $codePrev);

if (!$matches) {
    qb_fail(403, 'PRESENCE_REQUIRED', "Code not recognised — ask staff for today's code.");
}

// ---- ban gate (R17) -------------------------------------------------------
$ban = qb_active_ban($serviceId, $emailNorm, $phoneNorm);
if ($ban !== null) {
    error_log(sprintf(
        '[queue-buddy] join refused, ban_id=%d service=%d at %s',
        $ban['ban_id'],
        $serviceId,
        gmdate('c')
    ));
    qb_fail(403, 'BANNED', 'You are banned from this queue.');
}

$pdo = qb_db();
$day = qb_today();

// ---- the transaction ------------------------------------------------------
$pdo->beginTransaction();

try {
    // Lock the service row. This is the serialisation point for every join.
    $lock = $pdo->prepare('SELECT service_id, next_seq, code FROM services WHERE service_id = ? FOR UPDATE');
    $lock->execute([$serviceId]);
    $locked = $lock->fetch();

    if (!$locked) {
        throw new RuntimeException('service vanished');
    }

    // Duplicate check inside the lock (R3). The unique index is the backstop,
    // but checking here lets us return the existing ticket politely.
    $dup = $pdo->prepare(
        "SELECT ticket_no, seq
           FROM queue_entries
          WHERE service_id = ?
            AND status IN ('WAITING','CALLED')
            AND ( (phone_norm <> '' AND phone_norm = ?)
               OR (email_norm <> '' AND email_norm = ?) )
          LIMIT 1"
    );
    $dup->execute([$serviceId, $phoneNorm, $emailNorm]);
    $existing = $dup->fetch();

    if ($existing) {
        $pdo->rollBack();
        $pos = qb_position($serviceId, (int) $existing['seq']);
        qb_fail(409, 'ALREADY_IN_QUEUE', 'You already hold a place in this queue.', [
            'ticket_no' => $existing['ticket_no'],
            'position'  => $pos['position'],
            'ahead'     => $pos['ahead'],
        ]);
    }

    // Re-read the ban inside the transaction (invariant 4) so a ban committed
    // a moment ago still refuses this join.
    $banCheck = $pdo->prepare(
        "SELECT ban_id FROM bans
          WHERE service_id = ? AND lifted_at IS NULL
            AND ( (email_norm <> '' AND email_norm = ?)
               OR (phone_norm <> '' AND phone_norm = ?) )
          LIMIT 1"
    );
    $banCheck->execute([$serviceId, $emailNorm, $phoneNorm]);
    if ($banCheck->fetch()) {
        $pdo->rollBack();
        qb_fail(403, 'BANNED', 'You are banned from this queue.');
    }

    // Issue the sequence number.
    $seq      = (int) $locked['next_seq'];
    $ticketNo = qb_ticket_no((string) $locked['code'], $seq);

    $ins = $pdo->prepare(
        'INSERT INTO queue_entries
            (service_id, day, seq, ticket_no, name, phone_norm, email_norm, status, joined_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, \'WAITING\', UTC_TIMESTAMP())'
    );
    $ins->execute([$serviceId, $day, $seq, $ticketNo, $name, $phoneNorm, $emailNorm]);

    $entryId = (int) $pdo->lastInsertId();

    $bump = $pdo->prepare('UPDATE services SET next_seq = next_seq + 1 WHERE service_id = ?');
    $bump->execute([$serviceId]);

    $pdo->commit();
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    // 23000 = integrity constraint violation. A duplicate here means the
    // race lost; report it as "already in queue" if we can find the row.
    if ($e->getCode() === '23000') {
        $dup = $pdo->prepare(
            "SELECT ticket_no, seq FROM queue_entries
              WHERE service_id = ? AND status IN ('WAITING','CALLED')
                AND ( (phone_norm <> '' AND phone_norm = ?)
                   OR (email_norm <> '' AND email_norm = ?) )
              LIMIT 1"
        );
        $dup->execute([$serviceId, $phoneNorm, $emailNorm]);
        $existing = $dup->fetch();

        if ($existing) {
            $pos = qb_position($serviceId, (int) $existing['seq']);
            qb_fail(409, 'ALREADY_IN_QUEUE', 'You already hold a place in this queue.', [
                'ticket_no' => $existing['ticket_no'],
                'position'  => $pos['position'],
                'ahead'     => $pos['ahead'],
            ]);
        }
    }

    error_log('[queue-buddy] join failed: ' . $e->getMessage());
    qb_fail(503, 'SERVICE_UNAVAILABLE', "Can't reach the queue right now.");
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[queue-buddy] join failed: ' . $e->getMessage());
    qb_fail(503, 'SERVICE_UNAVAILABLE', "Can't reach the queue right now.");
}

$pos      = qb_position($serviceId, $seq);
$waiting  = qb_waiting_count($serviceId);
$serving  = qb_now_serving($serviceId);

qb_json_out(201, [
    'ticket_no'     => $ticketNo,
    'entry_id'      => $entryId,
    'position'      => $pos['position'],
    'ahead'         => $pos['ahead'],
    'waiting_count' => $waiting,
    'now_serving'   => $serving['ticket_no'] ?? null,
    'status'        => 'WAITING',
    'service'       => [
        'code' => $service['code'],
        'name' => $service['name'],
    ],
]);
