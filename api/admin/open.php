<?php
/**
 * POST /api/admin/open.php   (R7, O6)
 *
 * Manual open/close toggle. The first mechanism from the brief; opening hours
 * as a second mechanism are deferred.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/lib/bootstrap.php';

qb_require_admin();
qb_require_csrf();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    qb_fail(405, 'METHOD_NOT_ALLOWED', 'Use POST.');
}

$in         = qb_input();
$serviceKey = qb_str($in, 'service');
$isOpenRaw  = $in['is_open'] ?? null;

if ($isOpenRaw === null) {
    qb_fail(422, 'INVALID_INPUT', 'is_open is required.');
}

$isOpen = filter_var($isOpenRaw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
if ($isOpen === null) {
    qb_fail(422, 'INVALID_INPUT', 'is_open must be true or false.');
}

$service = qb_find_service($serviceKey);
if ($service === null) {
    qb_fail(404, 'INVALID_SERVICE', 'That queue does not exist.');
}

$up = qb_db()->prepare('UPDATE services SET is_open = ? WHERE service_id = ?');
$up->execute([$isOpen ? 1 : 0, (int) $service['service_id']]);

qb_json_out(200, [
    'service' => $service['code'],
    'is_open' => $isOpen,
]);
