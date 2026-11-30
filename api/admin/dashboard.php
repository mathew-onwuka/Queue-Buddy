<?php
/**
 * GET /api/admin/dashboard.php?service=CB   (R13)
 *
 * The full active queue with details, positions and the day's summary. This is
 * the only endpoint that returns personal data, and it requires a session.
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
$day       = qb_today();
$pdo       = qb_db();

// Active entries, ordered by position. Position is derived, not stored, so we
// rank the WAITING rows in order and pull CALLED out separately.
$st = $pdo->prepare(
    "SELECT entry_id, seq, ticket_no, name, phone_norm, email_norm,
            status, joined_at, called_at, left_reason
       FROM queue_entries
      WHERE service_id = ? AND day = ? AND status IN ('WAITING','CALLED')
      ORDER BY seq ASC"
);
$st->execute([$serviceId, $day]);
$rows = $st->fetchAll();

$active = [];
$rank   = 0;

foreach ($rows as $row) {
    $isWaiting = $row['status'] === 'WAITING';
    if ($isWaiting) {
        $rank++;
    }

    $active[] = [
        'entry_id'    => (int) $row['entry_id'],
        'ticket_no'   => $row['ticket_no'],
        'seq'         => (int) $row['seq'],
        'position'    => $isWaiting ? $rank : 0,
        'status'      => $row['status'],
        'name'        => $row['name'],
        'phone'       => $row['phone_norm'],
        'email'       => $row['email_norm'],
        'joined_at'   => $row['joined_at'],
        'called_at'   => $row['called_at'],
        'left_reason' => $row['left_reason'],
    ];
}

// Today's outcome counts.
$sumSt = $pdo->prepare(
    "SELECT status, COUNT(*) AS n
       FROM queue_entries
      WHERE service_id = ? AND day = ?
      GROUP BY status"
);
$sumSt->execute([$serviceId, $day]);

$summary = ['WAITING' => 0, 'CALLED' => 0, 'SERVED' => 0, 'LEFT' => 0, 'BANNED' => 0];
foreach ($sumSt->fetchAll() as $r) {
    $summary[$r['status']] = (int) $r['n'];
}

$serving = null;
foreach ($active as $a) {
    if ($a['status'] === 'CALLED') {
        $serving = $a['ticket_no'];
        break;
    }
}

qb_json_out(200, [
    'service' => [
        'service_id'    => $serviceId,
        'code'          => $service['code'],
        'name'          => $service['name'],
        'is_open'       => (bool) $service['is_open'],
        'presence_code' => $service['presence_code'],
    ],
    'now_serving' => $serving,
    'active'      => $active,
    'summary'     => $summary,
    'csrf_token'  => qb_csrf_token(),
    'as_of'       => gmdate('c'),
]);
