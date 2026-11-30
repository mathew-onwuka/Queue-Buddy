<?php
/**
 * POST /api/admin/unban.php   (R18)
 *
 * Lifts a ban. The row is kept forever with lifted_at and lifted_by set, so
 * there is always a record that the person was banned and who released them.
 * After this, that email/phone may join again.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/lib/bootstrap.php';

$admin = qb_require_admin();
qb_require_csrf();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    qb_fail(405, 'METHOD_NOT_ALLOWED', 'Use POST.');
}

$banId = (int) qb_str(qb_input(), 'ban_id');
if ($banId <= 0) {
    qb_fail(422, 'INVALID_INPUT', 'ban_id is required.');
}

$pdo = qb_db();

$st = $pdo->prepare('SELECT ban_id, lifted_at FROM bans WHERE ban_id = ? LIMIT 1');
$st->execute([$banId]);
$ban = $st->fetch();

if (!$ban) {
    qb_fail(404, 'UNKNOWN_BAN', 'That ban does not exist.');
}

if ($ban['lifted_at'] !== null) {
    qb_fail(409, 'ALREADY_LIFTED', 'That ban was already lifted.');
}

$up = $pdo->prepare(
    'UPDATE bans SET lifted_at = UTC_TIMESTAMP(), lifted_by = ? WHERE ban_id = ? AND lifted_at IS NULL'
);
$up->execute([(int) $admin['admin_id'], $banId]);

qb_json_out(200, [
    'lifted' => true,
    'ban_id' => $banId,
]);
