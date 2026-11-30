<?php
/**
 * Queue Buddy - database
 *
 * One PDO connection per request, prepared statements only, exceptions on.
 * The connection realises the config file written by the installer.
 */

declare(strict_types=1);

/**
 * Load config.php once and return it as an array.
 */
function qb_config(): array
{
    static $cfg = null;

    if ($cfg !== null) {
        return $cfg;
    }

    $configPath = qb_locate_config();

    if ($configPath === null) {
        throw new RuntimeException('Queue Buddy is not installed yet.');
    }

    /** @var array $loaded */
    $loaded = require $configPath;
    if (!is_array($loaded)) {
        throw new RuntimeException('The config file did not return an array.');
    }

    $cfg = $loaded;
    return $cfg;
}

/**
 * The shared PDO handle.
 */
function qb_db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $cfg = qb_config();
    $db  = $cfg['db'];

    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        $db['host'],
        (int) ($db['port'] ?? 3306),
        $db['name']
    );

    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_STRINGIFY_FETCHES  => false,
    ];

    try {
        $pdo = new PDO($dsn, $db['user'], $db['pass'], $options);
        // Belt and braces: make the session timezone UTC regardless of host config.
        $pdo->exec("SET time_zone = '+00:00'");
    } catch (PDOException $e) {
        error_log('[queue-buddy] DB connection failed: ' . $e->getMessage());
        if (qb_wants_json()) {
            qb_json_out(503, [
                'error'   => 'SERVICE_UNAVAILABLE',
                'message' => "Can't reach the queue right now.",
            ]);
        }
        http_response_code(503);
        echo "Can't reach the queue right now.";
        exit;
    }

    return $pdo;
}
