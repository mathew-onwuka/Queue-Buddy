<?php
/**
 * Queue Buddy - policy reader (R25)
 *
 * Every [bracketed] value from the brief lives in the policy table. PHP reads
 * it on each check, so changing a value needs no code change and no redeploy.
 * The defaults below only apply if a row is somehow missing.
 */

declare(strict_types=1);

const QB_POLICY_DEFAULTS = [
    'poll_interval_ms'       => 2000,
    'change_deadline_ms'     => 3000,
    'dashboard_poll_ms'      => 3000,
    'recall_grace_minutes'   => 5,
    'presence_grace_seconds' => 60,
    'est_wait_fallback_min'  => 10,
    'push_retry_attempts'    => 3,
    'leave_retention_days'   => 30,
    'ticket_reset'           => 'daily',
];

/**
 * All policy values, loaded once per request.
 */
function qb_policy_all(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }

    $cache = QB_POLICY_DEFAULTS;

    try {
        foreach (qb_db()->query('SELECT policy_key, policy_value FROM policy') as $row) {
            $cache[$row['policy_key']] = $row['policy_value'];
        }
    } catch (Throwable $e) {
        error_log('[queue-buddy] policy read failed, using defaults: ' . $e->getMessage());
    }

    return $cache;
}

/**
 * A single policy value coerced to int.
 */
function qb_policy_int(string $key): int
{
    $all = qb_policy_all();
    return (int) ($all[$key] ?? QB_POLICY_DEFAULTS[$key] ?? 0);
}

/**
 * A single policy value as a string.
 */
function qb_policy_str(string $key): string
{
    $all = qb_policy_all();
    return (string) ($all[$key] ?? QB_POLICY_DEFAULTS[$key] ?? '');
}

/**
 * Update one policy value, recording who changed it and when.
 */
function qb_policy_set(string $key, string $value, ?int $adminId): void
{
    $st = qb_db()->prepare(
        'INSERT INTO policy (policy_key, policy_value, updated_by)
              VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE policy_value = VALUES(policy_value),
                                 updated_by   = VALUES(updated_by)'
    );
    $st->execute([$key, $value, $adminId]);
}
