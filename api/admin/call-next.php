<?php
/**
 * POST /api/admin/call-next.php   (R14, R9, R10)
 *
 * Moves the front WAITING entry to CALLED and makes it now-serving.
 *
 * Deliberately not idempotent: two taps mean two calls, which is what staff
 * expect from a "next" button. The dashboard disables the button in flight, and
 * recall is available inside the grace window if a mistake was made.
 *
 * The push dispatch happens AFTER the commit, so a slow or dead push endpoint
 * can never hold the transaction or delay the call.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/lib/bootstrap.php';

qb_require_admin();
qb_require_csrf();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    qb_fail(405, 'METHOD_NOT_ALLOWED', 'Use POST.');
}

$serviceKey = qb_str(qb_input(), 'service');

$service = qb_find_service($serviceKey);
if ($service === null) {
    qb_fail(404, 'INVALID_SERVICE', 'That queue does not exist.');
}

$serviceId = (int) $service['service_id'];
$day       = qb_today();
$pdo       = qb_db();

$pdo->beginTransaction();

try {
    // Serialise call-next against joins and other calls.
    $lock = $pdo->prepare('SELECT service_id FROM services WHERE service_id = ? FOR UPDATE');
    $lock->execute([$serviceId]);

    // Disallow a second call while somebody is still being served; staff must
    // check in, mark no-show or recall first. This keeps "now serving" honest.
    $cur = $pdo->prepare(
        "SELECT ticket_no FROM queue_entries
          WHERE service_id = ? AND day = ? AND status = 'CALLED' LIMIT 1"
    );
    $cur->execute([$serviceId, $day]);
    $alreadyCalled = $cur->fetchColumn();

    if ($alreadyCalled !== false) {
        $pdo->rollBack();
        qb_fail(409, 'ALREADY_CALLED', "{$alreadyCalled} is still at the desk. Check them in or mark no-show first.", [
            'called' => $alreadyCalled,
        ]);
    }

    $front = $pdo->prepare(
        "SELECT entry_id, ticket_no, name, seq
           FROM queue_entries
          WHERE service_id = ? AND day = ? AND status = 'WAITING'
          ORDER BY seq ASC
          LIMIT 1 FOR UPDATE"
    );
    $front->execute([$serviceId, $day]);
    $next = $front->fetch();

    if (!$next) {
        $pdo->rollBack();
        qb_fail(409, 'QUEUE_EMPTY', 'Nobody is waiting.');
    }

    $up = $pdo->prepare(
        "UPDATE queue_entries
            SET status = 'CALLED', called_at = UTC_TIMESTAMP()
          WHERE entry_id = ? AND status = 'WAITING'"
    );
    $up->execute([(int) $next['entry_id']]);

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[queue-buddy] call-next failed: ' . $e->getMessage());
    qb_fail(503, 'SERVICE_UNAVAILABLE', "Can't reach the queue right now.");
}

// ---- push dispatch, after the commit, never blocking the result -----------
$pushResult = ['sent' => 0, 'failed' => 0, 'dropped' => 0];
if (is_file(__DIR__ . '/../../lib/push.php')) {
    try {
        require_once __DIR__ . '/../../lib/push.php';
        if (function_exists('qb_push_call')) {
            $pushResult = qb_push_call((int) $next['entry_id'], (string) $next['ticket_no'], (string) $service['name']);
        }
    } catch (Throwable $e) {
        error_log('[queue-buddy] push dispatch error: ' . $e->getMessage());
    }
}

qb_json_out(200, [
    'called' => [
        'entry_id'  => (int) $next['entry_id'],
        'ticket_no' => $next['ticket_no'],
        'name'      => $next['name'],
        'seq'       => (int) $next['seq'],
    ],
    'push'   => $pushResult,
]);
