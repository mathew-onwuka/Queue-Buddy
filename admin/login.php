<?php
/**
 * Queue Buddy - admin login page
 */

declare(strict_types=1);

require dirname(__DIR__) . '/lib/bootstrap.php';

if (qb_admin() !== null) {
    header('Location: index.php');
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Queue Buddy — Staff sign in</title>
<script src="../assets/js/theme.js"></script>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=JetBrains+Mono:wght@400;500;700&display=swap" rel="stylesheet">
<script src="https://cdn.tailwindcss.com"></script>
<script>
tailwind.config = {
  theme: { extend: {
    fontFamily: {
      sans: ['"Plus Jakarta Sans"', '-apple-system', 'BlinkMacSystemFont', 'sans-serif'],
      mono: ['"JetBrains Mono"', 'monospace'],
    },
    colors: {
      brand: { 300:'#6ee7b7', 400:'#34d399', 500:'#10b981', 600:'#059669' },
      dark:  { bg:'#090a0f', card:'#11131a', cardSub:'#161922', border:'#232734' },
    },
    boxShadow: { glow: '0 0 0 1px rgba(255,255,255,.06), 0 20px 40px -15px rgba(0,0,0,.7)' },
  } }
}
</script>
<style>
  html, body { margin: 0; padding: 0; }
  body {
    background-color: #090a0f;
    font-family: 'Plus Jakarta Sans', sans-serif;
    color: #f1f5f9;
    -webkit-font-smoothing: antialiased;
  }
  .dot-grid { background-image: radial-gradient(rgba(255,255,255,.06) 1px, transparent 1px); background-size: 24px 24px; }
</style>
<link rel="stylesheet" href="../assets/css/theme.css">
</head>
<body class="min-h-screen dot-grid flex flex-col justify-between p-6">

  <header class="max-w-md w-full mx-auto flex items-center justify-between">
    <div class="flex items-center gap-2.5">
      <div class="h-8 w-8 rounded-xl bg-gradient-to-br from-brand-400 to-brand-600 flex items-center justify-center">
        <svg class="w-4 h-4 text-black" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M13 10V3L4 14h7v7l9-11h-7z"/>
        </svg>
      </div>
      <div>
        <div class="text-sm font-bold">Queue Buddy</div>
        <div class="text-[10px] text-slate-500 font-mono -mt-0.5">Staff console</div>
      </div>
    </div>
    <span class="flex items-center gap-1.5 text-[10px] font-mono text-slate-500">
      <span class="h-1.5 w-1.5 rounded-full bg-brand-500"></span> secure session
    </span>
    <button type="button" data-theme-toggle aria-label="Toggle color theme"
            class="rounded-xl border border-dark-border bg-dark-cardSub px-2.5 py-1.5 text-xs font-semibold text-slate-300 transition hover:border-brand-500/50">
      Theme
    </button>
  </header>

  <main class="max-w-md w-full mx-auto my-auto">
    <div class="rounded-3xl bg-dark-card border border-dark-border p-8 shadow-glow relative overflow-hidden">
      <div class="absolute -right-20 -top-20 w-44 h-44 bg-brand-500/10 rounded-full blur-3xl pointer-events-none"></div>

      <div class="h-12 w-12 rounded-2xl bg-gradient-to-br from-brand-400 to-brand-600 flex items-center justify-center mx-auto mb-4 shadow-lg shadow-brand-500/25">
        <svg class="w-6 h-6 text-black" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/>
        </svg>
      </div>

      <h1 class="text-lg font-extrabold text-center">Staff sign in</h1>
      <p class="text-xs text-slate-400 text-center mt-1 mb-6">
        Credentials were created during installation.
      </p>

      <form id="login-form" novalidate>
        <div class="space-y-4">
          <div>
            <label for="username" class="block text-[11px] font-semibold text-slate-400 mb-1.5">Username</label>
            <input id="username" name="username" autocomplete="username" required
                   class="w-full bg-dark-cardSub border border-dark-border rounded-xl px-3.5 py-2.5 text-sm text-white placeholder-slate-600 outline-none focus:border-brand-500 transition"
                   placeholder="admin">
          </div>

          <div>
            <label for="password" class="block text-[11px] font-semibold text-slate-400 mb-1.5">Password</label>
            <input id="password" name="password" type="password" autocomplete="current-password" required
                   class="w-full bg-dark-cardSub border border-dark-border rounded-xl px-3.5 py-2.5 text-sm text-white placeholder-slate-600 outline-none focus:border-brand-500 transition"
                   placeholder="••••••••">
          </div>
        </div>

        <div id="error" class="hidden mt-4 rounded-xl border border-red-900/40 bg-red-950/30 px-4 py-3 text-xs text-red-300"></div>

        <button id="submit" type="submit"
                class="mt-6 w-full py-3 rounded-xl bg-brand-500 hover:bg-brand-400 text-black font-bold text-sm transition active:scale-[.99] disabled:opacity-50">
          Sign in
        </button>
      </form>

      <div class="mt-5 pt-4 border-t border-dark-border flex items-center justify-center gap-4 text-[10px] font-mono text-slate-600">
        <span>CSRF protected</span>
        <span>·</span>
        <span>bcrypt hashed</span>
        <span>·</span>
        <span>HttpOnly</span>
      </div>
    </div>

    <div class="text-center mt-5">
      <a href="../" class="text-[11px] text-slate-500 hover:text-slate-300 transition">← Back to the queue</a>
    </div>
  </main>

  <footer class="max-w-md w-full mx-auto text-center text-[10px] text-slate-600 font-mono">
    Queue Buddy · staff access is logged
  </footer>

<script>
(function () {
  const form = document.getElementById('login-form');
  const errorBox = document.getElementById('error');
  const button = document.getElementById('submit');

  form.addEventListener('submit', async function (event) {
    event.preventDefault();
    errorBox.classList.add('hidden');
    button.disabled = true;
    button.textContent = 'Signing in…';

    try {
      const response = await fetch('../api/admin/login.php', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          username: document.getElementById('username').value,
          password: document.getElementById('password').value,
        }),
      });

      const data = await response.json().catch(function () { return null; });

      if (response.ok) {
        window.location.href = 'index.php';
        return;
      }

      errorBox.textContent = (data && data.message) || 'Those credentials were not recognised.';
      errorBox.classList.remove('hidden');
    } catch (e) {
      errorBox.textContent = 'Could not reach the server. Try again.';
      errorBox.classList.remove('hidden');
    }

    button.disabled = false;
    button.textContent = 'Sign in';
  });
})();
</script>
</body>
</html>
