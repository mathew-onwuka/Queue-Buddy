<?php
/**
 * POST /api/admin/recall.php   (O16)
 *
 * Re-send the alert for whoever is currently CALLED. Useful when the person
 * missed the first call or their phone was asleep. Does not change any state.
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

$st = qb_db()->prepare(
    "SELECT entry_id, ticket_no, name
       FROM queue_entries
      WHERE service_id = ? AND day = ? AND status = 'CALLED'
      ORDER BY seq ASC LIMIT 1"
);
$st->execute([$serviceId, $day]);
$serving = $st->fetch();

if (!$serving) {
    qb_fail(409, 'NOTHING_CALLED', 'Nobody is currently being called.');
}

$pushResult = ['sent' => 0, 'failed' => 0, 'dropped' => 0];
if (is_file(__DIR__ . '/../../lib/push.php')) {
    try {
        require_once __DIR__ . '/../../lib/push.php';
        if (function_exists('qb_push_call')) {
            $pushResult = qb_push_call((int) $serving['entry_id'], (string) $serving['ticket_no'], (string) $service['name']);
        }
    } catch (Throwable $e) {
        error_log('[queue-buddy] recall push error: ' . $e->getMessage());
    }
}

qb_json_out(200, [
    'recalled' => [
        'entry_id'  => (int) $serving['entry_id'],
        'ticket_no' => $serving['ticket_no'],
        'name'      => $serving['name'],
    ],
    'push' => $pushResult,
]);
