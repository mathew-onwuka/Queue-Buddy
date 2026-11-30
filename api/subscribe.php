<?php
/**
 * POST /api/subscribe.php   (R10, R11)
 *
 * Stores a browser push subscription against a live ticket. Idempotent per
 * endpoint + ticket, and deleted in the same transaction that purges PII, so a
 * served ticket can never be pushed to.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/lib/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    qb_fail(405, 'METHOD_NOT_ALLOWED', 'Use POST.');
}

$in = qb_input();

$serviceKey = qb_str($in, 'service');
$ticketNo   = strtoupper(preg_replace('/\s+/', '', qb_str($in, 'ticket')) ?? '');
$sub        = $in['subscription'] ?? null;

if ($serviceKey === '' || $ticketNo === '') {
    qb_fail(422, 'INVALID_INPUT', 'Provide service and ticket.');
}

if (!is_array($sub)) {
    qb_fail(422, 'INVALID_SUBSCRIPTION', 'Missing subscription object.');
}

$endpoint = trim((string) ($sub['endpoint'] ?? ''));
$keys     = $sub['keys'] ?? null;
$p256dh   = is_array($keys) ? trim((string) ($keys['p256dh'] ?? '')) : '';
$auth     = is_array($keys) ? trim((string) ($keys['auth'] ?? '')) : '';

if (!str_starts_with($endpoint, 'https://') || strlen($endpoint) > 500) {
    qb_fail(422, 'INVALID_SUBSCRIPTION', 'Unrecognised push endpoint.');
}
if ($p256dh === '' || $auth === '') {
    qb_fail(422, 'INVALID_SUBSCRIPTION', 'Subscription keys are missing.');
}

$service = qb_find_service($serviceKey);
if ($service === null) {
    qb_fail(404, 'INVALID_SERVICE', 'That queue does not exist.');
}

$serviceId = (int) $service['service_id'];
$pdo       = qb_db();

$st = $pdo->prepare(
    'SELECT entry_id, status FROM queue_entries
      WHERE service_id = ? AND day = ? AND ticket_no = ? LIMIT 1'
);
$st->execute([$serviceId, qb_today(), $ticketNo]);
$entry = $st->fetch();

if (!$entry || !in_array($entry['status'], ['WAITING', 'CALLED'], true)) {
    qb_fail(404, 'TICKET_NOT_FOUND', 'That ticket is not active in this queue.');
}

$ins = $pdo->prepare(
    'INSERT INTO push_subscriptions (entry_id, endpoint, p256dh, auth, created_at)
          VALUES (?, ?, ?, ?, UTC_TIMESTAMP())
     ON DUPLICATE KEY UPDATE p256dh = VALUES(p256dh), auth = VALUES(auth)'
);
$ins->execute([(int) $entry['entry_id'], $endpoint, $p256dh, $auth]);

qb_json_out(201, ['subscribed' => true]);
