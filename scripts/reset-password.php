<?php
/**
 * Queue Buddy - reset an admin password from the command line
 *
 *   C:\xampp\php\php.exe scripts/reset-password.php
 *   C:\xampp\php\php.exe scripts/reset-password.php --user admin --pass "new secret"
 *
 * This exists because Queue Buddy never sends email, so there is no
 * "forgot password" link to fall back on. It is the recovery path.
 *
 * Run it on the server, not through the browser. It is a shell tool: delete it
 * with the rest of scripts/ once the site is live (see README.md).
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/lib/bootstrap.php';

if (!qb_is_installed()) {
    fwrite(STDERR, "Queue Buddy is not installed yet. Run install.php first.\n");
    exit(1);
}

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "This script only runs from the command line.\n";
    exit;
}

$args = [];
for ($i = 1; $i < $argc; $i++) {
    if (str_starts_with($argv[$i], '--')) {
        $key = substr($argv[$i], 2);
        $val = ($i + 1 < $argc && !str_starts_with($argv[$i + 1], '--')) ? $argv[++$i] : true;
        $args[$key] = $val;
    }
}

$pdo = qb_db();

// ---- pick the account -----------------------------------------------------
$username = isset($args['user']) && is_string($args['user']) ? $args['user'] : null;

if ($username === null) {
    $admins = $pdo->query('SELECT admin_id, username FROM admins ORDER BY admin_id')->fetchAll();

    if (!$admins) {
        fwrite(STDERR, "No admin accounts exist. Run install.php.\n");
        exit(1);
    }

    if (count($admins) === 1) {
        $username = $admins[0]['username'];
        echo "Account: {$username}\n";
    } else {
        echo "Accounts:\n";
        foreach ($admins as $a) {
            echo "  {$a['admin_id']}  {$a['username']}\n";
        }
        echo "\nWhich username? ";
        $username = trim((string) fgets(STDIN));
    }
}

$st = $pdo->prepare('SELECT admin_id, username FROM admins WHERE username = ? LIMIT 1');
$st->execute([$username]);
$admin = $st->fetch();

if (!$admin) {
    fwrite(STDERR, "No account called \"{$username}\".\n");
    exit(1);
}

// ---- get the new password -------------------------------------------------
$password = isset($args['pass']) && is_string($args['pass']) ? $args['pass'] : null;

if ($password === null) {
    echo "New password for {$admin['username']} (min 8 chars): ";

    // Hide input where the platform allows it.
    if (DIRECTORY_SEPARATOR === '\\') {
        $password = trim((string) fgets(STDIN));
    } else {
        shell_exec('stty -echo');
        $password = trim((string) fgets(STDIN));
        shell_exec('stty echo');
        echo "\n";
    }

    if ($password === '') {
        fwrite(STDERR, "Aborted: no password entered.\n");
        exit(1);
    }
}

if (strlen($password) < 8) {
    fwrite(STDERR, "Aborted: use at least 8 characters.\n");
    exit(1);
}

// ---- write it -------------------------------------------------------------
$up = $pdo->prepare('UPDATE admins SET password_hash = ? WHERE admin_id = ?');
$up->execute([password_hash($password, PASSWORD_DEFAULT), (int) $admin['admin_id']]);

echo "\nPassword updated for {$admin['username']}.\n";
echo "Any signed-in sessions keep working until they expire; sign out to be sure.\n";
