# Queue Buddy

A live campus queue. People join from their phone by giving their details plus
the presence code posted in the corridor. They get a ticket number, watch their
position from any device, and get a full-screen alert when it is their turn.
Staff run the queue from a dashboard. Users and staff can choose light or dark
mode; the choice is saved in that browser and shared across the public and
admin pages.

React + Tailwind + PHP 8 + MySQL. No Node on the server, no daemons, no cron.
Runs on XAMPP for development and shared cPanel for production.

---

## What you need

- PHP 8.0 or newer with `pdo_mysql` and `openssl`
- MySQL 5.7+ / MariaDB 10.2+
- Apache (or any web server that runs PHP)
- HTTPS for Web Push in production (`localhost` is exempt)

---

## Install

1. Copy this folder to your web root. On XAMPP that is
   `C:\xampp\htdocs\queue-buddy`; on cPanel it is usually `public_html`.
2. Make sure the folder is writable by the web server — the installer writes
   `config.php` into it.
3. Open `http://localhost/queue-buddy/install.php`.
4. Fill in:
   - **Database** — hostname, port, name, user, password
   - **Administrator** — the username and password you will sign in with
   - **First queue** — a name and a ticket prefix such as `CB`
5. Press **Install Queue Buddy**.

The installer creates the database if it does not exist, builds the schema,
seeds your admin account, creates the first queue, and writes `config.php`.

> **There is no presence-code field in the installer.** Presence codes are
> generated automatically, one per queue, the moment a queue is created.
> The first queue gets one during installation; every queue you add later gets
> one the same way.

### Optional: enable browser push

Push reaches people whose tab is closed. It is a bonus — the full-screen
takeover alert always fires for anyone with the page open, whether or not push
works.

```powershell
C:\xampp\php\php.exe scripts/vapid.php
```

That writes a VAPID key pair into `config.php`. Browsers can then subscribe at
join time. If you skip this step, everything still works; only the closed-tab
notification is missing.

---

## After installation: delete these files

The installer does **not** delete itself in this build, so that you can re-run
setup while developing. On a live host, remove the following before you tell
anyone the site is up:

| Delete | Why |
|---|---|
| `install.php` | It can recreate the schema and seed a new admin. Leaving it is an open door. |
| `sql/` | The schema file is not secret, but there is no reason to serve it. |
| `scripts/` | **Contains `reset-password.php`, which changes any admin password without the old one.** See below. |
| `Agent.md` | Internal developer notes. |
| `README.md` | Optional. Keep it if you like; it does not expose anything. |

**Do not Delete the config file.** The app cannot run without it.

### About `scripts/`

`scripts/` holds three command-line tools:

| File | What it does | Risk if left on the host |
|---|---|---|
| `reset-password.php` | Sets any admin password with no old password required | **High** — anyone who can run PHP CLI on the server can take over the console |
| `verify.php` | Runs invariant checks; creates and deletes a scratch queue | Low — writes test data |
| `vapid.php` | Generates the VAPID key pair | Low |

`reset-password.php` refuses to run over HTTP (it checks `PHP_SAPI`), so a browser request gets 403. But on shared hosting, "no shell access" is not the same as "this file is harmless" - a compromised account or a badly scoped cron job could still reach it. **Delete the whole `scripts/` folder when you go
live.** Keep a copy somewhere offline first if you want the recovery path back;
you can upload it again if you ever lock yourself out.


### config.php protection is automatic

You do not have to do anything. The installer handles it and then proves it
worked, on the success screen.

**What it does, in order:**

1. **Tries to put `config.php` above the web root.** On cPanel that is one level
   up from `public_html`; on XAMPP it is one level up from `htdocs`. A file
   there has no URL at all, which is the strongest protection available.
2. **If the host will not allow that**, it writes `config.php` into the project
   folder instead, then writes `.htaccess` rules denying it.
3. **Writes deny rules either way** for `sql/`, `scripts/`, and any
   `.md`, `.sql`, `.bak`, `.old`, `.log` file - so the docs and schema are not
   served, and a stray `config.php.bak` cannot leak.
4. **Fetches `config.php` over HTTP and checks the reply.** The success screen
   shows a green tick or a red cross based on what actually came back, not on
   what it hoped would happen.

**Where it ended up** is printed on the success screen with the full path, so
you always know which of the two cases applies to your host.

#### Why an empty 200 is not a failure

PHP files are executed, not served. A request for `config.php` on a server with
working PHP returns `200` with an **empty body** - the file ran, produced no
output, and the credentials were never sent. That counts as safe.

The genuine risks are narrower than they look:

- a host that stops executing PHP (misconfiguration), which serves the source
- **backup copies** - `config.php.bak` is served as plain text, credentials and all

The deny rules cover both, which is why they match `config\.php(\..*)?$` rather
than just the exact filename.

#### If the success screen shows a red cross

The installer could not confirm protection. Check by hand:

```
https://yoursite/queue-buddy/config.php
```

- **403** or a **blank page** - fine
- **source code** - the file is exposed. Move it above the web root yourself,
  or ask the host to enable `AllowOverride` so the `.htaccess` takes effect.

#### If your host ignores .htaccess

Some hosts set `AllowOverride None`, which makes `.htaccess` do nothing. In that
case move the file manually:

1. Download `config.php` from the server
2. Put it one level above the web root as `queue-buddy-config.php`
3. Delete the copy inside the project folder

The app looks in both places, so it keeps working. No code change needed.

#### Moving it yourself later

The search order is: `config.php` in the project folder first, then
`queue-buddy-config.php` above the web root. To pin an exact location
regardless, define the constant before the bootstrap runs:

```php
define('QB_CONFIG_OVERRIDE', '/var/secrets/queue-buddy.php');
```

---
## Re-installing during development

1. Delete the config file
2. Drop the database (`DROP DATABASE queue_buddy;`)
3. Reload `install.php`

the guard blocks setup while a config file exists, so step 1
is required.

---

## The pages

| URL | Who | What |
|---|---|---|
| `/` | Anyone | Live queue, join form, ticket tracker, light/dark mode, takeover alert |
| `/admin/login.php` | Staff | Sign in |
| `/admin/` | Staff | Desk caller, queues & presence codes, banned registry, account, light/dark mode |

### User queue status

The public page restores a ticket from the same browser so its live status can
be checked. When that ticket has been served, left, banned, or is no longer
found in today's queue, the saved ticket is cleared and the page returns to
**No active queue** instead of showing details from an old queue. Ticket
number, position, number ahead, and wait estimate are shown only for a
confirmed active ticket.

### Theme preference

Use the **Light** or **Dark** button in the public header or admin console.
The staff sign-in page also has a theme button. The preference is stored in
browser local storage, so it remains selected on later visits from that
browser and applies across the public and admin pages. It is not a server-wide
setting; each user's browser can choose independently.

### Admin console tabs

- **Desk caller** — who is at the desk, call next, check in, no-show, recall,
  ban. Shows today's counts and the current presence code.
- **Queues & codes** — every queue with its presence code. Rotate a code or set
  a custom one. Create a new queue; its code is generated for you.
- **Banned registry** — active and lifted bans, with the reason, who issued it
  and when. Lift a ban to let that person back in.
- **Account** — change your own password, and see how to recover access if you
  lose it.

---

## Changing an admin password

Two ways, depending on whether you can still sign in.

**Signed in** - open the **Account** tab, enter the current password, then the
new one twice. The change regenerates your session id, so any other device
signed in as that admin is logged out.

**Locked out** - run the recovery script on the server:

```powershell
C:\xampp\php\php.exe scripts\reset-password.php
C:\xampp\php\php.exe scripts\reset-password.php --user admin --pass "new secret"
```

There is no reset-by-email flow because Queue Buddy never sends email. The
script is the only recovery path, and it is also why `scripts/` must be deleted
before the site goes live.

Passwords are stored with `password_hash()` (bcrypt) and rehashed automatically
on next login if PHP's default algorithm changes.


---

## How it works, briefly

**Position is never stored.** It is `COUNT(WAITING with a smaller seq) + 1`,
calculated on read. Leaving is free, the 30-join test passes by construction,
and there is no update storm when someone drops out.

**The database enforces the rules.** Unique indexes stop two people sharing a
position, a ticket number, or a live place. MySQL has no partial indexes, so
"one active place per person" uses generated columns that become `NULL` once an
entry is finished.

**Joins are serialised.** `api/join.php` locks the service row with
`SELECT ... FOR UPDATE`, so thirty simultaneous joins get 1 to 30 in order.
The unique index is the backstop if that code were ever wrong.

**PII dies at check-in.** One transaction flips the entry to `SERVED` and blanks
the name, phone and email, and deletes the push subscriptions. A served row
keeps its ticket and timestamps for history.

**Bans outlive entries.** Entries lose their details; the `bans` table keeps the
normalised email and phone forever. Lifted, never deleted.

**The takeover is the guarantee.** The open page polls every 2 seconds and shows
a full-screen alert the moment the server says `CALLED`. Push is an extra for
closed tabs and is allowed to fail.

---

## Presence codes

- Generated automatically when a queue is created — `CB-47`, `AR-72`
- Shown on the dashboard so staff can write it on a poster or a corridor screen
- **Rotate** invalidates the old code after a 60-second grace window, so someone
  halfway through the join form is not thrown out
- **Override** sets a code of your choosing, for example to match a whiteboard
  that is already printed

The grace window is a policy value (`presence_grace_seconds`), not a constant.

---

## Policy values

Everything in brackets in the design brief lives in the `policy` table and is
read on each check. Changing a value needs no code change.

| Key | Default | Meaning |
|---|---|---|
| `poll_interval_ms` | 2000 | Public page refresh |
| `dashboard_poll_ms` | 3000 | Admin dashboard refresh |
| `presence_grace_seconds` | 60 | How long the old code keeps working |
| `recall_grace_minutes` | 5 | Before staff can mark a no-show |
| `est_wait_fallback_min` | 10 | Estimate until enough served history exists |
| `push_retry_attempts` | 3 | Push attempts before giving up |
| `leave_retention_days` | 30 | Retention window for a left entry |

---

## Verifying the build

```powershell
C:\xampp\php\php.exe scripts\verify.php
```

Checks the promises the design rests on, straight against the database:

- thirty joins produce positions 1 to 30, no duplicates, no gaps
- no two active entries share a position
- no two active entries share a phone or email
- no served row holds a name, phone or email
- no subscription is attached to a finished entry
- bans outlive entries and block rejoining
- lifting a ban restores eligibility

It creates a scratch queue, runs the checks and deletes the scratch queue
afterwards. Exit code is 0 when everything passes.

---

## Troubleshooting

**"Queue Buddy is already installed"**
`config.php` exists. Delete it and drop the database to start over.

**Blank page**
Open the browser console. If React fails to load, check that the CDN scripts in
`index.php` are reachable from your network. Babel is pinned to 7.26.4 on purpose - Babel 8 changed how `type="text/babel"` blocks are handled.

**"Can't reach the queue right now"**
The API returned 503. Check MySQL is running and the credentials in
`config.php` are correct.

**Push never arrives**
Normal on iOS unless the site is added to the home screen. On desktop, confirm
`/api/push-key.php` returns a non-empty `publicKey`, and that the site is on
HTTPS (or `localhost`). The takeover alert still works without push.

**VAPID generation fails**
The PHP CLI on Windows usually needs an explicit openssl config. The script
looks in `C:\xampp\php\extras\openssl\openssl.cnf` automatically. If yours is
elsewhere, set `OPENSSL_CONF` to its path.

**Locked out of the admin console**
Run `scripts/reset-password.php` on the server (see *Changing an admin
password*). If `scripts/` has already been deleted, re-upload just that one
file, run it, then delete it again.

---

## Layout

```
queue-buddy/
  index.php              public queue page
  install.php            one-time setup
  config.php             written by the installer. NEVER commit or serve.
  sw.js                  service worker (must sit at the root for scope)
  admin/                 staff console
  api/                   public endpoints
  api/admin/             session-gated endpoints
  assets/css/theme.css   light theme palette
  assets/js/theme.js     saved theme preference
  lib/                   bootstrap, db, helpers, auth, policy, push
  sql/schema.sql         the invariants, in SQL
  scripts/               verify.php, vapid.php, reset-password.php
```

`Agent.md` holds the developer contract: where each rule lives, the code
conventions, and the traps. Read it before changing anything.
