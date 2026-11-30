<?php
/**
 * GET /api/admin/bans.php?service=CB   (R16, R18, O14)
 *
 * Active and lifted bans with their audit trail. Admin-readable only.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/lib/bootstrap.php';

qb_require_admin();

$serviceKey = qb_str($_GET, 'service');

$service = qb_find_service($serviceKey);
if ($service === null) {
    qb_fail(404, 'INVALID_SERVICE', 'That queue does not exist.');
}

$serviceId = (int) $service['service_id'];

$st = qb_db()->prepare(
    "SELECT b.ban_id, b.email_norm, b.phone_norm, b.reason,
            b.created_at, b.lifted_at, b.source_entry_id,
            ia.username AS issued_by_name,
            la.username AS lifted_by_name
       FROM bans b
       LEFT JOIN admins ia ON ia.admin_id = b.issued_by
       LEFT JOIN admins la ON la.admin_id = b.lifted_by
      WHERE b.service_id = ?
      ORDER BY (b.lifted_at IS NOT NULL) ASC, b.created_at DESC"
);
$st->execute([$serviceId]);
$rows = $st->fetchAll();

$active = [];
$lifted = [];

foreach ($rows as $r) {
    $item = [
        'ban_id'         => (int) $r['ban_id'],
        'email'          => $r['email_norm'],
        'phone'          => $r['phone_norm'],
        'reason'         => $r['reason'],
        'created_at'     => $r['created_at'],
        'lifted_at'      => $r['lifted_at'],
        'issued_by'      => $r['issued_by_name'] ?? 'unknown',
        'lifted_by'      => $r['lifted_by_name'] ?? null,
        'source_entry_id'=> $r['source_entry_id'] !== null ? (int) $r['source_entry_id'] : null,
    ];

    if ($r['lifted_at'] === null) {
        $active[] = $item;
    } else {
        $lifted[] = $item;
    }
}

qb_json_out(200, [
    'service'      => ['code' => $service['code'], 'name' => $service['name']],
    'active_bans'  => $active,
    'lifted_bans'  => $lifted,
    'csrf_token'   => qb_csrf_token(),
]);
