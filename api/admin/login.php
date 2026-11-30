<?php
/**
 * POST /api/admin/login.php   (R12)
 *
 * Sign in. The refusal message is deliberately identical whether the username
 * or the password was wrong, so the endpoint cannot be used to enumerate users.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/lib/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    qb_fail(405, 'METHOD_NOT_ALLOWED', 'Use POST.');
}

$in = qb_input();

$username = qb_str($in, 'username');
$password = qb_str($in, 'password');   // not trimmed by qb_require on purpose

if ($username === '' || $password === '') {
    qb_fail(422, 'MISSING_DETAILS', 'Enter your username and password.');
}

$admin = qb_attempt_login($username, $password);

if ($admin === null) {
    // Small fixed delay to blunt trivial timing probes.
    usleep(120000);
    qb_fail(401, 'BAD_CREDENTIALS', 'Those credentials were not recognised.');
}

qb_json_out(200, [
    'admin' => [
        'admin_id' => (int) $admin['admin_id'],
        'username' => $admin['username'],
    ],
    'csrf_token' => qb_csrf_token(),
]);
