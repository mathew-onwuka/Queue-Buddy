<?php
/**
 * GET /api/queue.php?service=CB   (public queue view)
 *
 * Just the numbers the board shows: how many are waiting, who is being served,
 * whether the queue is open. No personal data of any kind.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/lib/bootstrap.php';

$serviceKey = qb_str($_GET, 'service');

$service = qb_find_service($serviceKey);
if ($service === null) {
    qb_fail(404, 'INVALID_SERVICE', 'That queue does not exist.');
}

$serviceId = (int) $service['service_id'];
$serving   = qb_now_serving($serviceId);
$waiting   = qb_waiting_count($serviceId);

qb_json_out(200, [
    'service'       => [
        'service_id' => $serviceId,
        'code'       => $service['code'],
        'name'       => $service['name'],
        'location'   => $service['location'],
        'is_open'    => (bool) $service['is_open'],
    ],
    'waiting_count' => $waiting,
    'now_serving'   => $serving['ticket_no'] ?? null,
    'next_ticket'   => qb_ticket_no((string) $service['code'], (int) $service['next_seq']),
    'as_of'         => gmdate('c'),
]);
