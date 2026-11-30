<?php
/**
 * POST /api/admin/check-in.php   (R15, invariant 5)
 *
 * CALLED -> SERVED. The important part is what happens in the SAME commit:
 *   - name, phone and email are blanked on the entry
 *   - every push subscription for that entry is deleted
 *
 * After this returns, a query for served rows holding PII must return zero.
 * That is the whole privacy promise, and it is one transaction, not a job.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/lib/bootstrap.php';

qb_require_admin();
qb_require_csrf();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    qb_fail(405, 'METHOD_NOT_ALLOWED', 'Use POST.');
}

$in      = qb_input();
$entryId = (int) qb_str($in, 'entry_id');

if ($entryId <= 0) {
    qb_fail(422, 'INVALID_INPUT', 'entry_id is required.');
}

$pdo = qb_db();
$pdo->beginTransaction();

try {
    $st = $pdo->prepare(
        'SELECT entry_id, service_id, ticket_no, status
           FROM queue_entries WHERE entry_id = ? FOR UPDATE'
    );
    $st->execute([$entryId]);
    $entry = $st->fetch();

    if (!$entry) {
        $pdo->rollBack();
        qb_fail(404, 'NOT_FOUND', 'That ticket no longer exists.');
    }

    if ($entry['status'] !== 'CALLED') {
        $pdo->rollBack();
        qb_fail(409, 'NOT_CALLED', 'Call them first — only a called ticket can be checked in.', [
            'status' => $entry['status'],
        ]);
    }

    // Flip the state AND purge the details, one statement, one commit.
    $up = $pdo->prepare(
        "UPDATE queue_entries
            SET status = 'SERVED',
                served_at = UTC_TIMESTAMP(),
                name = NULL,
                phone_norm = NULL,
                email_norm = NULL
          WHERE entry_id = ? AND status = 'CALLED'"
    );
    $up->execute([$entryId]);

    // Subscriptions die with the details.
    $del = $pdo->prepare('DELETE FROM push_subscriptions WHERE entry_id = ?');
    $del->execute([$entryId]);

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[queue-buddy] check-in failed: ' . $e->getMessage());
    qb_fail(503, 'SERVICE_UNAVAILABLE', "Can't reach the queue right now.");
}

qb_json_out(200, [
    'entry_id'  => $entryId,
    'ticket_no' => $entry['ticket_no'],
    'status'    => 'SERVED',
    'purged'    => true,
]);
