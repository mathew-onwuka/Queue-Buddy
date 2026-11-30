<?php
/**
 * POST /api/admin/presence.php   (R19, Phase2 v5)
 *
 * Rotates or overrides a service's presence code.
 *
 * Two behaviours, both from the v5 requirement:
 *   - no supplied code  -> generate the next automatic one
 *   - supplied code     -> use it as a manual override
 *
 * In both cases the outgoing code keeps working for the grace window
 * (policy: presence_grace_seconds, default 60) so somebody halfway through the
 * join form is not thrown out.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/lib/bootstrap.php';

$admin = qb_require_admin();
qb_require_csrf();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    qb_fail(405, 'METHOD_NOT_ALLOWED', 'Use POST.');
}

$in         = qb_input();
$serviceKey = qb_str($in, 'service');
$override   = strtoupper(preg_replace('/\s+/', '', qb_str($in, 'code')) ?? '');

$service = qb_find_service($serviceKey);
if ($service === null) {
    qb_fail(404, 'INVALID_SERVICE', 'That queue does not exist.');
}

$serviceId = (int) $service['service_id'];
$current   = (string) $service['presence_code'];

if ($override !== '') {
    // A manual override still has to be a sane corridor code.
    if (!preg_match('/^[A-Z0-9\-]{4,16}$/', $override)) {
        qb_fail(422, 'WEAK_CODE', 'Use 4 to 16 letters, digits or dashes.');
    }
    $newCode = $override;
} else {
    $newCode = qb_next_presence_code((string) $service['code'], $current);
}

if ($newCode === $current) {
    qb_fail(422, 'WEAK_CODE', 'That is already the current code.');
}

$grace = qb_policy_int('presence_grace_seconds');
if ($grace < 0) {
    $grace = 0;
}

$up = qb_db()->prepare(
    'UPDATE services
        SET presence_prev       = ?,
            presence_prev_until = DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? SECOND),
            presence_code       = ?,
            presence_updated_at = UTC_TIMESTAMP()
      WHERE service_id = ?'
);
$up->execute([$current, $grace, $newCode, $serviceId]);

qb_json_out(200, [
    'rotated'      => true,
    'service'      => ['code' => $service['code'], 'name' => $service['name']],
    'previous'     => $current,
    'presence_code'=> $newCode,
    'grace_seconds'=> $grace,
    'overridden'   => $override !== '',
]);
