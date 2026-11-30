# Agent.md — Queue Buddy

Operating contract for any agent or developer working in this repository.
Read this before touching code. It is the short version of `Phase2.txt` and the
Phase 3 build brief; when those and this file disagree, **this file wins** for
the topics it covers, because it records decisions made after them.

---

## 1. What this is

A live campus queue web app. A person joins a service queue from their phone by
giving their details plus the physical presence code posted in the corridor.
They get a ticket number (`CB-014`), can watch their position from any device,
and get alerted when called. Staff run the queue from a dashboard: call next,
check in, ban/unban, manage queues and presence codes.

**Stack, and it is not negotiable:** React (Babel, CDN) + Tailwind + CSS3 +
PHP 8 + MySQL. Targets XAMPP for development and shared cPanel for production.
No Node on the server. No WebSockets. No daemons. No cron.

---

## 2. Hard rules

These are the decisions that took four rounds of design to settle. Do not
"improve" them without an explicit instruction.

| Rule | Detail |
|---|---|
| **Position is never stored** | `position = COUNT(WAITING with smaller seq) + 1`. Never add a position column. |
| **Polling, not sockets** | Public page 2s, dashboard 3s. Read intervals from the `policy` table. |
| **Takeover alert is the guarantee** | A full-screen in-page alert fires from polling. Web Push is a bonus for closed tabs and may fail freely. |
| **Ticket number is the identity** | No person accounts, no passwords for waiters. `CB-014` is the claim check. |
| **Presence codes are automatic** | Generated when a queue is created. **The installer never asks for one.** Admins rotate from the dashboard with a 60s grace window. |
| **PII dies at check-in** | Blanking name/phone/email AND deleting push subscriptions happen in the *same transaction* as the SERVED flip. |
| **Bans outlive entries** | Entries lose PII; `bans` keeps normalised email + phone forever. Lifted, never deleted. |
| **Server time only** | UTC everywhere. `date_default_timezone_set('UTC')` and `SET time_zone = '+00:00'`. Never trust a client clock. |
| **Any admin can do anything** | Flat permissions by explicit decision. No roles. Do not add a role column without being asked. |

---

## 3. Where the invariants live

Every rule has exactly one owner. If a rule is in the wrong place, that is a
bug worth fixing on sight.

| Rule | Owner | Where |
|---|---|---|
| No two active entries share a seq | MySQL | `uq_entries_seq` |
| Ticket unique per service per day | MySQL | `uq_entries_ticket` |
| One active entry per phone / per email | MySQL | `uq_active_phone`, `uq_active_email` (generated columns) |
| One active ban per phone / per email | MySQL | `uq_ban_email`, `uq_ban_phone` (generated columns) |
| Join ordering under concurrency | PHP + MySQL | `SELECT ... FOR UPDATE` on the service row in `api/join.php` |
| No join against an active ban | PHP | Re-checked *inside* the join transaction |
| SERVED holds no PII | PHP | `api/admin/check-in.php`, one transaction |
| Now-serving never goes backwards | PHP | `api/admin/call-next.php` refuses while another is CALLED |
| Presence check + grace window | PHP | `api/join.php` |
| Policy values | MySQL | `policy` table, read via `lib/policy.php` |

**Never** put ordering, uniqueness or PII-purging logic in JavaScript.

---

## 4. Layout

```
queue-buddy/
  install.php              one-time setup. NOT self-deleting (see README)
  config.php               written by install.php. DO NOT COMMIT.
  index.php                public queue page
  admin/                   staff console (session gated)
  api/                     public endpoints
    join.php status.php queue.php leave.php subscribe.php
  api/admin/               session-gated endpoints
    login.php dashboard.php call-next.php recall.php check-in.php
    no-show.php ban.php unban.php bans.php presence.php open.php services.php
    password.php
  lib/
    bootstrap.php          entry point for everything. install guard + UTC
    db.php                 PDO singleton, 503 on failure
    helpers.php            normalisation, presence codes, position, bans
    auth.php               session, CSRF, login, logout
    policy.php             policy table reader (R25)
    push.php               VAPID + web push sender (best effort)
  sql/schema.sql           the invariants, in SQL
  sw.js                    service worker. MUST stay at the root for scope
  scripts/                 verify.php, vapid.php, reset-password.php
```

---

## 5. Code conventions

- `declare(strict_types=1);` in every PHP file.
- Every endpoint starts with `require ... lib/bootstrap.php`. Never reach for
  `$_POST` directly — use `qb_input()`, `qb_str()`, `qb_require()`.
- Every refusal is `qb_fail(status, CODE, message)` with a **named** code
  (`BANNED`, `ALREADY_IN_QUEUE`, `PRESENCE_REQUIRED`, …). The UI switches on
  these strings; never change one without changing the client.
- Every write is one transaction. `beginTransaction()` → work → `commit()`,
  with `rollBack()` in every catch.
- Prepared statements only. No string-interpolated SQL, ever.
- Normalise through `qb_norm_email()` / `qb_norm_phone()` — never hand-roll
  a lowercase or `preg_replace` at a call site.
- Comments explain *why*, never *what*. No commented-out code.
- No new dependencies. If you think you need one, you almost certainly don't.

### Visual design

Follow the existing mockups: obsidian canvas, 1px borders, Plus Jakarta Sans
for UI and JetBrains Mono for tickets/codes/timestamps. Emerald
`#10b981` is the accent, amber `#fbbf24` is the paused/warning colour.
No serif headings, no purple gradients.

---

## 6. Working with the database

`sql/schema.sql` is idempotent (`CREATE TABLE IF NOT EXISTS`), so running it
twice is safe but will **not** migrate an existing table. For a schema change:

1. edit `sql/schema.sql`
2. add the corresponding migration to `sql/migrations/`
3. test against a throwaway database first

Generated-column trick: MySQL has no partial indexes. `active_phone`,
`active_email`, `active_email` (bans) and `active_phone` (bans) collapse to
`NULL` when the row is no longer live, and the unique index ignores NULLs.
That is how "one active place per person" is enforced. Do not replace it with
a check-then-insert in PHP.

---

## 7. Testing before you say it works

There is no test framework here, and that is fine — but these must pass.

```powershell
# every file parses
Get-ChildItem -Recurse -Filter *.php | ForEach-Object { C:\xampp\php\php.exe -l $_.FullName }

# the invariants, directly in SQL
C:\xampp\php\php.exe scripts/verify.php
```

`scripts/verify.php` runs the checks that map to the brief:

- 30 simultaneous joins produce seq 1..30, no duplicates, no gaps (T-R22)
- zero SERVED rows holding PII (R15)
- zero subscriptions attached to inactive entries
- zero duplicate seqs per service per day

If you changed anything touching joins, check-in or bans, **run it**.

---

## 8. Things that will bite you

- **`install.php` does not delete itself** in this build. On a live host you
  must remove it manually. `README.md` lists the exact files.
- **`config.php` holds DB credentials.** It must not be fetchable over HTTP.
- **Call-next is intentionally not idempotent.** Two taps call two people.
  That is a product decision, not a bug. The button disables in flight.
- **Check-in only accepts CALLED.** A WAITING entry must be called first.
- **The generated columns are `STORED`, not `VIRTUAL`.** A `VIRTUAL` index
  would not enforce uniqueness the same way on every MySQL version in use.
- **`FOR UPDATE` needs a transaction.** If you see lock waits, check that
  `beginTransaction()` happens before the `SELECT ... FOR UPDATE`.
- **Never store or compare a password by hand.** Always `password_hash()` and
  `password_verify()`. A password change must regenerate the session id, and
  must require the current password — the one exception is
  `scripts/reset-password.php`, which is a deliberate server-side recovery path.
- **`scripts/reset-password.php` bypasses the old password.** It refuses to run
  over HTTP, but it must not exist on a live host. See README.md.

---

## 9. Before you hand back

- [ ] `php -l` clean on every file you touched
- [ ] `scripts/verify.php` passes
- [ ] no new policy value hard-coded - it goes in the `policy` table
- [ ] no PII in a log line, an error message, or a public endpoint
- [ ] every new refusal has a named code and a client branch
- [ ] the change does not break the responsive layouts at 320px
- [ ] no new file added to `scripts/` without a line in the README delete-list
