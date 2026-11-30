<?php
/**
 * Queue Buddy - helpers
 *
 * Small, boring utilities: input reading, normalisation, presence codes,
 * ticket formatting and the error shape every endpoint uses.
 */

declare(strict_types=1);

/**
 * Read the JSON body (or form body) as an array.
 */
function qb_input(): array
{
    static $data = null;
    if ($data !== null) {
        return $data;
    }

    $raw = file_get_contents('php://input') ?: '';

    if ($raw !== '' && str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
        $decoded = json_decode($raw, true);
        $data = is_array($decoded) ? $decoded : [];
    } else {
        $data = $_POST;
    }

    return $data;
}

/**
 * A trimmed string field from the request body.
 */
function qb_str(array $src, string $key): string
{
    $v = $src[$key] ?? '';
    return is_scalar($v) ? trim((string) $v) : '';
}

/**
 * Normalise an email for storage and ban matching (O17).
 * Lowercase, trim, strip a plus-tag.
 */
function qb_norm_email(string $email): string
{
    $email = strtolower(trim($email));
    $at    = strrpos($email, '@');

    if ($at === false) {
        return $email;
    }

    $local = substr($email, 0, $at);
    $host  = substr($email, $at);
    $plus  = strpos($local, '+');

    if ($plus !== false) {
        $local = substr($local, 0, $plus);
    }

    return $local . $host;
}

/**
 * Normalise a phone for storage and ban matching (O17).
 * Digits only; Nigerian numbers get reduced to their 10 significant digits so
 * 0801..., +234801... and 234801... all collide the way they should.
 */
function qb_norm_phone(string $phone): string
{
    $digits = preg_replace('/\D+/', '', $phone) ?? '';

    if ($digits === '') {
        return '';
    }

    // 234XXXXXXXXXX (13) -> 0XXXXXXXXXX ; bare 10 digits -> 0XXXXXXXXXX
    if (str_starts_with($digits, '234') && strlen($digits) === 13) {
        $digits = '0' . substr($digits, 3);
    } elseif (strlen($digits) === 10) {
        $digits = '0' . $digits;
    }

    return $digits;
}

/**
 * Last four digits of a phone, used as the leave confirmation (R6 / O1).
 */
function qb_phone_last4(string $phone): string
{
    $digits = preg_replace('/\D+/', '', $phone) ?? '';
    return substr($digits, -4);
}

/**
 * Generate a presence code: prefix + two digits, e.g. "FA-72".
 * Phase2 v5: this is the ONLY place a code is born. There is no installer step.
 */
function qb_generate_presence_code(string $serviceCode): string
{
    $prefix = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $serviceCode) ?: 'QB', 0, 4));
    return sprintf('%s-%02d', $prefix, random_int(10, 99));
}

/**
 * A presence code that differs from the one currently in use.
 */
function qb_next_presence_code(string $serviceCode, string $current): string
{
    for ($i = 0; $i < 20; $i++) {
        $candidate = qb_generate_presence_code($serviceCode);
        if ($candidate !== $current) {
            return $candidate;
        }
    }
    return qb_generate_presence_code($serviceCode);
}

/**
 * Build the ticket number: CODE-NNN, per service, per day (O21).
 */
function qb_ticket_no(string $serviceCode, int $seq): string
{
    return sprintf('%s-%03d', strtoupper($serviceCode), $seq);
}

/**
 * Today's date in the queue's clock (UTC, matching the DB).
 */
function qb_today(): string
{
    return (string) gmdate('Y-m-d');
}

/**
 * Consistent failure payload. Every refusal is a named code the UI can switch on.
 */
function qb_fail(int $status, string $code, string $message, array $extra = []): never
{
    qb_json_out($status, array_merge([
        'error'   => $code,
        'message' => $message,
    ], $extra));
}

/**
 * Require a key to be present and non-empty.
 */
function qb_require(array $src, string $key, string $label): string
{
    $v = qb_str($src, $key);
    if ($v === '') {
        qb_fail(422, 'MISSING_DETAILS', "Please enter your {$label}.");
    }
    return $v;
}

/**
 * Resolve a service by its code (e.g. "CB") or numeric id.
 * Returns null when it does not exist.
 */
function qb_find_service(string $identifier): ?array
{
    $identifier = trim($identifier);
    if ($identifier === '') {
        return null;
    }

    $pdo = qb_db();

    if (ctype_digit($identifier)) {
        $st = $pdo->prepare('SELECT * FROM services WHERE service_id = ? LIMIT 1');
        $st->execute([(int) $identifier]);
    } else {
        $st = $pdo->prepare('SELECT * FROM services WHERE code = ? LIMIT 1');
        $st->execute([strtoupper($identifier)]);
    }

    $row = $st->fetch();
    return $row ?: null;
}

/**
 * Derive a person's live position from the waiting order (R4).
 * Position is never stored.
 */
function qb_position(int $serviceId, int $seq): array
{
    $pdo = qb_db();
    $st  = $pdo->prepare(
        "SELECT COUNT(*) AS ahead
           FROM queue_entries
          WHERE service_id = ? AND status = 'WAITING' AND seq < ?"
    );
    $st->execute([$serviceId, $seq]);
    $ahead = (int) $st->fetchColumn();

    return [
        'position' => $ahead + 1,
        'ahead'    => $ahead,
    ];
}

/**
 * How many people are waiting right now.
 */
function qb_waiting_count(int $serviceId): int
{
    $st = qb_db()->prepare(
        "SELECT COUNT(*) FROM queue_entries WHERE service_id = ? AND status = 'WAITING'"
    );
    $st->execute([$serviceId]);
    return (int) $st->fetchColumn();
}

/**
 * The entry currently being served (status CALLED), if any.
 */
function qb_now_serving(int $serviceId): ?array
{
    $st = qb_db()->prepare(
        "SELECT entry_id, ticket_no, seq, called_at
           FROM queue_entries
          WHERE service_id = ? AND status = 'CALLED'
          ORDER BY seq ASC LIMIT 1"
    );
    $st->execute([$serviceId]);
    $row = $st->fetch();
    return $row ?: null;
}

/**
 * Is this normalised email or phone banned for the service? (R17)
 */
function qb_active_ban(int $serviceId, string $emailNorm, string $phoneNorm): ?array
{
    $pdo = qb_db();
    $st  = $pdo->prepare(
        "SELECT ban_id, email_norm, phone_norm, reason, created_at
           FROM bans
          WHERE service_id = ?
            AND lifted_at IS NULL
            AND ( (email_norm <> '' AND email_norm = ?)
               OR (phone_norm <> '' AND phone_norm = ?) )
          LIMIT 1"
    );
    $st->execute([$serviceId, $emailNorm, $phoneNorm]);
    $row = $st->fetch();
    return $row ?: null;
}

/**
 * JSON-safe entry row for public endpoints. Never leaks PII (R5).
 */
function qb_public_entry(array $row): array
{
    return [
        'ticket_no' => $row['ticket_no'],
        'status'    => $row['status'],
    ];
}
