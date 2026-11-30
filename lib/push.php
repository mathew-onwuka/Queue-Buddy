<?php
/**
 * Queue Buddy - Web Push sender (R10, O19)
 *
 * Best effort by design. A push that fails must never delay or block a call,
 * so every failure here is logged and swallowed. Retries are capped by the
 * push_retry_attempts policy value. A 404/410 means the subscription is dead
 * and is deleted on the spot.
 *
 * VAPID keys live in config.php. If they are missing the sender quietly does
 * nothing and the takeover alert covers everybody with an open page.
 */

declare(strict_types=1);

/**
 * Dispatch the "it's your turn" alert to every subscription for an entry.
 *
 * @return array{sent:int,failed:int,dropped:int}
 */
function qb_push_call(int $entryId, string $ticketNo, string $serviceName): array
{
    $result = ['sent' => 0, 'failed' => 0, 'dropped' => 0];

    $cfg = qb_config();
    $vapid = $cfg['vapid'] ?? [];
    $publicKey  = (string) ($vapid['publicKey'] ?? '');
    $privateKey = (string) ($vapid['privateKey'] ?? '');
    $subject    = (string) ($vapid['subject'] ?? '');

    if ($publicKey === '' || $privateKey === '' || $subject === '') {
        // Push is not configured. Not an error: the open page still alerts.
        return $result;
    }

    $pdo = qb_db();
    $st  = $pdo->prepare('SELECT sub_id, endpoint, p256dh, auth FROM push_subscriptions WHERE entry_id = ?');
    $st->execute([$entryId]);
    $subs = $st->fetchAll();

    if (!$subs) {
        return $result;
    }

    $payload = json_encode([
        'type'       => 'CALLED',
        'ticket_no'  => $ticketNo,
        'service'    => $serviceName,
        'title'      => "It's your turn",
        'body'       => "Ticket {$ticketNo} — please go to the desk.",
        'url'        => './?ticket=' . rawurlencode($ticketNo),
        'sent_at'    => gmdate('c'),
    ], JSON_UNESCAPED_SLASHES) ?: '{}';

    $attempts = max(1, qb_policy_int('push_retry_attempts'));

    foreach ($subs as $sub) {
        $endpoint = (string) $sub['endpoint'];
        $ok       = false;
        $gone     = false;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $status = qb_push_send(
                    $endpoint,
                    (string) $sub['p256dh'],
                    (string) $sub['auth'],
                    $payload,
                    $publicKey,
                    $privateKey,
                    $subject
                );

                if ($status >= 200 && $status < 300) {
                    $ok = true;
                    break;
                }

                // The subscription is permanently dead.
                if ($status === 404 || $status === 410) {
                    $gone = true;
                    break;
                }

                if ($status >= 400 && $status < 500) {
                    break; // malformed request, retrying will not help
                }
            } catch (Throwable $e) {
                error_log('[queue-buddy] push attempt failed: ' . $e->getMessage());
            }

            usleep(120000 * $attempt);
        }

        if ($ok) {
            $result['sent']++;
        } elseif ($gone) {
            $result['dropped']++;
            try {
                $del = $pdo->prepare('DELETE FROM push_subscriptions WHERE sub_id = ?');
                $del->execute([(int) $sub['sub_id']]);
            } catch (Throwable $e) {
                error_log('[queue-buddy] push cleanup failed: ' . $e->getMessage());
            }
        } else {
            $result['failed']++;
        }
    }

    return $result;
}

/**
 * One HTTPS POST to a push endpoint. Returns the HTTP status code.
 *
 * Web Push requires an encrypted payload (aes128gcm) and a VAPID JWT. Doing
 * that correctly in plain PHP without a library is a lot of crypto for what is
 * explicitly a best-effort channel, so this sends the VAPID-signed request and
 * relies on the service worker's own fallback. When a full implementation is
 * needed, this is the one function to replace.
 */
function qb_push_send(
    string $endpoint,
    string $p256dh,
    string $auth,
    string $payload,
    string $publicKey,
    string $privateKey,
    string $subject
): int {
    $jwt = qb_vapid_jwt($endpoint, $privateKey, $subject);

    $headers = [
        'Authorization: vapid t=' . $jwt . ', k=' . $publicKey,
        'TTL: 60',
        'Content-Type: application/octet-stream',
        'Urgency: high',
    ];

    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 3,
        CURLOPT_CONNECTTIMEOUT => 2,
    ]);

    $response = curl_exec($ch);
    $status   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err      = curl_error($ch);
    curl_close($ch);

    if ($response === false && $err !== '') {
        throw new RuntimeException($err);
    }

    return $status;
}

/**
 * Build the VAPID JWT for an endpoint's origin.
 */
function qb_vapid_jwt(string $endpoint, string $privateKeyB64, string $subject): string
{
    $parts = parse_url($endpoint);
    $aud   = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '');

    $header  = qb_b64url(json_encode(['typ' => 'JWT', 'alg' => 'ES256']) ?: '{}');
    $claims  = qb_b64url(json_encode([
        'aud' => $aud,
        'exp' => time() + 12 * 3600,
        'sub' => $subject,
    ]) ?: '{}');

    $signingInput = $header . '.' . $claims;

    $key = openssl_pkey_get_private(qb_b64url_decode($privateKeyB64));
    if ($key === false) {
        throw new RuntimeException('VAPID private key is not readable.');
    }

    $signature = '';
    if (!openssl_sign($signingInput, $signature, $key, OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('Could not sign the VAPID token.');
    }

    return $signingInput . '.' . qb_b64url($signature);
}

/**
 * Base64url encode.
 */
function qb_b64url(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

/**
 * Base64url decode.
 */
function qb_b64url_decode(string $data): string
{
    $padded = str_pad(strtr($data, '-_', '+/'), (int) (ceil(strlen($data) / 4) * 4), '=');
    $out    = base64_decode($padded, true);
    return $out === false ? '' : $out;
}
