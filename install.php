<?php
/**
 * Queue Buddy - installer (R20, R21)
 *
 * One page. Collects the database and admin credentials, proves the connection,
 * builds the schema, seeds the admin and a first queue, writes config.php.
 *
 * Deliberately NOT collected here:
 *   - presence codes. Phase2 v5 made them automatic; the first queue gets one
 *     generated at insert time and admins rotate from the dashboard.
 *
 * Deliberately NOT done here:
 *   - self deletion. This build leaves the files in place so the app can be
 *     re-installed during development. README.md lists exactly which files to
 *     delete on a live host.
 */

declare(strict_types=1);

require __DIR__ . '/lib/bootstrap.php';

if (qb_is_installed()) {
    http_response_code(200);
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Queue Buddy already installed</title>
        <style>
            body{margin:0;min-height:100vh;display:grid;place-items:center;background:#090a0f;color:#f1f5f9;
                 font-family:'Plus Jakarta Sans',system-ui,sans-serif;padding:24px}
            .card{max-width:520px;background:#11131a;border:1px solid #232734;border-radius:20px;padding:32px}
            h1{font-size:20px;margin:0 0 12px}
            p{color:#94a3b8;font-size:14px;line-height:1.6;margin:0 0 16px}
            a{display:inline-block;padding:10px 18px;border-radius:10px;background:#10b981;color:#04150f;
              font-weight:700;text-decoration:none;font-size:13px}
        </style>
    </head>
    <body>
        <div class="card">
            <h1>Queue Buddy is already installed</h1>
            <p>config.php exists, so setup cannot run again. If you need a clean install during
               development, delete <code>config.php</code> and drop the database, then reload this page.</p>
            <a href="index.php">Open the queue</a>
        </div>
    </body>
    </html>
    <?php
    exit;
}

/** @var array $errors */
$errors = [];
$done   = false;
$form   = [
    'db_host'     => $_POST['db_host'] ?? 'localhost',
    'db_port'     => $_POST['db_port'] ?? '3306',
    'db_name'     => $_POST['db_name'] ?? 'queue_buddy',
    'db_user'     => $_POST['db_user'] ?? 'root',
    'db_pass'     => $_POST['db_pass'] ?? '',
    'admin_user'  => $_POST['admin_user'] ?? '',
    'admin_pass'  => $_POST['admin_pass'] ?? '',
    'admin_pass2' => $_POST['admin_pass2'] ?? '',
    'svc_name'    => $_POST['svc_name'] ?? 'Queue Buddy Central',
    'svc_code'    => $_POST['svc_code'] ?? 'CB',
];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    // ---- validate ---------------------------------------------------------
    if ($form['db_host'] === '')  { $errors['db_host'] = 'Database hostname is required.'; }
    if ($form['db_name'] === '')  { $errors['db_name'] = 'Database name is required.'; }
    if ($form['db_user'] === '')  { $errors['db_user'] = 'Database user is required.'; }

    if (strlen($form['admin_user']) < 3) {
        $errors['admin_user'] = 'Use at least 3 characters.';
    }
    if (strlen($form['admin_pass']) < 8) {
        $errors['admin_pass'] = 'Use at least 8 characters.';
    } elseif ($form['admin_pass'] !== $form['admin_pass2']) {
        $errors['admin_pass2'] = 'The two passwords do not match.';
    }
    if ($form['svc_name'] === '') { $errors['svc_name'] = 'Give the first queue a name.'; }
    if (!preg_match('/^[A-Za-z0-9]{2,8}$/', $form['svc_code'])) {
        $errors['svc_code'] = 'Use 2 to 8 letters or digits, e.g. CB.';
    }

    // ---- connect ----------------------------------------------------------
    $pdo = null;
    if (!$errors) {
        $dsn = sprintf(
            'mysql:host=%s;port=%d;charset=utf8mb4',
            $form['db_host'],
            (int) $form['db_port']
        );
        try {
            $pdo = new PDO($dsn, $form['db_user'], $form['db_pass'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
        } catch (PDOException $e) {
            $errors['db'] = 'Could not connect: ' . $e->getMessage();
        }
    }

    // ---- build the database ----------------------------------------------
    if (!$errors && $pdo instanceof PDO) {
        try {
            $pdo->exec('CREATE DATABASE IF NOT EXISTS `' . str_replace('`', '', $form['db_name'])
                . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            $pdo->exec('USE `' . str_replace('`', '', $form['db_name']) . '`');
            $pdo->exec("SET time_zone = '+00:00'");

            $schemaPath = __DIR__ . '/sql/schema.sql';
            if (!is_file($schemaPath)) {
                throw new RuntimeException('sql/schema.sql is missing.');
            }

            // Run the schema statement by statement.
            $sql = (string) file_get_contents($schemaPath);
            $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? $sql;

            foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
                if ($statement !== '') {
                    $pdo->exec($statement);
                }
            }

            // ---- seed the admin ------------------------------------------
            $st = $pdo->prepare('SELECT COUNT(*) FROM admins WHERE username = ?');
            $st->execute([$form['admin_user']]);
            if ((int) $st->fetchColumn() === 0) {
                $ins = $pdo->prepare('INSERT INTO admins (username, password_hash) VALUES (?, ?)');
                $ins->execute([
                    $form['admin_user'],
                    password_hash($form['admin_pass'], PASSWORD_DEFAULT),
                ]);
            }

            // ---- seed the first queue, presence code generated here ------
            $st = $pdo->prepare('SELECT COUNT(*) FROM services WHERE code = ?');
            $st->execute([strtoupper($form['svc_code'])]);
            if ((int) $st->fetchColumn() === 0) {
                $code = qb_generate_presence_code($form['svc_code']);
                $ins  = $pdo->prepare(
                    'INSERT INTO services (name, code, presence_code, location, description)
                          VALUES (?, ?, ?, ?, ?)'
                );
                $ins->execute([
                    $form['svc_name'],
                    strtoupper($form['svc_code']),
                    $code,
                    'Main corridor',
                    'First queue created by the installer.',
                ]);
            }

            // ---- write config.php ----------------------------------------
            $config = [
                'db' => [
                    'host' => $form['db_host'],
                    'port' => (int) $form['db_port'],
                    'name' => $form['db_name'],
                    'user' => $form['db_user'],
                    'pass' => $form['db_pass'],
                ],
                'app' => [
                    'installed_at' => gmdate('c'),
                    'version'      => '1.0.0',
                    'timezone'     => 'UTC',
                ],
                // Filled in later by the push step; harmless placeholders now.
                'vapid' => [
                    'subject'    => '',
                    'publicKey'  => '',
                    'privateKey' => '',
                ],
            ];

            $php = "<?php\n"
                 . "/**\n"
                 . " * Queue Buddy configuration.\n"
                 . " * Written by install.php on " . gmdate('c') . ".\n"
                 . " * Keep this file out of reach over HTTP. See README.md.\n"
                 . " */\n\n"
                 . 'return ' . var_export($config, true) . ";\n";

            // ---- write the config, preferring a location above the web root --
            $placement = qb_write_config($php);

            // ---- deny anything that should not be fetchable -----------------
            $hardening = qb_harden_webroot();

            // ---- prove the protection rather than assume it -----------------
            $protection = qb_verify_config_protection();

            $results = [
                'config_path'     => $placement['path'],
                'above_webroot'   => $placement['above_webroot'],
                'hardened_files'  => $hardening['files'],
                'protection'      => $protection,
            ];

            $done = true;
        } catch (Throwable $e) {
            $errors['db'] = 'Setup failed: ' . $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Queue Buddy — Installation</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=JetBrains+Mono:wght@400;500;700&display=swap" rel="stylesheet">
<script src="https://cdn.tailwindcss.com"></script>
<script>
tailwind.config = {
  theme: { extend: {
    fontFamily: {
      sans: ['"Plus Jakarta Sans"', 'system-ui', 'sans-serif'],
      mono: ['"JetBrains Mono"', 'monospace'],
    },
    colors: {
      brand: { 400:'#34d399', 500:'#10b981', 600:'#059669' },
      dark: { bg:'#090a0f', card:'#11131a', sub:'#161922', border:'#232734' },
    },
  } }
}
</script>
<style>
  body{background:#090a0f;font-family:'Plus Jakarta Sans',sans-serif;color:#f1f5f9;margin:0;
       -webkit-font-smoothing:antialiased}
  .dot-grid{background-image:radial-gradient(rgba(255,255,255,.06) 1px,transparent 1px);background-size:24px 24px}
  .field{width:100%;background:#161922;border:1px solid #232734;border-radius:12px;padding:10px 14px;
         font-size:13px;color:#fff;outline:none;transition:border-color .15s}
  .field:focus{border-color:#10b981}
  .field::placeholder{color:#475569}
  .field-mono{font-family:'JetBrains Mono',monospace}
  .label{display:block;font-size:11px;font-weight:600;color:#94a3b8;margin-bottom:6px;letter-spacing:.02em}
  .err{font-size:11px;color:#f87171;margin-top:5px}
  .btn{background:#10b981;color:#04150f;font-weight:700;border-radius:12px;padding:12px 22px;font-size:13px;
       border:none;cursor:pointer;transition:background .15s}
  .btn:hover{background:#34d399}
</style>
</head>
<body class="min-h-screen dot-grid flex flex-col justify-between p-6 selection:bg-brand-500 selection:text-black">

  <header class="max-w-3xl w-full mx-auto flex items-center justify-between">
    <div class="flex items-center gap-3">
      <div class="h-8 w-8 rounded-xl bg-gradient-to-br from-brand-400 to-brand-600 flex items-center
                  justify-center font-extrabold text-black text-xs">QB</div>
      <div>
        <div class="text-sm font-bold">Queue Buddy</div>
        <div class="text-[10px] text-slate-500 font-mono">One-time installation</div>
      </div>
    </div>
    <span class="px-2.5 py-1 rounded-lg bg-brand-500/10 text-brand-400 border border-brand-500/20
                 font-bold text-xs"><?= $done ? 'Complete' : 'Setup' ?></span>
  </header>

  <main class="max-w-3xl w-full mx-auto my-auto">

    <?php if ($done): ?>
      <?php
        $p = $results['protection'];
        $safe = $p['safe'];
      ?>
      <div class="rounded-3xl bg-dark-card border border-dark-border p-8">

        <div class="text-center">
          <div class="h-14 w-14 mx-auto rounded-2xl bg-brand-500/15 border border-brand-500/30 flex items-center
                      justify-center text-brand-400 mb-4">
            <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/>
            </svg>
          </div>
          <h1 class="text-xl font-extrabold">Installation complete</h1>
          <p class="text-sm text-slate-400 mt-2 max-w-md mx-auto">
            The schema is built, your admin account exists, and the first queue was created
            with an automatically generated presence code.
          </p>
        </div>

        <div class="mt-6 rounded-2xl bg-dark-sub border border-dark-border p-4 text-left">
          <div class="text-[10px] font-mono uppercase tracking-wider text-slate-500 mb-3">
            Configuration security
          </div>

          <div class="space-y-2.5">

            <div class="flex items-start gap-2.5">
              <span class="mt-0.5 h-4 w-4 shrink-0 rounded-full flex items-center justify-center text-[10px] <?= $results['above_webroot'] ? 'bg-brand-500/20 text-brand-400' : 'bg-warn-400/20 text-warn-300' ?>">
                <?= $results['above_webroot'] ? '&#10003;' : '!' ?>
              </span>
              <div class="min-w-0">
                <div class="text-[11px] font-semibold text-slate-200">
                  <?= $results['above_webroot'] ? 'config.php was placed outside the web root' : 'config.php had to stay inside the web root' ?>
                </div>
                <div class="text-[10px] font-mono text-slate-500 break-all mt-0.5">
                  <?= htmlspecialchars($results['config_path'], ENT_QUOTES) ?>
                </div>
              </div>
            </div>

            <div class="flex items-start gap-2.5">
              <span class="mt-0.5 h-4 w-4 shrink-0 rounded-full flex items-center justify-center text-[10px] <?= $results['hardened_files'] ? 'bg-brand-500/20 text-brand-400' : 'bg-slate-700 text-slate-400' ?>">
                <?= $results['hardened_files'] ? '&#10003;' : '&ndash;' ?>
              </span>
              <div class="min-w-0">
                <div class="text-[11px] font-semibold text-slate-200">
                  <?= $results['hardened_files'] ? 'Access rules written' : 'No access rules written' ?>
                </div>
                <div class="text-[10px] font-mono text-slate-500 break-all mt-0.5">
                  <?= $results['hardened_files'] ? htmlspecialchars(implode(', ', $results['hardened_files']), ENT_QUOTES) : 'Nothing needed changing' ?>
                </div>
              </div>
            </div>

            <div class="flex items-start gap-2.5">
              <span class="mt-0.5 h-4 w-4 shrink-0 rounded-full flex items-center justify-center text-[10px] <?= $safe ? 'bg-brand-500/20 text-brand-400' : 'bg-red-500/20 text-red-400' ?>">
                <?= $safe ? '&#10003;' : '&times;' ?>
              </span>
              <div class="min-w-0">
                <div class="text-[11px] font-semibold <?= $safe ? 'text-slate-200' : 'text-red-300' ?>">
                  <?= $safe ? 'Verified: the file is not readable over HTTP' : 'Could not verify the file is protected' ?>
                </div>
                <div class="text-[10px] text-slate-500 mt-0.5">
                  <?= htmlspecialchars($p['detail'], ENT_QUOTES) ?>
                </div>
              </div>
            </div>

          </div>
        </div>

        <div class="mt-4 rounded-2xl bg-warn-400/5 border border-warn-400/25 p-4 text-left">
          <div class="text-[10px] font-mono uppercase tracking-wider text-warn-300 mb-2">
            One manual step remains
          </div>
          <p class="text-[11px] text-slate-300 leading-relaxed">
            Delete these from the server. This build never deletes itself, so that you can
            re-install while developing.
          </p>
          <div class="mt-2.5 flex flex-wrap gap-1.5">
            <?php foreach (['install.php', 'sql/', 'scripts/', 'Agent.md'] as $item): ?>
              <code class="text-[10px] font-mono px-2 py-1 rounded bg-dark-bg border border-dark-border text-warn-200">
                <?= htmlspecialchars($item, ENT_QUOTES) ?>
              </code>
            <?php endforeach; ?>
          </div>
          <p class="text-[10px] text-slate-500 mt-2 leading-relaxed">
            <code class="font-mono">scripts/</code> holds the password-recovery tool, so this one
            matters. <code class="font-mono">README.md</code> explains why.
          </p>
        </div>

        <div class="mt-6 flex items-center justify-center gap-3">
          <a href="index.php"
             class="px-5 py-2.5 rounded-xl bg-brand-500 text-black font-bold text-xs">Open the queue</a>
          <a href="admin/"
             class="px-5 py-2.5 rounded-xl border border-dark-border bg-dark-sub text-slate-200 font-semibold text-xs">Admin dashboard</a>
        </div>
      </div>

    <?php else: ?>

      <div class="rounded-3xl bg-dark-card border border-dark-border p-8 relative overflow-hidden">
        <div class="absolute -right-20 -top-20 w-44 h-44 bg-brand-500/10 rounded-full blur-3xl pointer-events-none"></div>

        <h1 class="text-lg font-extrabold">Set up Queue Buddy</h1>
        <p class="text-xs text-slate-400 mt-1 mb-6">
          Database connection and your admin account. Presence codes are not configured here —
          they are generated automatically for every queue.
        </p>

        <?php if (!empty($errors['db'])): ?>
          <div class="mb-5 rounded-xl border border-red-900/40 bg-red-950/30 px-4 py-3 text-xs text-red-300">
            <?= htmlspecialchars($errors['db'], ENT_QUOTES) ?>
          </div>
        <?php endif; ?>

        <form method="post" novalidate>
          <div class="grid grid-cols-1 md:grid-cols-2 gap-x-5 gap-y-4">

            <div class="md:col-span-2">
              <div class="text-[10px] font-mono uppercase tracking-wider text-brand-400 font-semibold mb-3">
                1 · Database
              </div>
            </div>

            <div>
              <label class="label" for="db_host">Database hostname</label>
              <input class="field field-mono" id="db_host" name="db_host"
                     value="<?= htmlspecialchars($form['db_host'], ENT_QUOTES) ?>"
                     placeholder="localhost">
              <?php if (!empty($errors['db_host'])): ?><div class="err"><?= $errors['db_host'] ?></div><?php endif; ?>
            </div>

            <div>
              <label class="label" for="db_port">Port</label>
              <input class="field field-mono" id="db_port" name="db_port"
                     value="<?= htmlspecialchars($form['db_port'], ENT_QUOTES) ?>" placeholder="3306">
            </div>

            <div>
              <label class="label" for="db_name">Database name</label>
              <input class="field field-mono" id="db_name" name="db_name"
                     value="<?= htmlspecialchars($form['db_name'], ENT_QUOTES) ?>">
              <?php if (!empty($errors['db_name'])): ?><div class="err"><?= $errors['db_name'] ?></div><?php endif; ?>
            </div>

            <div>
              <label class="label" for="db_user">Database user</label>
              <input class="field field-mono" id="db_user" name="db_user"
                     value="<?= htmlspecialchars($form['db_user'], ENT_QUOTES) ?>">
              <?php if (!empty($errors['db_user'])): ?><div class="err"><?= $errors['db_user'] ?></div><?php endif; ?>
            </div>

            <div class="md:col-span-2">
              <label class="label" for="db_pass">Database password</label>
              <input class="field field-mono" id="db_pass" name="db_pass" type="password"
                     value="<?= htmlspecialchars($form['db_pass'], ENT_QUOTES) ?>"
                     placeholder="leave blank for a default XAMPP root">
            </div>

            <div class="md:col-span-2 pt-2">
              <div class="text-[10px] font-mono uppercase tracking-wider text-brand-400 font-semibold mb-3">
                2 · Administrator
              </div>
            </div>

            <div>
              <label class="label" for="admin_user">Admin username</label>
              <input class="field" id="admin_user" name="admin_user"
                     value="<?= htmlspecialchars($form['admin_user'], ENT_QUOTES) ?>" autocomplete="username">
              <?php if (!empty($errors['admin_user'])): ?><div class="err"><?= $errors['admin_user'] ?></div><?php endif; ?>
            </div>

            <div>
              <label class="label" for="admin_pass">Admin password</label>
              <input class="field" id="admin_pass" name="admin_pass" type="password" autocomplete="new-password">
              <?php if (!empty($errors['admin_pass'])): ?><div class="err"><?= $errors['admin_pass'] ?></div><?php endif; ?>
            </div>

            <div class="md:col-span-2">
              <label class="label" for="admin_pass2">Repeat password</label>
              <input class="field" id="admin_pass2" name="admin_pass2" type="password" autocomplete="new-password">
              <?php if (!empty($errors['admin_pass2'])): ?><div class="err"><?= $errors['admin_pass2'] ?></div><?php endif; ?>
            </div>

            <div class="md:col-span-2 pt-2">
              <div class="text-[10px] font-mono uppercase tracking-wider text-brand-400 font-semibold mb-3">
                3 · First queue
              </div>
            </div>

            <div>
              <label class="label" for="svc_name">Queue name</label>
              <input class="field" id="svc_name" name="svc_name"
                     value="<?= htmlspecialchars($form['svc_name'], ENT_QUOTES) ?>">
              <?php if (!empty($errors['svc_name'])): ?><div class="err"><?= $errors['svc_name'] ?></div><?php endif; ?>
            </div>

            <div>
              <label class="label" for="svc_code">Ticket prefix</label>
              <input class="field field-mono uppercase" id="svc_code" name="svc_code" maxlength="8"
                     value="<?= htmlspecialchars($form['svc_code'], ENT_QUOTES) ?>" placeholder="CB">
              <?php if (!empty($errors['svc_code'])): ?><div class="err"><?= $errors['svc_code'] ?></div><?php endif; ?>
            </div>

            <div class="md:col-span-2 rounded-xl bg-dark-sub border border-brand-500/20 px-4 py-3">
              <div class="text-[11px] font-semibold text-brand-400">Presence code is automatic</div>
              <p class="text-[11px] text-slate-400 mt-1 leading-relaxed">
                A corridor code such as <span class="font-mono text-slate-200">CB-47</span> is generated
                with this queue. Staff rotate it from the dashboard whenever they want to invalidate
                the one on the wall.
              </p>
            </div>
          </div>

          <div class="mt-7 flex items-center justify-between">
            <span class="text-[11px] text-slate-500 font-mono">Writes config.php and builds the schema</span>
            <button class="btn" type="submit">Install Queue Buddy</button>
          </div>
        </form>
      </div>
    <?php endif; ?>
  </main>

  <footer class="max-w-3xl w-full mx-auto flex items-center justify-between text-[10px] text-slate-600 font-mono">
    <span>Queue Buddy v1.0.0</span>
    <span>PHP <?= PHP_VERSION ?></span>
  </footer>
</body>
</html>
