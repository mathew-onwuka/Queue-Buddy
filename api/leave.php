<?php
/**
 * POST /api/leave.php   (R6)
 *
 * A ticket number alone cannot remove somebody — the last four digits of the
 * phone given at join must match (O1). Repeat calls are harmless.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/lib/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    qb_fail(405, 'METHOD_NOT_ALLOWED', 'Use POST.');
}

$in = qb_input();

$serviceKey  = qb_str($in, 'service');
$ticketNo    = strtoupper(preg_replace('/\s+/', '', qb_str($in, 'ticket')) ?? '');
$phoneLast4  = preg_replace('/\D+/', '', qb_str($in, 'phone_last4')) ?? '';

if ($serviceKey === '' || $ticketNo === '') {
    qb_fail(422, 'INVALID_INPUT', 'Provide service and ticket.');
}

$service = qb_find_service($serviceKey);
if ($service === null) {
    qb_fail(404, 'INVALID_SERVICE', 'That queue does not exist.');
}

$serviceId = (int) $service['service_id'];
$pdo       = qb_db();

$st = $pdo->prepare(
    'SELECT entry_id, seq, ticket_no, status, phone_norm
       FROM queue_entries
      WHERE service_id = ? AND day = ? AND ticket_no = ?
      LIMIT 1'
);
$st->execute([$serviceId, qb_today(), $ticketNo]);
$entry = $st->fetch();

if (!$entry) {
    qb_fail(404, 'TICKET_NOT_FOUND', 'That ticket is not in this queue today.');
}

// Already finished? Harmless, report the idempotent result.
if (!in_array($entry['status'], ['WAITING', 'CALLED'], true)) {
    qb_json_out(200, [
        'left'          => true,
        'already'       => true,
        'waiting_count' => qb_waiting_count($serviceId),
        'message'       => 'You are no longer in the queue.',
    ]);
}

// Confirmation.
if (strlen($phoneLast4) !== 4 || !str_ends_with((string) $entry['phone_norm'], $phoneLast4)) {
    qb_fail(403, 'WRONG_CONFIRMATION', 'Confirmation failed — you are still in the queue.');
}

$pdo->beginTransaction();
try {
    $up = $pdo->prepare(
        "UPDATE queue_entries
            SET status = 'LEFT', left_at = UTC_TIMESTAMP(), left_reason = 'left'
          WHERE entry_id = ? AND status IN ('WAITING','CALLED')"
    );
    $up->execute([(int) $entry['entry_id']]);

    if ($up->rowCount() === 0) {
        // Raced with a call-next or check-in. Re-read and answer honestly.
        $pdo->commit();
        qb_json_out(200, [
            'left'          => true,
            'already'       => true,
            'waiting_count' => qb_waiting_count($serviceId),
            'message'       => 'You are no longer in the queue.',
        ]);
    }

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[queue-buddy] leave failed: ' . $e->getMessage());
    qb_fail(503, 'SERVICE_UNAVAILABLE', "Can't reach the queue right now.");
}

qb_json_out(200, [
    'left'          => true,
    'already'       => false,
    'waiting_count' => qb_waiting_count($serviceId),
]);
