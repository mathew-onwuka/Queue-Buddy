<?php
/**
 * GET  /api/admin/services.php        list every queue with its presence code
 * POST /api/admin/services.php        create a queue
 *
 * Phase2 v5. Creating a queue is the ONLY way a presence code is born now —
 * there is no installer field for it. The code is generated inside the insert
 * and returned so the dashboard can show it straight away.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/lib/bootstrap.php';

$admin = qb_require_admin();
$pdo   = qb_db();
$day   = qb_today();

// ---------------------------------------------------------------------------
// List
// ---------------------------------------------------------------------------
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $rows = $pdo->query('SELECT * FROM services ORDER BY created_at ASC')->fetchAll();

    $out = [];
    foreach ($rows as $s) {
        $sid = (int) $s['service_id'];

        $waiting = qb_waiting_count($sid);
        $serving = qb_now_serving($sid);

        $servedSt = $pdo->prepare(
            "SELECT COUNT(*) FROM queue_entries WHERE service_id = ? AND day = ? AND status = 'SERVED'"
        );
        $servedSt->execute([$sid, $day]);

        $graceActive = $s['presence_prev_until'] !== null
            && strtotime((string) $s['presence_prev_until']) >= time();

        $out[] = [
            'service_id'    => $sid,
            'name'          => $s['name'],
            'code'          => $s['code'],
            'location'      => $s['location'],
            'description'   => $s['description'],
            'avg_minutes'   => (int) $s['avg_service_minutes'],
            'is_open'       => (bool) $s['is_open'],
            'presence_code' => $s['presence_code'],
            'grace_active'  => $graceActive,
            'grace_until'   => $graceActive ? $s['presence_prev_until'] : null,
            'rotated_at'    => $s['presence_updated_at'],
            'waiting_count' => $waiting,
            'now_serving'   => $serving['ticket_no'] ?? null,
            'served_today'  => (int) $servedSt->fetchColumn(),
        ];
    }

    qb_json_out(200, [
        'services'   => $out,
        'csrf_token' => qb_csrf_token(),
        'as_of'      => gmdate('c'),
    ]);
}

// ---------------------------------------------------------------------------
// Create
// ---------------------------------------------------------------------------
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    qb_fail(405, 'METHOD_NOT_ALLOWED', 'Use GET or POST.');
}

qb_require_csrf();

$in = qb_input();

$name     = qb_require($in, 'name', 'queue name');
$code     = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', qb_str($in, 'code')) ?? '');
$location = qb_str($in, 'location');
$desc     = qb_str($in, 'description');
$avgMin   = (int) (qb_str($in, 'avg_minutes') ?: '10');

if (!preg_match('/^[A-Z0-9]{2,8}$/', $code)) {
    qb_fail(422, 'INVALID_INPUT', 'Ticket prefix must be 2 to 8 letters or digits.');
}
if ($avgMin < 1 || $avgMin > 240) {
    $avgMin = 10;
}

// Duplicate prefix check.
$dup = $pdo->prepare('SELECT service_id FROM services WHERE code = ? LIMIT 1');
$dup->execute([$code]);
if ($dup->fetchColumn()) {
    qb_fail(409, 'DUPLICATE_CODE', 'Another queue already uses that prefix.');
}

// The presence code is generated here and nowhere else.
$presenceCode = qb_generate_presence_code($code);

$ins = $pdo->prepare(
    'INSERT INTO services (name, code, location, description, avg_service_minutes, presence_code, is_open)
          VALUES (?, ?, ?, ?, ?, ?, 1)'
);
$ins->execute([
    mb_substr($name, 0, 120),
    $code,
    $location !== '' ? mb_substr($location, 0, 160) : null,
    $desc !== '' ? mb_substr($desc, 0, 255) : null,
    $avgMin,
    $presenceCode,
]);

$serviceId = (int) $pdo->lastInsertId();

qb_json_out(201, [
    'service' => [
        'service_id'    => $serviceId,
        'name'          => $name,
        'code'          => $code,
        'location'      => $location,
        'avg_minutes'   => $avgMin,
        'is_open'       => true,
        'presence_code' => $presenceCode,
    ],
    'presence_code' => $presenceCode,
    'message'       => 'Queue created. Presence code generated automatically.',
]);
