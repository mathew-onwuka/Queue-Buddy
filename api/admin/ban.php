<?php
/**
 * POST /api/admin/ban.php   (R16, R17, O14)
 *
 * Bans an active entry. Order matters:
 *   1. copy the normalised email and phone into a Ban row FIRST
 *   2. then flip the entry to BANNED and blank its details
 *
 * If we did it the other way round the PII would be gone before the ban could
 * record who it was, and the person could simply rejoin.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/lib/bootstrap.php';

$admin = qb_require_admin();
qb_require_csrf();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    qb_fail(405, 'METHOD_NOT_ALLOWED', 'Use POST.');
}

$in      = qb_input();
$entryId = (int) qb_str($in, 'entry_id');
$reason  = qb_str($in, 'reason');

if ($entryId <= 0) {
    qb_fail(422, 'INVALID_INPUT', 'entry_id is required.');
}
if ($reason === '') {
    $reason = 'No reason given';
}
$reason = mb_substr($reason, 0, 255);

$pdo = qb_db();
$pdo->beginTransaction();

try {
    $st = $pdo->prepare(
        'SELECT entry_id, service_id, ticket_no, status, name, phone_norm, email_norm
           FROM queue_entries WHERE entry_id = ? FOR UPDATE'
    );
    $st->execute([$entryId]);
    $entry = $st->fetch();

    if (!$entry) {
        $pdo->rollBack();
        qb_fail(404, 'NOT_FOUND', 'That ticket no longer exists.');
    }

    // Already banned elsewhere? Return the existing ban, don't stack them.
    if ($entry['status'] === 'BANNED') {
        $pdo->rollBack();
        $find = qb_db()->prepare('SELECT ban_id FROM bans WHERE source_entry_id = ? LIMIT 1');
        $find->execute([$entryId]);
        $banId = $find->fetchColumn();
        qb_json_out(200, ['banned' => true, 'already' => true, 'ban_id' => $banId ? (int) $banId : null]);
    }

    if (!in_array($entry['status'], ['WAITING', 'CALLED'], true)) {
        $pdo->rollBack();
        qb_fail(404, 'NOT_FOUND', 'Only a waiting or called person can be banned.');
    }

    // An entry with no recorded details cannot be banned meaningfully.
    if (($entry['phone_norm'] ?? '') === '' && ($entry['email_norm'] ?? '') === '') {
        $pdo->rollBack();
        qb_fail(409, 'NO_PII', 'This ticket has no contact details to ban.');
    }

    // 1. Record the ban while the details still exist.
    $ins = $pdo->prepare(
        'INSERT INTO bans (service_id, email_norm, phone_norm, reason, issued_by, source_entry_id, created_at)
              VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())'
    );
    $ins->execute([
        (int) $entry['service_id'],
        $entry['email_norm'] ?: null,
        $entry['phone_norm'] ?: null,
        $reason,
        (int) $admin['admin_id'],
        $entryId,
    ]);
    $banId = (int) $pdo->lastInsertId();

    // 2. Remove them from the line and drop the details.
    $up = $pdo->prepare(
        "UPDATE queue_entries
            SET status = 'BANNED',
                banned_at = UTC_TIMESTAMP(),
                left_at = UTC_TIMESTAMP(),
                left_reason = 'banned',
                name = NULL, phone_norm = NULL, email_norm = NULL
          WHERE entry_id = ?"
    );
    $up->execute([$entryId]);

    $pdo->prepare('DELETE FROM push_subscriptions WHERE entry_id = ?')->execute([$entryId]);

    $pdo->commit();
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    // uq_ban_email / uq_ban_phone: that person already has an active ban.
    if ($e->getCode() === '23000') {
        $find = qb_db()->prepare(
            'SELECT ban_id FROM bans
              WHERE service_id = ? AND lifted_at IS NULL
                AND (email_norm = ? OR phone_norm = ?) LIMIT 1'
        );
        $find->execute([
            (int) ($entry['service_id'] ?? 0),
            (string) ($entry['email_norm'] ?? ''),
            (string) ($entry['phone_norm'] ?? ''),
        ]);
        $existingBan = $find->fetchColumn();
        qb_json_out(200, [
            'banned'   => true,
            'already'  => true,
            'ban_id'   => $existingBan ? (int) $existingBan : null,
        ]);
    }

    error_log('[queue-buddy] ban failed: ' . $e->getMessage());
    qb_fail(503, 'SERVICE_UNAVAILABLE', "Can't reach the queue right now.");
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[queue-buddy] ban failed: ' . $e->getMessage());
    qb_fail(503, 'SERVICE_UNAVAILABLE', "Can't reach the queue right now.");
}

qb_json_out(200, [
    'banned'    => true,
    'already'   => false,
    'ban_id'    => $banId,
    'ticket_no' => $entry['ticket_no'],
]);
