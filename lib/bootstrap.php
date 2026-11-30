<?php
/**
 * Queue Buddy - bootstrap
 *
 * Every entry point (page, API, installer) includes this first. It:
 *   - defines paths
 *   - loads config.php written by the installer
 *   - redirects to the installer when no config exists (R21)
 *   - forces UTC so XAMPP and cPanel agree (O5)
 *   - hands back a PDO connection
 *
 * Nothing in here talks to the browser on its own except the install
 * redirect, which is guarded so the installer itself can call it safely.
 */

declare(strict_types=1);

define('QB_ROOT', dirname(__DIR__));
define('QB_IS_INSTALLER', basename($_SERVER['SCRIPT_NAME'] ?? '') === 'install.php');

date_default_timezone_set('UTC');

require __DIR__ . '/config.php';

/**
 * True when the installer has run and a config file can be found.
 */
function qb_is_installed(): bool
{
    return qb_locate_config() !== null;
}

/**
 * Send the visitor to the installer (only when not already there).
 */
function qb_require_install(): void
{
    if (qb_is_installed() || QB_IS_INSTALLER) {
        return;
    }

    // Work out where the installer sits relative to the current script.
    $depth = substr_count(trim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/'), '/');
    $prefix = str_repeat('../', max(0, $depth - 1));

    if (qb_wants_json()) {
        qb_json_out(503, [
            'error'   => 'NOT_INSTALLED',
            'message' => 'Queue Buddy has not been installed yet.',
        ]);
    }

    header('Location: ' . $prefix . 'install.php');
    exit;
}

/**
 * Cheap check for an API/XHR caller.
 */
function qb_wants_json(): bool
{
    $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
    $uri    = $_SERVER['REQUEST_URI'] ?? '';
    $xhr    = $_SERVER['HTTP_X_REQUESTED_WITH'] ?? '';

    return str_contains($accept, 'application/json')
        || str_contains($uri, '/api/')
        || strtolower($xhr) === 'xmlhttprequest';
}

/**
 * Write a JSON response and stop.
 */
function qb_json_out(int $status, array $payload): never
{
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

require __DIR__ . '/db.php';
require __DIR__ . '/helpers.php';
require __DIR__ . '/policy.php';
require __DIR__ . '/auth.php';

qb_require_install();
