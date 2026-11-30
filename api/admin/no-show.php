<?php
/**
 * POST /api/admin/no-show.php   (E18, O16)
 *
 * CALLED -> LEFT because the person never turned up. The line advances and the
 * details are purged the same way a served ticket's are.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/lib/bootstrap.php';

qb_require_admin();
qb_require_csrf();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    qb_fail(405, 'METHOD_NOT_ALLOWED', 'Use POST.');
}

$entryId = (int) qb_str(qb_input(), 'entry_id');
if ($entryId <= 0) {
    qb_fail(422, 'INVALID_INPUT', 'entry_id is required.');
}

$pdo = qb_db();
$pdo->beginTransaction();

try {
    $st = $pdo->prepare('SELECT entry_id, ticket_no, status FROM queue_entries WHERE entry_id = ? FOR UPDATE');
    $st->execute([$entryId]);
    $entry = $st->fetch();

    if (!$entry) {
        $pdo->rollBack();
        qb_fail(404, 'NOT_FOUND', 'That ticket no longer exists.');
    }

    if ($entry['status'] !== 'CALLED') {
        $pdo->rollBack();
        qb_fail(409, 'NOT_CALLED', 'Only a called ticket can be marked no-show.', [
            'status' => $entry['status'],
        ]);
    }

    $up = $pdo->prepare(
        "UPDATE queue_entries
            SET status = 'LEFT',
                left_at = UTC_TIMESTAMP(),
                left_reason = 'no_show',
                name = NULL, phone_norm = NULL, email_norm = NULL
          WHERE entry_id = ? AND status = 'CALLED'"
    );
    $up->execute([$entryId]);

    $pdo->prepare('DELETE FROM push_subscriptions WHERE entry_id = ?')->execute([$entryId]);

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[queue-buddy] no-show failed: ' . $e->getMessage());
    qb_fail(503, 'SERVICE_UNAVAILABLE', "Can't reach the queue right now.");
}

qb_json_out(200, [
    'entry_id'  => $entryId,
    'ticket_no' => $entry['ticket_no'],
    'status'    => 'LEFT',
    'reason'    => 'no_show',
]);
