<?php
/**
 * GET /api/push-key.php
 *
 * The VAPID public key the browser needs to subscribe. Public by nature — a
 * public key is not a secret. Returns an empty string when push has not been
 * configured, and the client simply skips subscribing.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/lib/bootstrap.php';

$cfg = qb_config();

qb_json_out(200, [
    'publicKey' => (string) ($cfg['vapid']['publicKey'] ?? ''),
    'enabled'   => ($cfg['vapid']['publicKey'] ?? '') !== '',
]);
