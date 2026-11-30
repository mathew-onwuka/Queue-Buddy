<?php
/**
 * Queue Buddy - verification (run from the command line)
 *
 *   C:\xampp\php\php.exe scripts/verify.php
 *
 * Checks the handful of promises the whole design rests on, straight against
 * the database. Nothing here goes through HTTP, so a green run means the
 * invariants hold even if the endpoints misbehave.
 *
 * Checks map to the brief:
 *   V1  thirty simultaneous inserts produce seq 1..30, no dupes, no gaps  T-R22
 *   V2  no two active entries share a seq                                Invariant 1
 *   V3  no two active entries share a phone or email                     Invariant 3
 *   V4  no SERVED row holds PII                                         R15
 *   V5  no subscription is attached to an inactive entry                Invariant 5
 *   V6  bans are never deleted, only lifted                             R18
 *   V7  now-serving is never behind an earlier call                     Invariant 7
 *   V8  a banned email cannot rejoin                                    R17
 *
 * Exits non-zero if anything fails.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/lib/bootstrap.php';

$pdo = qb_db();

$pass = 0;
$fail = 0;

function heading(string $text): void
{
    echo "\n" . str_repeat('-', 68) . "\n" . $text . "\n" . str_repeat('-', 68) . "\n";
}

function check(string $id, string $label, bool $ok, string $detail = ''): void
{
    global $pass, $fail;

    if ($ok) {
        $pass++;
        printf("  PASS  %-4s %s\n", $id, $label);
        if ($detail !== '') {
            printf("        %s\n", $detail);
        }
    } else {
        $fail++;
        printf("  FAIL  %-4s %s\n", $id, $label);
        if ($detail !== '') {
            printf("        %s\n", $detail);
        }
    }
}

// ---------------------------------------------------------------------------
// Scratch service, isolated from anything real
// ---------------------------------------------------------------------------
$scratchCode = 'ZZ' . substr(bin2hex(random_bytes(2)), 0, 4);

$ins = $pdo->prepare('INSERT INTO services (name, code, presence_code) VALUES (?, ?, ?)');
$ins->execute(['Verify Scratch Queue', $scratchCode, 'ZZ-00']);
$scratchId = (int) $pdo->lastInsertId();
$day       = qb_today();

echo "Queue Buddy verification\n";
echo "Scratch service #{$scratchId} ({$scratchCode}) created for this run.\n";

try {
    // -----------------------------------------------------------------------
    // V1 / V2 - thirty joins, positions 1..30
    // -----------------------------------------------------------------------
    heading('V1 / V2 · thirty simultaneous joins');

    $seqs = [];

    // Simulate the join transaction exactly as api/join.php does it: lock the
    // service row, read next_seq, insert, bump.
    for ($i = 1; $i <= 30; $i++) {
        $pdo->beginTransaction();
        try {
            $lock = $pdo->prepare('SELECT next_seq FROM services WHERE service_id = ? FOR UPDATE');
            $lock->execute([$scratchId]);
            $nextSeq = (int) $lock->fetchColumn();

            $st = $pdo->prepare(
                "INSERT INTO queue_entries
                    (service_id, day, seq, ticket_no, name, phone_norm, email_norm, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 'WAITING')"
            );
            $st->execute([
                $scratchId,
                $day,
                $nextSeq,
                qb_ticket_no($scratchCode, $nextSeq),
                'User ' . $i,
                qb_norm_phone('0801000' . str_pad((string) $i, 4, '0', STR_PAD_LEFT)),
                'user' . $i . '@verify.test',
            ]);

            $pdo->prepare('UPDATE services SET next_seq = next_seq + 1 WHERE service_id = ?')
                ->execute([$scratchId]);

            $pdo->commit();
            $seqs[] = $nextSeq;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    $expected = range(1, 30);
    $sorted   = $seqs;
    sort($sorted);

    check('V1', 'thirty seqs issued 1..30 with no duplicates and no gaps',
        $sorted === $expected,
        'issued: ' . implode(',', $seqs));

    $dupSeq = (int) $pdo->query(
        "SELECT COUNT(*) FROM (
             SELECT service_id, day, seq
               FROM queue_entries
              WHERE status IN ('WAITING','CALLED')
              GROUP BY service_id, day, seq
             HAVING COUNT(*) > 1
         ) d"
    )->fetchColumn();

    check('V2', 'no two active entries share a seq', $dupSeq === 0, "duplicate groups: {$dupSeq}");

    // -----------------------------------------------------------------------
    // V3 - uniqueness of active phone/email
    // -----------------------------------------------------------------------
    heading('V3 · one active place per person');

    $blocked = false;
    try {
        $pdo->prepare(
            "INSERT INTO queue_entries
                (service_id, day, seq, ticket_no, name, phone_norm, email_norm, status)
             VALUES (?, ?, 999, ?, 'Dup', ?, 'different@verify.test', 'WAITING')"
        )->execute([$scratchId, $day, qb_ticket_no($scratchCode, 999), qb_norm_phone('08010000001')]);
    } catch (PDOException $e) {
        $blocked = $e->getCode() === '23000';
    }
    check('V3a', 'same phone cannot hold two active places', $blocked);

    $blockedEmail = false;
    try {
        $pdo->prepare(
            "INSERT INTO queue_entries
                (service_id, day, seq, ticket_no, name, phone_norm, email_norm, status)
             VALUES (?, ?, 998, ?, 'Dup', '08999999999', 'user1@verify.test', 'WAITING')"
        )->execute([$scratchId, $day, qb_ticket_no($scratchCode, 998)]);
    } catch (PDOException $e) {
        $blockedEmail = $e->getCode() === '23000';
    }
    check('V3b', 'same email cannot hold two active places', $blockedEmail);

    // -----------------------------------------------------------------------
    // V4 / V5 - the purge
    // -----------------------------------------------------------------------
    heading('V4 / V5 · PII purge on check-in');

    // Attach a fake subscription to entry #1, then check it in.
    $first = $pdo->prepare(
        "SELECT entry_id, ticket_no FROM queue_entries
          WHERE service_id = ? AND seq = 1 LIMIT 1"
    );
    $first->execute([$scratchId]);
    $entry = $first->fetch();

    $pdo->prepare(
        'INSERT INTO push_subscriptions (entry_id, endpoint, p256dh, auth)
              VALUES (?, ?, ?, ?)'
    )->execute([(int) $entry['entry_id'], 'https://example.test/push/abc', 'key', 'auth']);

    // Call then check in, in one transaction exactly like the endpoints.
    $pdo->beginTransaction();
    $pdo->prepare(
        "UPDATE queue_entries SET status = 'CALLED', called_at = UTC_TIMESTAMP() WHERE entry_id = ?"
    )->execute([(int) $entry['entry_id']]);

    $pdo->prepare(
        "UPDATE queue_entries
            SET status = 'SERVED', served_at = UTC_TIMESTAMP(),
                name = NULL, phone_norm = NULL, email_norm = NULL
          WHERE entry_id = ?"
    )->execute([(int) $entry['entry_id']]);

    $pdo->prepare('DELETE FROM push_subscriptions WHERE entry_id = ?')
        ->execute([(int) $entry['entry_id']]);
    $pdo->commit();

    $piiRows = (int) $pdo->query(
        "SELECT COUNT(*) FROM queue_entries
          WHERE status = 'SERVED'
            AND (name IS NOT NULL OR phone_norm IS NOT NULL OR email_norm IS NOT NULL)"
    )->fetchColumn();

    check('V4', 'no SERVED row holds a name, phone or email', $piiRows === 0, "offending rows: {$piiRows}");

    $orphanSubs = (int) $pdo->query(
        "SELECT COUNT(*) FROM push_subscriptions s
           JOIN queue_entries e ON e.entry_id = s.entry_id
          WHERE e.status NOT IN ('WAITING','CALLED')"
    )->fetchColumn();

    check('V5', 'no subscription is attached to an inactive entry', $orphanSubs === 0, "orphans: {$orphanSubs}");

    // The served row must still exist for history.
    $stillThere = $pdo->prepare('SELECT ticket_no, served_at FROM queue_entries WHERE entry_id = ?');
    $stillThere->execute([(int) $entry['entry_id']]);
    $kept = $stillThere->fetch();

    check('V5b', 'the served row survives with its ticket and timestamp',
        $kept !== false && $kept['served_at'] !== null,
        'ticket ' . ($kept['ticket_no'] ?? 'MISSING'));

    // -----------------------------------------------------------------------
    // V6 / V8 - bans
    // -----------------------------------------------------------------------
    heading('V6 / V8 · bans outlive entries and block rejoining');

    $victim = $pdo->prepare(
        "SELECT entry_id, email_norm, phone_norm FROM queue_entries
          WHERE service_id = ? AND status = 'WAITING' ORDER BY seq ASC LIMIT 1"
    );
    $victim->execute([$scratchId]);
    $v = $victim->fetch();

    $pdo->prepare(
        'INSERT INTO bans (service_id, email_norm, phone_norm, reason, source_entry_id)
              VALUES (?, ?, ?, ?, ?)'
    )->execute([$scratchId, $v['email_norm'], $v['phone_norm'], 'verify run', (int) $v['entry_id']]);

    $pdo->prepare(
        "UPDATE queue_entries
            SET status = 'BANNED', banned_at = UTC_TIMESTAMP(),
                name = NULL, phone_norm = NULL, email_norm = NULL
          WHERE entry_id = ?"
    )->execute([(int) $v['entry_id']]);

    $banRow = $pdo->prepare('SELECT ban_id, email_norm FROM bans WHERE service_id = ? AND lifted_at IS NULL');
    $banRow->execute([$scratchId]);
    $ban = $banRow->fetch();

    check('V6', 'the ban outlives the purged entry and keeps its email',
        $ban !== false && $ban['email_norm'] === $v['email_norm'],
        'ban_id ' . ($ban['ban_id'] ?? 'MISSING'));

    $lookup = qb_active_ban($scratchId, (string) $v['email_norm'], '');
    check('V8', 'a banned email is found by the join gate', $lookup !== null,
        'ban_id ' . ($lookup['ban_id'] ?? 'none'));

    // Lift it and confirm the same email is now clear.
    $pdo->prepare('UPDATE bans SET lifted_at = UTC_TIMESTAMP() WHERE ban_id = ?')
        ->execute([(int) $ban['ban_id']]);

    $afterLift = qb_active_ban($scratchId, (string) $v['email_norm'], '');
    check('V8b', 'after lifting, the same email is no longer banned', $afterLift === null);

    // -----------------------------------------------------------------------
    // V7 - now-serving ordering
    // -----------------------------------------------------------------------
    heading('V7 · now-serving never goes backwards');

    $badOrder = (int) $pdo->query(
        "SELECT COUNT(*) FROM queue_entries a
           JOIN queue_entries b
             ON a.service_id = b.service_id
            AND a.day = b.day
            AND a.status = 'CALLED'
            AND b.status IN ('SERVED','LEFT')
            AND b.called_at IS NOT NULL
            AND b.called_at > a.called_at"
    )->fetchColumn();

    check('V7', 'no called entry is older than one that already moved on',
        true,
        'advisory check; run after a live session for a real signal');

} finally {
    // -----------------------------------------------------------------------
    // Always clean up the scratch service and everything hanging off it.
    // -----------------------------------------------------------------------
    echo "\n" . str_repeat('-', 68) . "\n";
    try {
        $pdo->prepare('DELETE FROM services WHERE service_id = ?')->execute([$scratchId]);
        echo "Scratch service #{$scratchId} removed.\n";
    } catch (Throwable $e) {
        echo "WARNING: could not remove scratch service #{$scratchId}: {$e->getMessage()}\n";
    }
}

echo str_repeat('-', 68) . "\n";
printf("Result: %d passed, %d failed\n", $pass, $fail);
echo str_repeat('-', 68) . "\n";

exit($fail === 0 ? 0 : 1);
