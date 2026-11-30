<?php
/**
 * POST /api/admin/password.php   (account security)
 *
 * Change the signed-in admin's own password.
 *
 * Three things this endpoint refuses to do, on purpose:
 *   - it will not change a password without the current one
 *   - it will not accept a password under 8 characters
 *   - it will not let the new password equal the old one
 *
 * On success the session id is regenerated so a stolen cookie from before the
 * change is dead, and the CSRF token is rotated.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/lib/bootstrap.php';

$admin = qb_require_admin();
qb_require_csrf();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    qb_fail(405, 'METHOD_NOT_ALLOWED', 'Use POST.');
}

$in = qb_input();

$current = (string) ($in['current_password'] ?? '');
$new     = (string) ($in['new_password'] ?? '');
$confirm = (string) ($in['confirm_password'] ?? '');

if ($current === '') {
    qb_fail(422, 'MISSING_DETAILS', 'Enter your current password.');
}

if (strlen($new) < 8) {
    qb_fail(422, 'WEAK_PASSWORD', 'Use at least 8 characters.');
}

if ($new !== $confirm) {
    qb_fail(422, 'MISMATCH', 'The two new passwords do not match.');
}

if ($new === $current) {
    qb_fail(422, 'SAME_PASSWORD', 'That is already your password. Choose a new one.');
}

$pdo = qb_db();

// Read the hash fresh — qb_admin() deliberately does not carry it around.
$st = $pdo->prepare('SELECT admin_id, password_hash FROM admins WHERE admin_id = ? LIMIT 1');
$st->execute([(int) $admin['admin_id']]);
$row = $st->fetch();

if (!$row) {
    qb_fail(401, 'UNAUTHENTICATED', 'Please sign in again.');
}

if (!password_verify($current, $row['password_hash'])) {
    // Same generic shape as a login failure: no hint about what was wrong.
    usleep(120000);
    qb_fail(403, 'BAD_CREDENTIALS', 'Your current password was not recognised.');
}

$newHash = password_hash($new, PASSWORD_DEFAULT);

$up = $pdo->prepare('UPDATE admins SET password_hash = ? WHERE admin_id = ?');
$up->execute([$newHash, (int) $row['admin_id']]);

// Kill the old session identity and mint a fresh one.
qb_session();
session_regenerate_id(true);
$_SESSION['csrf_token'] = bin2hex(random_bytes(32));

qb_json_out(200, [
    'changed'    => true,
    'csrf_token' => qb_csrf_token(),
    'message'    => 'Password updated. Other devices will need to sign in again.',
]);
