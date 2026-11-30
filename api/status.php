<?php
/**
 * GET /api/status.php?service=CB&ticket=CB-014   (R5)
 *
 * Live position for one ticket, readable from any device with no login.
 * Returns position, ahead, waiting count and now-serving — and never another
 * person's name, phone or email.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/lib/bootstrap.php';

$serviceKey = qb_str($_GET, 'service');
$ticketNo   = qb_str($_GET, 'ticket');

if ($serviceKey === '' || $ticketNo === '') {
    qb_fail(422, 'INVALID_INPUT', 'Provide service and ticket.');
}

$service = qb_find_service($serviceKey);
if ($service === null) {
    qb_fail(404, 'INVALID_SERVICE', 'That queue does not exist.');
}

$serviceId = (int) $service['service_id'];
$ticketNo  = strtoupper(preg_replace('/\s+/', '', $ticketNo) ?? '');

$st = qb_db()->prepare(
    'SELECT entry_id, seq, ticket_no, status, joined_at, called_at, served_at, left_at
       FROM queue_entries
      WHERE service_id = ? AND day = ? AND ticket_no = ?
      LIMIT 1'
);
$st->execute([$serviceId, qb_today(), $ticketNo]);
$entry = $st->fetch();

if (!$entry) {
    qb_fail(404, 'TICKET_NOT_FOUND', 'That ticket is not in this queue today.');
}

$status = (string) $entry['status'];
$pos    = ['position' => null, 'ahead' => null];

if ($status === 'WAITING') {
    $pos = qb_position($serviceId, (int) $entry['seq']);
} elseif ($status === 'CALLED') {
    $pos = ['position' => 0, 'ahead' => 0];
}

$waiting = qb_waiting_count($serviceId);
$serving = qb_now_serving($serviceId);

// ---- estimate (S1) --------------------------------------------------------
$estWait  = null;
$policy   = qb_policy_all();
$avgMin   = (int) ($policy['est_wait_fallback_min'] ?? 10);

$avgSt = qb_db()->prepare(
    "SELECT AVG(TIMESTAMPDIFF(MINUTE, called_at, served_at)) AS avg_min
       FROM queue_entries
      WHERE service_id = ? AND status = 'SERVED'
        AND served_at IS NOT NULL AND called_at IS NOT NULL
        AND served_at >= (UTC_TIMESTAMP() - INTERVAL 1 DAY)"
);
$avgSt->execute([$serviceId]);
$measured = $avgSt->fetchColumn();

if ($measured !== null && (float) $measured > 0) {
    $avgMin = max(1, (int) round((float) $measured));
} elseif (!empty($service['avg_service_minutes'])) {
    $avgMin = max(1, (int) $service['avg_service_minutes']);
}

if ($status === 'WAITING' && $pos['ahead'] !== null) {
    $estWait = (int) $pos['ahead'] * $avgMin;
}

qb_json_out(200, [
    'ticket_no'     => $entry['ticket_no'],
    'status'        => $status,
    'position'      => $pos['position'],
    'ahead'         => $pos['ahead'],
    'waiting_count' => $waiting,
    'now_serving'   => $serving['ticket_no'] ?? null,
    'est_wait_min'  => $estWait,
    'est_avg_min'   => $avgMin,
    'is_open'       => (bool) $service['is_open'],
    'joined_at'     => $entry['joined_at'],
    'called_at'     => $entry['called_at'],
    'updated_at'    => gmdate('c'),
]);
