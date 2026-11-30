<?php
/**
 * Queue Buddy - admin auth
 *
 * PHP session + password_verify, plus a CSRF token required on every write
 * (R12, security target). No state lives between requests other than the
 * session file itself.
 */

declare(strict_types=1);

/**
 * Start the session with hardening flags set.
 */
function qb_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => $secure,
    ]);

    session_name('qb_admin');
    session_start();
}

/**
 * The signed-in admin row, or null.
 */
function qb_admin(): ?array
{
    qb_session();

    $id = $_SESSION['admin_id'] ?? null;
    if (!is_int($id) && !ctype_digit((string) $id)) {
        return null;
    }

    static $cache = null;
    if ($cache !== null && (int) $cache['admin_id'] === (int) $id) {
        return $cache;
    }

    $st = qb_db()->prepare('SELECT admin_id, username, created_at FROM admins WHERE admin_id = ? LIMIT 1');
    $st->execute([(int) $id]);
    $row = $st->fetch();

    if (!$row) {
        unset($_SESSION['admin_id']);
        return null;
    }

    $cache = $row;
    return $row;
}

/**
 * Guard for every admin endpoint. 401 when unauthenticated (R12).
 */
function qb_require_admin(): array
{
    $admin = qb_admin();

    if ($admin === null) {
        qb_fail(401, 'UNAUTHENTICATED', 'Please sign in again.');
    }

    return $admin;
}

/**
 * The CSRF token for this session, created on demand.
 */
function qb_csrf_token(): string
{
    qb_session();

    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

/**
 * Verify a CSRF token on a write. Accepts the header or the body.
 */
function qb_require_csrf(): void
{
    qb_session();

    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? qb_str(qb_input(), 'csrf_token');
    $have = $_SESSION['csrf_token'] ?? '';

    if ($have === '' || !is_string($sent) || !hash_equals($have, $sent)) {
        qb_fail(419, 'CSRF_MISMATCH', 'Your session expired. Refresh and try again.');
    }
}

/**
 * Attempt a login. Returns the admin row on success, null otherwise.
 * The failure message never says whether the username existed (R12).
 */
function qb_attempt_login(string $username, string $password): ?array
{
    $st = qb_db()->prepare(
        'SELECT admin_id, username, password_hash FROM admins WHERE username = ? LIMIT 1'
    );
    $st->execute([$username]);
    $row = $st->fetch();

    if (!$row || !password_verify($password, $row['password_hash'])) {
        // Constant-ish work whether or not the user existed.
        password_verify($password, '$2y$10$usesomesillystringforsalt0000000000000000000000000000000000');
        return null;
    }

    // Rehash if the algorithm tuned up since install.
    if (password_needs_rehash($row['password_hash'], PASSWORD_DEFAULT)) {
        $up = qb_db()->prepare('UPDATE admins SET password_hash = ? WHERE admin_id = ?');
        $up->execute([password_hash($password, PASSWORD_DEFAULT), $row['admin_id']]);
    }

    qb_session();
    session_regenerate_id(true);
    $_SESSION['admin_id']   = (int) $row['admin_id'];
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

    unset($row['password_hash']);
    return $row;
}

/**
 * Sign the admin out.
 */
function qb_logout(): void
{
    qb_session();
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }

    session_destroy();
}
