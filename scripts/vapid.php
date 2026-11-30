<?php
/**
 * Queue Buddy - generate VAPID keys for Web Push
 *
 *   C:\xampp\php\php.exe scripts/vapid.php
 *
 * Writes the pair into config.php. Run once, then re-run only if you want to
 * invalidate every existing browser subscription.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/lib/bootstrap.php';

if (!qb_is_installed()) {
    fwrite(STDERR, "Not installed yet. Run install.php first.\n");
    exit(1);
}

$configPath = qb_locate_config();

if ($configPath === null) {
    fwrite(STDERR, "Config file not found. Run install.php first.\n");
    exit(1);
}

$config = require $configPath;

if (!empty($config['vapid']['publicKey']) && !in_array('--force', $argv ?? [], true)) {
    echo "VAPID keys already exist. Re-run with --force to replace them.\n";
    echo "  public: " . substr($config['vapid']['publicKey'], 0, 24) . "...\n";
    exit(0);
}

// EC key on P-256, which is what Web Push requires.
// The PHP CLI on Windows often has no openssl.cnf on its default path, so try
// a few known locations before giving up.
$candidates = [
    getenv('OPENSSL_CONF') ?: '',
    'C:/xampp/php/extras/openssl/openssl.cnf',
    'C:/xampp/apache/conf/openssl.cnf',
    '/etc/ssl/openssl.cnf',
    '/usr/local/ssl/openssl.cnf',
];

$opensslConfig = '';
foreach ($candidates as $candidate) {
    if ($candidate !== '' && is_file($candidate)) {
        $opensslConfig = $candidate;
        break;
    }
}

$keyOptions = [
    'curve_name'       => 'prime256v1',
    'private_key_type' => OPENSSL_KEYTYPE_EC,
];
if ($opensslConfig !== '') {
    $keyOptions['config'] = $opensslConfig;
}

$resource = openssl_pkey_new($keyOptions);

if ($resource === false && $opensslConfig === '') {
    fwrite(STDERR, "Could not create an EC key, and no openssl.cnf was found.\n");
    fwrite(STDERR, "Set OPENSSL_CONF to your openssl.cnf and run again.\n");
    exit(1);
}

if ($resource === false) {
    fwrite(STDERR, "Could not create an EC key using {$opensslConfig}.\n");
    while ($e = openssl_error_string()) {
        fwrite(STDERR, "  {$e}\n");
    }
    exit(1);
}

$details = openssl_pkey_get_details($resource);
if ($details === false || !isset($details['ec']['x'], $details['ec']['y'])) {
    fwrite(STDERR, "Could not read the generated key.\n");
    exit(1);
}

// Uncompressed public key: 0x04 || X || Y
$publicRaw = "\x04" . $details['ec']['x'] . $details['ec']['y'];
$publicB64 = rtrim(strtr(base64_encode($publicRaw), '+/', '-_'), '=');

$privatePem = '';
$exported = openssl_pkey_export($resource, $privatePem, null, $opensslConfig !== '' ? ['config' => $opensslConfig] : []);

if (!$exported || $privatePem === '') {
    fwrite(STDERR, "Could not export the private key.\n");
    while ($e = openssl_error_string()) {
        fwrite(STDERR, "  {$e}\n");
    }
    exit(1);
}

// The private key goes in as PEM; push.php reads it back with openssl.
$config['vapid'] = [
    'subject'    => 'mailto:admin@example.com',
    'publicKey'  => $publicB64,
    'privateKey' => $privatePem,
];

$php = "<?php\n"
     . "/**\n"
     . " * Queue Buddy configuration.\n"
     . " * VAPID keys written by scripts/vapid.php on " . gmdate('c') . ".\n"
     . " * Keep this file out of reach over HTTP. See README.md.\n"
     . " */\n\n"
     . 'return ' . var_export($config, true) . ";\n";

if (file_put_contents($configPath, $php) === false) {
    fwrite(STDERR, "Could not write config.php.\n");
    exit(1);
}

echo "VAPID keys generated and saved to config.php.\n\n";
echo "Public key:\n  " . $publicB64 . "\n\n";
echo "Note: config.php now contains a PEM private key. Make sure the file is\n";
echo "not served over HTTP (see README.md).\n";
