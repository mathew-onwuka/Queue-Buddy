<?php
/**
 * Queue Buddy - admin console
 *
 * Session gated. Everything the API returns here is authorised by the PHP
 * session cookie; this page only decides what to render.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/lib/bootstrap.php';

$admin = qb_admin();

if ($admin === null) {
    header('Location: login.php');
    exit;
}

$services = [];
foreach (qb_db()->query('SELECT service_id, code, name FROM services ORDER BY created_at ASC') as $s) {
    $services[] = ['code' => $s['code'], 'name' => $s['name']];
}

$boot = [
    'admin'    => ['username' => $admin['username']],
    'services' => $services,
    'primary'  => $services[0]['code'] ?? null,
    'api'      => '../api',
    'pollMs'   => qb_policy_int('dashboard_poll_ms'),
    'csrf'     => qb_csrf_token(),
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Queue Buddy — Staff Console</title>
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
      brand: { 300:'#6ee7b7', 400:'#34d399', 500:'#10b981', 600:'#059669', 700:'#047857', 900:'#064e3b' },
      dark:  { bg:'#090a0f', card:'#11131a', cardSub:'#161922', border:'#232734', borderSub:'#1a1d27' },
      warn:  { 300:'#fcd34d', 400:'#fbbf24', 500:'#f59e0b' },
    },
    boxShadow: {
      glow: '0 0 0 1px rgba(255,255,255,.06), 0 20px 40px -15px rgba(0,0,0,.7)',
    },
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
  .grid-pattern {
    background-image: radial-gradient(rgba(255,255,255,.06) 1px, transparent 1px);
    background-size: 24px 24px;
  }
  select option { background: #161922; color: #f1f5f9; }
  @keyframes qb-slide-up {
    from { transform: translateY(10px); opacity: 0; }
    to   { transform: translateY(0); opacity: 1; }
  }
  .qb-slide { animation: qb-slide-up .22s cubic-bezier(.22,1,.36,1) both; }
  .no-scrollbar::-webkit-scrollbar { display: none; }
  .no-scrollbar { -ms-overflow-style: none; scrollbar-width: none; }
</style>
<link rel="stylesheet" href="../assets/css/theme.css">
</head>
<body class="min-h-screen grid-pattern">
<div id="root"></div>

<script>
window.QB_ADMIN = <?= json_encode($boot, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>;
</script>

<script src="https://unpkg.com/react@18.3.1/umd/react.production.min.js" crossorigin></script>
<script src="https://unpkg.com/react-dom@18.3.1/umd/react-dom.production.min.js" crossorigin></script>
<script src="https://unpkg.com/@babel/standalone@7.26.4/babel.min.js"></script>

<script type="text/babel">
const { useState, useEffect, useCallback, useRef, useMemo } = React;

const BOOT = window.QB_ADMIN;
const API = BOOT.api;
const POLL_MS = BOOT.pollMs || 3000;

function ThemeToggle() {
  const [theme, setTheme] = useState(() => window.QBTheme.current());
  const nextTheme = theme === 'dark' ? 'light' : 'dark';

  return (
    <button
      type="button"
      onClick={() => setTheme(window.QBTheme.toggle())}
      aria-label={`Switch to ${nextTheme} mode`}
      className="inline-flex items-center gap-1.5 rounded-xl border border-dark-border bg-dark-cardSub px-2.5 py-1.5 text-xs font-semibold text-slate-300 transition hover:border-brand-500/50"
    >
      <Icon d={theme === 'dark' ? 'M12 3v1m0 16v1m9-9h-1M4 12H3m15.364 6.364l-.707-.707M6.343 6.343l-.707-.707m12.728 0l-.707.707M6.343 17.657l-.707.707M16 12a4 4 0 11-8 0 4 4 0 018 0z' : 'M20.354 15.354A9 9 0 018.646 3.646 9.003 9.003 0 0012 21a9.003 9.003 0 008.354-5.646z'} className="w-4 h-4" />
      {nextTheme === 'light' ? 'Light' : 'Dark'}
    </button>
  );
}

/* ------------------------------------------------------------------ */
/* api                                                                 */
/* ------------------------------------------------------------------ */
async function api(path, options = {}) {
  const opts = {
    credentials: 'same-origin',
    headers: {
      'Content-Type': 'application/json',
      'Accept': 'application/json',
      'X-CSRF-Token': BOOT.csrf,
    },
    ...options,
  };
  const res = await fetch(API + path, opts);
  let body = null;
  try { body = await res.json(); } catch (e) { body = null; }
  return { ok: res.ok, status: res.status, body };
}

function Icon({ d, className = 'w-4 h-4', stroke = 2 }) {
  return (
    <svg className={className} fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
      <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={stroke} d={d} />
    </svg>
  );
}

function Toast({ message, kind, onDone }) {
  useEffect(() => {
    const t = setTimeout(onDone, 3200);
    return () => clearTimeout(t);
  }, [message]);

  const tone = kind === 'error'
    ? 'border-red-900/50 bg-red-950/60 text-red-200'
    : 'border-brand-500/40 bg-brand-500/10 text-brand-200';

  return (
    <div className={`fixed bottom-5 left-1/2 -translate-x-1/2 z-[80] px-5 py-3 rounded-2xl border
                     text-xs font-semibold shadow-glow qb-slide ${tone}`} role="status">
      {message}
    </div>
  );
}

/* ================================================================== */
/* DESK CALLER                                                        */
/* ================================================================== */
function DeskCaller({ serviceCode, notify }) {
  const [data, setData] = useState(null);
  const [busy, setBusy] = useState(null);
  const [banTarget, setBanTarget] = useState(null);
  const [banReason, setBanReason] = useState('');

  const poll = useCallback(async () => {
    const { ok, body } = await api(`/admin/dashboard.php?service=${encodeURIComponent(serviceCode)}`);
    if (ok && body) setData(body);
  }, [serviceCode]);

  useEffect(() => {
    poll();
    const id = setInterval(poll, POLL_MS);
    return () => clearInterval(id);
  }, [poll]);

  async function act(path, payload, label) {
    setBusy(label);
    const { ok, body } = await api(path, { method: 'POST', body: JSON.stringify(payload) });
    setBusy(null);
    if (ok) {
      notify(body && body.message ? body.message : label + ' done');
      poll();
    } else {
      notify((body && body.message) || 'That did not work', 'error');
    }
  }

  const called = data ? data.active.find(a => a.status === 'CALLED') : null;
  const waiting = data ? data.active.filter(a => a.status === 'WAITING') : [];
  const nextUp = waiting[0] || null;

  async function submitBan() {
    if (!banTarget) return;
    await act('/admin/ban.php', { entry_id: banTarget.entry_id, reason: banReason || 'No reason given' }, 'Ban');
    setBanTarget(null);
    setBanReason('');
  }

  if (!data) {
    return <div className="text-center py-20 text-sm text-slate-500">Loading the queue…</div>;
  }

  return (
    <div className="grid grid-cols-12 gap-5">

      {/* left: now serving + controls */}
      <div className="col-span-12 lg:col-span-4 flex flex-col gap-5">

        <div className="rounded-3xl bg-dark-card border border-dark-border overflow-hidden shadow-glow">
          <div className="px-5 py-3.5 border-b border-dark-border flex items-center justify-between">
            <span className="text-[10px] font-mono uppercase tracking-wider text-slate-400 font-semibold">
              At the desk
            </span>
            <span className={`text-[10px] font-mono px-2 py-0.5 rounded border ${
              data.service.is_open
                ? 'bg-brand-500/10 text-brand-400 border-brand-500/25'
                : 'bg-slate-800 text-slate-400 border-slate-700'
            }`}>
              {data.service.is_open ? 'OPEN' : 'CLOSED'}
            </span>
          </div>

          <div className="p-6 text-center">
            {called ? (
              <>
                <div className="text-5xl font-extrabold font-mono text-white tracking-tight mb-1">
                  {called.ticket_no}
                </div>
                <div className="text-sm text-slate-300 font-semibold">{called.name}</div>
                <div className="text-[11px] text-slate-500 mt-1">{called.phone}</div>
                <div className="text-[10px] font-mono text-warn-400 mt-2">CALLED — waiting at desk</div>

                <div className="grid grid-cols-2 gap-2 mt-5">
                  <button
                    onClick={() => act('/admin/check-in.php', { entry_id: called.entry_id }, 'Check in')}
                    disabled={busy !== null}
                    className="py-2.5 rounded-xl bg-brand-500 hover:bg-brand-400 disabled:opacity-40 text-black font-bold text-xs transition active:scale-95"
                  >
                    {busy === 'Check in' ? '…' : 'Check in'}
                  </button>
                  <button
                    onClick={() => act('/admin/no-show.php', { entry_id: called.entry_id }, 'No-show')}
                    disabled={busy !== null}
                    className="py-2.5 rounded-xl bg-dark-cardSub border border-dark-border hover:border-warn-400/40 disabled:opacity-40 text-slate-300 font-semibold text-xs transition"
                  >
                    No-show
                  </button>
                  <button
                    onClick={() => act('/admin/recall.php', { service: serviceCode }, 'Recall')}
                    disabled={busy !== null}
                    className="py-2.5 rounded-xl bg-dark-cardSub border border-dark-border hover:border-brand-500/40 disabled:opacity-40 text-slate-300 font-semibold text-xs transition"
                  >
                    Recall
                  </button>
                  <button
                    onClick={() => setBanTarget(called)}
                    disabled={busy !== null}
                    className="py-2.5 rounded-xl bg-dark-cardSub border border-dark-border hover:border-red-800/60 disabled:opacity-40 text-red-400 font-semibold text-xs transition"
                  >
                    Ban
                  </button>
                </div>
              </>
            ) : (
              <>
                <div className="text-5xl font-extrabold font-mono text-slate-700 mb-2">—</div>
                <div className="text-xs text-slate-500">Nobody is being served</div>

                {nextUp && (
                  <div className="mt-5 rounded-2xl bg-dark-cardSub border border-dark-border p-3">
                    <div className="text-[10px] font-mono uppercase tracking-wider text-slate-500 mb-1">
                      Next in line
                    </div>
                    <div className="font-mono font-bold text-white text-lg">{nextUp.ticket_no}</div>
                    <div className="text-[11px] text-slate-400">{nextUp.name}</div>
                  </div>
                )}

                <button
                  onClick={() => act('/admin/call-next.php', { service: serviceCode }, 'Call next')}
                  disabled={busy !== null || !nextUp}
                  className="mt-4 w-full py-3 rounded-xl bg-brand-500 hover:bg-brand-400 disabled:opacity-40 disabled:cursor-not-allowed text-black font-bold text-sm transition active:scale-95"
                >
                  {busy === 'Call next' ? 'Calling…' : 'Call next'}
                </button>
              </>
            )}
          </div>
        </div>

        {/* presence code */}
        <div className="rounded-3xl bg-dark-card border border-brand-500/25 p-5 shadow-glow">
          <div className="flex items-center justify-between mb-2">
            <span className="text-[10px] font-mono uppercase tracking-wider text-brand-400 font-semibold">
              Presence code
            </span>
            <button
              onClick={() => act('/admin/presence.php', { service: serviceCode }, 'Rotate code')}
              disabled={busy !== null}
              className="text-[10px] font-mono font-semibold px-2 py-1 rounded bg-brand-500/15 text-brand-400 border border-brand-500/30 hover:bg-brand-500/25 transition"
            >
              Rotate
            </button>
          </div>
          <div className="font-mono text-3xl font-bold tracking-[.18em] text-white">
            {data.service.presence_code}
          </div>
          <p className="text-[11px] text-slate-500 mt-1.5">
            Posted in the corridor. Rotating keeps the old code alive for 60s.
          </p>
        </div>

        {/* today */}
        <div className="rounded-3xl bg-dark-card border border-dark-border p-5">
          <div className="text-[10px] font-mono uppercase tracking-wider text-slate-400 font-semibold mb-3">
            Today
          </div>
          <div className="grid grid-cols-2 gap-3">
            {[
              ['Waiting', data.summary.WAITING, 'text-brand-400'],
              ['Served', data.summary.SERVED, 'text-white'],
              ['Left', data.summary.LEFT, 'text-slate-400'],
              ['Banned', data.summary.BANNED, 'text-red-400'],
            ].map(([label, value, tone]) => (
              <div key={label} className="rounded-xl bg-dark-cardSub border border-dark-border px-3 py-2">
                <div className="text-[9px] uppercase font-semibold text-slate-500 tracking-wider">{label}</div>
                <div className={`text-xl font-extrabold font-mono ${tone}`}>{value}</div>
              </div>
            ))}
          </div>
        </div>
      </div>

      {/* right: the queue */}
      <div className="col-span-12 lg:col-span-8">
        <div className="rounded-3xl bg-dark-card border border-dark-border overflow-hidden shadow-glow">
          <div className="px-5 py-4 border-b border-dark-border flex items-center justify-between">
            <div>
              <h2 className="text-sm font-bold text-white">Live queue</h2>
              <p className="text-[11px] text-slate-500 mt-0.5">
                {data.service.name} · refreshes every {Math.round(POLL_MS / 1000)}s
              </p>
            </div>
            <span className="text-[10px] font-mono px-2 py-1 rounded bg-dark-cardSub border border-dark-border text-slate-400">
              {waiting.length} waiting
            </span>
          </div>

          {data.active.length === 0 ? (
            <div className="py-16 text-center text-sm text-slate-500">The queue is empty.</div>
          ) : (
            <div className="divide-y divide-dark-border/60">
              {data.active.map(row => (
                <div key={row.entry_id}
                     className={`px-5 py-3.5 flex items-center gap-3 ${
                       row.status === 'CALLED' ? 'bg-warn-400/5' : 'hover:bg-dark-cardSub/40'
                     } transition`}>
                  <div className="w-8 shrink-0 text-center">
                    <span className={`font-mono text-xs font-bold ${
                      row.status === 'CALLED' ? 'text-warn-400' : 'text-slate-500'
                    }`}>
                      {row.status === 'CALLED' ? '●' : String(row.position).padStart(2, '0')}
                    </span>
                  </div>

                  <span className={`font-mono font-bold text-xs px-2 py-1 rounded shrink-0 ${
                    row.status === 'CALLED'
                      ? 'bg-warn-400/20 text-warn-300 border border-warn-400/40'
                      : 'bg-brand-500/10 text-brand-300 border border-brand-500/25'
                  }`}>
                    {row.ticket_no}
                  </span>

                  <div className="min-w-0 flex-1">
                    <div className="text-xs font-semibold text-white truncate">{row.name}</div>
                    <div className="text-[10px] text-slate-500 truncate">
                      {row.phone} · {row.email}
                    </div>
                  </div>

                  <div className="shrink-0 text-right">
                    {row.status === 'CALLED' ? (
                      <span className="text-[10px] font-mono text-warn-400">AT DESK</span>
                    ) : (
                      <span className="text-[10px] font-mono text-slate-500">Position {row.position}</span>
                    )}
                  </div>

                  <button
                    onClick={() => setBanTarget(row)}
                    className="shrink-0 h-7 w-7 rounded-lg border border-dark-border hover:border-red-800/60 hover:bg-red-950/30 flex items-center justify-center text-slate-500 hover:text-red-400 transition"
                    title="Ban this person"
                  >
                    <Icon d="M18.364 18.364A9 9 0 005.636 5.636m12.728 12.728A9 9 0 015.636 5.636m12.728 12.728L5.636 5.636" className="w-3.5 h-3.5" />
                  </button>
                </div>
              ))}
            </div>
          )}
        </div>
      </div>

      {/* ban dialog */}
      {banTarget && (
        <div className="fixed inset-0 z-[70] flex items-center justify-center p-4"
             style={{ background: 'rgba(4,6,10,.85)', backdropFilter: 'blur(6px)' }}>
          <div className="w-full max-w-md rounded-3xl bg-dark-card border border-dark-border p-6 shadow-glow qb-slide">
            <h3 className="text-base font-bold text-white">Ban {banTarget.ticket_no}</h3>
            <p className="text-xs text-slate-400 mt-1.5 leading-relaxed">
              They are removed from the queue and cannot rejoin with this phone or email
              until the ban is lifted.
            </p>
            <label className="block text-[11px] font-semibold text-slate-400 mt-4 mb-1.5">Reason</label>
            <input value={banReason} onChange={e => setBanReason(e.target.value)}
                   placeholder="Repeated queue jumping"
                   className="w-full bg-dark-cardSub border border-dark-border rounded-xl px-3.5 py-2.5 text-sm text-white placeholder-slate-600 outline-none focus:border-brand-500" />
            <div className="flex gap-2 mt-5">
              <button onClick={() => { setBanTarget(null); setBanReason(''); }}
                      className="flex-1 py-2.5 rounded-xl bg-dark-cardSub border border-dark-border text-slate-300 text-xs font-semibold">
                Cancel
              </button>
              <button onClick={submitBan} disabled={busy !== null}
                      className="flex-1 py-2.5 rounded-xl bg-red-600 hover:bg-red-500 disabled:opacity-40 text-white text-xs font-bold">
                Ban person
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
}

/* ================================================================== */
/* QUEUES & PRESENCE                                                  */
/* ================================================================== */
function QueuesPanel({ notify, onChanged }) {
  const [services, setServices] = useState(null);
  const [busy, setBusy] = useState(null);
  const [form, setForm] = useState({ name: '', code: '', location: '', description: '', avg_minutes: '10' });
  const [error, setError] = useState(null);
  const [overrideFor, setOverrideFor] = useState(null);
  const [overrideCode, setOverrideCode] = useState('');

  const load = useCallback(async () => {
    const { ok, body } = await api('/admin/services.php');
    if (ok && body) setServices(body.services);
  }, []);

  useEffect(() => { load(); }, [load]);

  async function createQueue(e) {
    e.preventDefault();
    setError(null);
    setBusy('create');
    const { ok, body } = await api('/admin/services.php', { method: 'POST', body: JSON.stringify(form) });
    setBusy(null);
    if (ok) {
      notify(`Queue created — presence code ${body.presence_code}`);
      setForm({ name: '', code: '', location: '', description: '', avg_minutes: '10' });
      load();
      if (onChanged) onChanged();
    } else {
      setError((body && body.message) || 'Could not create the queue.');
    }
  }

  async function rotate(code, override) {
    setBusy('rotate-' + code);
    const payload = { service: code };
    if (override) payload.code = override;
    const { ok, body } = await api('/admin/presence.php', { method: 'POST', body: JSON.stringify(payload) });
    setBusy(null);
    if (ok) {
      notify(`Code rotated: ${body.previous} → ${body.presence_code}`);
      setOverrideFor(null);
      setOverrideCode('');
      load();
    } else {
      notify((body && body.message) || 'Could not rotate the code', 'error');
    }
  }

  if (!services) return <div className="text-center py-20 text-sm text-slate-500">Loading queues…</div>;

  return (
    <div className="grid grid-cols-12 gap-5">

      {/* queue cards */}
      <div className="col-span-12 lg:col-span-8">
        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
          {services.map(s => (
            <div key={s.code}
                 className={`rounded-3xl bg-dark-card border p-5 flex flex-col justify-between ${
                   s.is_open ? 'border-dark-border' : 'border-warn-400/30'
                 }`}>
              <div>
                <div className="flex items-start justify-between gap-2">
                  <div className="min-w-0">
                    <div className="flex items-center gap-1.5">
                      <span className={`h-2 w-2 rounded-full ${s.is_open ? 'bg-brand-500' : 'bg-warn-400'}`}></span>
                      <span className="text-[10px] font-mono font-semibold uppercase tracking-wider text-brand-400">
                        {s.code}
                      </span>
                      <span className={`text-[9px] font-mono px-1.5 py-0.5 rounded border ${
                        s.is_open
                          ? 'bg-brand-500/10 text-brand-400 border-brand-500/25'
                          : 'bg-warn-400/10 text-warn-300 border-warn-400/25'
                      }`}>
                        {s.is_open ? 'OPEN' : 'CLOSED'}
                      </span>
                    </div>
                    <h3 className="text-sm font-bold text-white mt-1 truncate">{s.name}</h3>
                    <p className="text-[11px] text-slate-500 truncate">{s.location || 'No location set'}</p>
                  </div>
                  <div className="text-right shrink-0">
                    <div className="text-[9px] text-slate-500 font-mono">WAITING</div>
                    <div className="text-lg font-extrabold font-mono text-white">{s.waiting_count}</div>
                  </div>
                </div>

                <div className="mt-3 rounded-xl bg-dark-cardSub border border-brand-500/30 p-3">
                  <div className="flex items-center justify-between">
                    <div>
                      <div className="text-[9px] font-mono uppercase tracking-wider text-brand-400 font-semibold">
                        Presence code
                      </div>
                      <div className="font-mono text-xl font-bold tracking-[.16em] text-white mt-0.5">
                        {s.presence_code}
                      </div>
                    </div>
                    <div className="flex flex-col gap-1">
                      <button onClick={() => rotate(s.code)} disabled={busy !== null}
                              className="px-2.5 py-1 rounded-lg bg-brand-500 hover:bg-brand-400 disabled:opacity-40 text-black text-[10px] font-bold transition">
                        {busy === 'rotate-' + s.code ? '…' : 'Rotate'}
                      </button>
                      <button onClick={() => setOverrideFor(overrideFor === s.code ? null : s.code)}
                              className="px-2.5 py-1 rounded-lg bg-dark-card border border-dark-border text-slate-400 hover:text-white text-[10px] font-mono transition">
                        Override
                      </button>
                    </div>
                  </div>

                  {s.grace_active && (
                    <div className="text-[9px] font-mono text-warn-400 mt-2">
                      Previous code still valid until {s.grace_until}
                    </div>
                  )}

                  {overrideFor === s.code && (
                    <div className="mt-2 flex gap-1.5 qb-slide">
                      <input value={overrideCode}
                             onChange={e => setOverrideCode(e.target.value.toUpperCase())}
                             placeholder="CUSTOM-1"
                             maxLength={16}
                             className="flex-1 bg-dark-card border border-dark-border rounded-lg px-2 py-1 text-[11px] font-mono text-white outline-none focus:border-brand-500" />
                      <button onClick={() => rotate(s.code, overrideCode)}
                              disabled={overrideCode.length < 4 || busy !== null}
                              className="px-2 py-1 rounded-lg bg-brand-500 disabled:opacity-40 text-black text-[10px] font-bold">
                        Set
                      </button>
                    </div>
                  )}
                </div>
              </div>

              <div className="mt-3 pt-3 border-t border-dark-border flex items-center justify-between text-[10px]">
                <span className="text-slate-500 font-mono">served today {s.served_today}</span>
                <span className="text-slate-500 font-mono">
                  {s.now_serving ? 'at desk ' + s.now_serving : 'desk free'}
                </span>
              </div>
            </div>
          ))}
        </div>
      </div>

      {/* create queue */}
      <div className="col-span-12 lg:col-span-4">
        <form onSubmit={createQueue} className="rounded-3xl bg-dark-card border border-dark-border p-5 shadow-glow">
          <div className="text-[10px] font-mono uppercase tracking-wider text-brand-400 font-semibold">
            Service provisioning
          </div>
          <h2 className="text-sm font-bold text-white mt-0.5">Create a queue</h2>
          <p className="text-[11px] text-slate-500 mt-1 mb-4 leading-relaxed">
            The presence code is generated automatically — no configuration needed.
          </p>

          <div className="space-y-3">
            <div>
              <label className="block text-[10px] font-semibold text-slate-400 mb-1">Queue name</label>
              <input value={form.name} onChange={e => setForm({ ...form, name: e.target.value })} required
                     className="w-full bg-dark-cardSub border border-dark-border rounded-xl px-3 py-2 text-xs text-white outline-none focus:border-brand-500"
                     placeholder="Academic Registry" />
            </div>
            <div className="grid grid-cols-2 gap-2">
              <div>
                <label className="block text-[10px] font-semibold text-slate-400 mb-1">Prefix</label>
                <input value={form.code}
                       onChange={e => setForm({ ...form, code: e.target.value.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 8) })}
                       required
                       className="w-full bg-dark-cardSub border border-dark-border rounded-xl px-3 py-2 text-xs font-mono font-bold text-brand-400 uppercase tracking-widest outline-none focus:border-brand-500"
                       placeholder="AR" />
              </div>
              <div>
                <label className="block text-[10px] font-semibold text-slate-400 mb-1">Avg minutes</label>
                <input value={form.avg_minutes}
                       onChange={e => setForm({ ...form, avg_minutes: e.target.value.replace(/\D/g, '').slice(0, 3) })}
                       className="w-full bg-dark-cardSub border border-dark-border rounded-xl px-3 py-2 text-xs font-mono text-white outline-none focus:border-brand-500"
                       placeholder="10" />
              </div>
            </div>
            <div>
              <label className="block text-[10px] font-semibold text-slate-400 mb-1">Location</label>
              <input value={form.location} onChange={e => setForm({ ...form, location: e.target.value })}
                     className="w-full bg-dark-cardSub border border-dark-border rounded-xl px-3 py-2 text-xs text-white outline-none focus:border-brand-500"
                     placeholder="Senate Building, Counter 3" />
            </div>
            <div>
              <label className="block text-[10px] font-semibold text-slate-400 mb-1">Description</label>
              <input value={form.description} onChange={e => setForm({ ...form, description: e.target.value })}
                     className="w-full bg-dark-cardSub border border-dark-border rounded-xl px-3 py-2 text-xs text-white outline-none focus:border-brand-500"
                     placeholder="Transcripts, clearance" />
            </div>
          </div>

          <div className="mt-3 rounded-xl bg-dark-cardSub border border-brand-500/25 px-3 py-2.5">
            <div className="flex items-center gap-1.5">
              <Icon d="M13 10V3L4 14h7v7l9-11h-7z" className="w-3 h-3 text-brand-400" />
              <span className="text-[10px] font-bold text-brand-400">Automatic presence code</span>
            </div>
            <p className="text-[10px] text-slate-500 mt-1 leading-relaxed">
              A corridor code like <span className="font-mono text-slate-300">AR-72</span> is generated
              with this queue. Rotate it whenever you like.
            </p>
          </div>

          {error && <p className="text-[11px] text-red-400 mt-2">{error}</p>}

          <button type="submit" disabled={busy !== null}
                  className="mt-4 w-full py-2.5 rounded-xl bg-brand-500 hover:bg-brand-400 disabled:opacity-40 text-black font-bold text-xs transition active:scale-95">
            {busy === 'create' ? 'Creating…' : 'Create queue & generate code'}
          </button>
        </form>
      </div>
    </div>
  );
}

/* ================================================================== */
/* BANNED REGISTRY                                                    */
/* ================================================================== */
function BansPanel({ serviceCode, notify }) {
  const [data, setData] = useState(null);
  const [busy, setBusy] = useState(null);

  const load = useCallback(async () => {
    const { ok, body } = await api(`/admin/bans.php?service=${encodeURIComponent(serviceCode)}`);
    if (ok && body) setData(body);
  }, [serviceCode]);

  useEffect(() => { load(); }, [load]);

  async function unban(banId) {
    setBusy(banId);
    const { ok, body } = await api('/admin/unban.php', { method: 'POST', body: JSON.stringify({ ban_id: banId }) });
    setBusy(null);
    if (ok) { notify('Ban lifted'); load(); }
    else notify((body && body.message) || 'Could not lift that ban', 'error');
  }

  if (!data) return <div className="text-center py-20 text-sm text-slate-500">Loading bans…</div>;

  const active = data.active_bans || [];
  const lifted = data.lifted_bans || [];

  return (
    <div className="flex flex-col gap-5">
      <div className="rounded-3xl bg-dark-card border border-dark-border overflow-hidden shadow-glow">
        <div className="px-5 py-4 border-b border-dark-border flex items-center justify-between">
          <div>
            <h2 className="text-sm font-bold text-white">Active bans</h2>
            <p className="text-[11px] text-slate-500 mt-0.5">
              Matched on normalised email or phone. Lifting restores eligibility.
            </p>
          </div>
          <span className="text-[10px] font-mono px-2 py-1 rounded bg-red-950/40 text-red-400 border border-red-900/40">
            {active.length} active
          </span>
        </div>

        {active.length === 0 ? (
          <div className="py-14 text-center text-sm text-slate-500">No active bans.</div>
        ) : (
          <div className="overflow-x-auto no-scrollbar">
            <table className="w-full text-left">
              <thead>
                <tr className="text-[9px] uppercase tracking-wider text-slate-500 font-mono border-b border-dark-border">
                  <th className="px-5 py-2.5 font-semibold">Phone</th>
                  <th className="px-3 py-2.5 font-semibold">Email</th>
                  <th className="px-3 py-2.5 font-semibold">Reason</th>
                  <th className="px-3 py-2.5 font-semibold">By</th>
                  <th className="px-3 py-2.5 font-semibold">When</th>
                  <th className="px-5 py-2.5"></th>
                </tr>
              </thead>
              <tbody className="divide-y divide-dark-border/60">
                {active.map(b => (
                  <tr key={b.ban_id} className="hover:bg-dark-cardSub/40 transition">
                    <td className="px-5 py-3 font-mono text-[11px] text-white">{b.phone || '—'}</td>
                    <td className="px-3 py-3 text-[11px] text-slate-300 max-w-[180px] truncate">{b.email || '—'}</td>
                    <td className="px-3 py-3 text-[11px] text-slate-400 max-w-[160px] truncate">{b.reason}</td>
                    <td className="px-3 py-3 text-[11px] text-slate-500">{b.issued_by}</td>
                    <td className="px-3 py-3 text-[10px] font-mono text-slate-500 whitespace-nowrap">{b.created_at}</td>
                    <td className="px-5 py-3 text-right">
                      <button onClick={() => unban(b.ban_id)} disabled={busy !== null}
                              className="px-3 py-1.5 rounded-lg bg-brand-500 hover:bg-brand-400 disabled:opacity-40 text-black text-[10px] font-bold transition">
                        {busy === b.ban_id ? '…' : 'Lift ban'}
                      </button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>

      {lifted.length > 0 && (
        <div className="rounded-3xl bg-dark-card border border-dark-border overflow-hidden">
          <div className="px-5 py-3.5 border-b border-dark-border">
            <h2 className="text-xs font-bold text-slate-300">Lifted bans</h2>
          </div>
          <div className="divide-y divide-dark-border/60">
            {lifted.map(b => (
              <div key={b.ban_id} className="px-5 py-2.5 flex items-center gap-3 text-[11px]">
                <span className="font-mono text-slate-500 w-28 truncate">{b.phone || '—'}</span>
                <span className="text-slate-400 flex-1 truncate">{b.email || '—'}</span>
                <span className="text-slate-600 text-[10px] font-mono">{b.lifted_at}</span>
                <span className="text-brand-400 text-[10px] font-mono">by {b.lifted_by}</span>
              </div>
            ))}
          </div>
        </div>
      )}
    </div>
  );
}

/* ================================================================== */
/* ACCOUNT                                                            */
/* ================================================================== */
function AccountPanel({ notify }) {
  const [current, setCurrent] = useState('');
  const [next, setNext] = useState('');
  const [confirm, setConfirm] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);
  const [show, setShow] = useState(false);

  const rules = [
    { ok: next.length >= 8, label: 'At least 8 characters' },
    { ok: next !== '' && next !== current, label: 'Different from your current password' },
    { ok: confirm !== '' && next === confirm, label: 'Both entries match' },
  ];
  const ready = rules.every(r => r.ok) && current !== '';

  async function submit(e) {
    e.preventDefault();
    setError(null);
    setBusy(true);

    const { ok, body } = await api('/admin/password.php', {
      method: 'POST',
      body: JSON.stringify({
        current_password: current,
        new_password: next,
        confirm_password: confirm,
      }),
    });

    setBusy(false);

    if (ok) {
      // The server rotated the CSRF token; adopt it or the next write fails.
      if (body && body.csrf_token) BOOT.csrf = body.csrf_token;
      setCurrent(''); setNext(''); setConfirm('');
      notify('Password updated');
      return;
    }

    setError((body && body.message) || 'Could not change the password.');
  }

  return (
    <div className="grid grid-cols-12 gap-5">
      <div className="col-span-12 lg:col-span-6">
        <form onSubmit={submit} className="rounded-3xl bg-dark-card border border-dark-border p-6 shadow-glow">
          <div className="text-[10px] font-mono uppercase tracking-wider text-brand-400 font-semibold">
            Account security
          </div>
          <h2 className="text-sm font-bold text-white mt-0.5">Change your password</h2>
          <p className="text-[11px] text-slate-500 mt-1 mb-5 leading-relaxed">
            You are signed in as <span className="font-mono text-slate-300">{BOOT.admin.username}</span>.
            Changing the password signs out every other device.
          </p>

          <div className="space-y-3.5">
            <div>
              <label className="block text-[10px] font-semibold text-slate-400 mb-1">Current password</label>
              <input value={current} onChange={e => setCurrent(e.target.value)}
                     type={show ? 'text' : 'password'} autoComplete="current-password" required
                     className="w-full bg-dark-cardSub border border-dark-border rounded-xl px-3.5 py-2.5 text-sm text-white placeholder-slate-600 outline-none focus:border-brand-500 transition"
                     placeholder="Your password now" />
            </div>

            <div>
              <label className="block text-[10px] font-semibold text-slate-400 mb-1">New password</label>
              <input value={next} onChange={e => setNext(e.target.value)}
                     type={show ? 'text' : 'password'} autoComplete="new-password" required
                     className="w-full bg-dark-cardSub border border-dark-border rounded-xl px-3.5 py-2.5 text-sm text-white placeholder-slate-600 outline-none focus:border-brand-500 transition"
                     placeholder="Something you have not used here" />
            </div>

            <div>
              <label className="block text-[10px] font-semibold text-slate-400 mb-1">Repeat new password</label>
              <input value={confirm} onChange={e => setConfirm(e.target.value)}
                     type={show ? 'text' : 'password'} autoComplete="new-password" required
                     className="w-full bg-dark-cardSub border border-dark-border rounded-xl px-3.5 py-2.5 text-sm text-white placeholder-slate-600 outline-none focus:border-brand-500 transition"
                     placeholder="Once more" />
            </div>
          </div>

          <label className="flex items-center gap-2 mt-3.5 cursor-pointer select-none">
            <input type="checkbox" checked={show} onChange={e => setShow(e.target.checked)}
                   className="accent-brand-500" />
            <span className="text-[11px] text-slate-400">Show passwords</span>
          </label>

          <div className="mt-4 rounded-xl bg-dark-cardSub border border-dark-border px-4 py-3">
            <div className="text-[10px] font-mono uppercase tracking-wider text-slate-500 mb-2">Requirements</div>
            <ul className="space-y-1">
              {rules.map(r => (
                <li key={r.label} className="flex items-center gap-2 text-[11px]">
                  <span className={`h-1.5 w-1.5 rounded-full ${r.ok ? 'bg-brand-500' : 'bg-slate-600'}`}></span>
                  <span className={r.ok ? 'text-slate-300' : 'text-slate-500'}>{r.label}</span>
                </li>
              ))}
            </ul>
          </div>

          {error && (
            <div className="mt-3 rounded-xl border border-red-900/40 bg-red-950/30 px-4 py-3 text-xs text-red-300">
              {error}
            </div>
          )}

          <button type="submit" disabled={busy || !ready}
                  className="mt-4 w-full py-2.5 rounded-xl bg-brand-500 hover:bg-brand-400 disabled:opacity-40 disabled:cursor-not-allowed text-black font-bold text-xs transition active:scale-95">
            {busy ? 'Updating…' : 'Update password'}
          </button>
        </form>
      </div>

      <div className="col-span-12 lg:col-span-6 flex flex-col gap-5">
        <div className="rounded-3xl bg-dark-card border border-dark-border p-5">
          <div className="text-[10px] font-mono uppercase tracking-wider text-slate-400 font-semibold mb-3">
            This account
          </div>
          <dl className="space-y-2.5 text-xs">
            <div className="flex items-center justify-between">
              <dt className="text-slate-500">Username</dt>
              <dd className="font-mono text-white">{BOOT.admin.username}</dd>
            </div>
            <div className="flex items-center justify-between">
              <dt className="text-slate-500">Password storage</dt>
              <dd className="font-mono text-slate-300">bcrypt</dd>
            </div>
            <div className="flex items-center justify-between">
              <dt className="text-slate-500">Session</dt>
              <dd className="font-mono text-slate-300">HttpOnly cookie</dd>
            </div>
          </dl>
        </div>

        <div className="rounded-3xl bg-dark-card border border-warn-400/25 p-5">
          <div className="flex items-start gap-2.5">
            <Icon d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"
                  className="w-4 h-4 text-warn-400 shrink-0 mt-0.5" />
            <div>
              <div className="text-[11px] font-bold text-warn-300">Who can create queues</div>
              <p className="text-[11px] text-slate-400 mt-1 leading-relaxed">
                Every signed-in admin can create queues, rotate presence codes and
                lift bans. There are no roles in this build — that was a deliberate
                decision, not an oversight.
              </p>
            </div>
          </div>
        </div>

        <div className="rounded-3xl bg-dark-card border border-dark-border p-5">
          <div className="text-[10px] font-mono uppercase tracking-wider text-slate-400 font-semibold mb-2">
            Lost the password?
          </div>
          <p className="text-[11px] text-slate-400 leading-relaxed">
            There is no reset-by-email flow, because the system never sends email.
            If you are locked out, run this on the server:
          </p>
          <pre className="mt-2 rounded-lg bg-dark-bg border border-dark-border px-3 py-2 text-[10px] font-mono text-slate-300 overflow-x-auto">C:\xampp\php\php.exe scripts\reset-password.php</pre>
        </div>
      </div>
    </div>
  );
}

/* ================================================================== */
/* APP                                                                */
/* ================================================================== */
function App() {
  const services = BOOT.services || [];
  const [tab, setTab] = useState('desk');
  const [serviceCode, setServiceCode] = useState(BOOT.primary || '');
  const [toast, setToast] = useState(null);

  const notify = useCallback((message, kind = 'ok') => setToast({ message, kind }), []);

  const tabs = [
    { id: 'desk', label: 'Desk caller', icon: 'M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10' },
    { id: 'queues', label: 'Queues & codes', icon: 'M4 6h16M4 12h16m-7 6h7' },
    { id: 'bans', label: 'Banned registry', icon: 'M18.364 18.364A9 9 0 005.636 5.636m12.728 12.728A9 9 0 015.636 5.636m12.728 12.728L5.636 5.636' },
    { id: 'account', label: 'Account', icon: 'M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z' },
  ];

  return (
    <div className="min-h-screen flex flex-col">

      <header className="border-b border-dark-border/80 bg-dark-bg/85 backdrop-blur-md sticky top-0 z-40">
        <div className="max-w-7xl mx-auto px-4 sm:px-6 py-3 flex items-center justify-between gap-3">
          <div className="flex items-center gap-2.5">
            <div className="h-9 w-9 rounded-xl bg-gradient-to-br from-brand-400 to-brand-600 flex items-center justify-center shadow-lg shadow-brand-500/20 shrink-0">
              <Icon d="M13 10V3L4 14h7v7l9-11h-7z" className="w-5 h-5 text-black" stroke={2.5} />
            </div>
            <div>
              <div className="flex items-center gap-2">
                <span className="font-extrabold text-base tracking-tight text-white">Queue Buddy</span>
                <span className="text-[10px] font-mono px-2 py-0.5 rounded bg-dark-cardSub border border-dark-border text-slate-400">
                  Staff
                </span>
              </div>
              <span className="text-[11px] text-slate-400 block -mt-0.5">{BOOT.admin.username}</span>
            </div>
          </div>

          <div className="flex items-center gap-2">
            <ThemeToggle />
            {services.length > 1 && (
              <select value={serviceCode} onChange={e => setServiceCode(e.target.value)}
                      className="bg-dark-cardSub border border-dark-border rounded-xl px-3 py-1.5 text-xs text-slate-200 outline-none focus:border-brand-500">
                {services.map(s => <option key={s.code} value={s.code}>{s.name}</option>)}
              </select>
            )}
            <a href="../" className="text-xs text-slate-400 hover:text-slate-200 px-3 py-1.5 rounded-lg hover:bg-dark-card transition">
              Public view
            </a>
            <a href="logout.php" className="text-xs text-slate-400 hover:text-slate-200 px-3 py-1.5 rounded-lg hover:bg-dark-card transition">
              Sign out
            </a>
          </div>
        </div>

        <div className="max-w-7xl mx-auto px-4 sm:px-6">
          <nav className="flex gap-1 -mb-px overflow-x-auto no-scrollbar">
            {tabs.map(t => (
              <button key={t.id} onClick={() => setTab(t.id)}
                      className={`px-3 py-2.5 text-xs font-semibold border-b-2 transition flex items-center gap-1.5 whitespace-nowrap ${
                        tab === t.id
                          ? 'border-brand-500 text-white'
                          : 'border-transparent text-slate-500 hover:text-slate-300'
                      }`}>
                <Icon d={t.icon} className="w-3.5 h-3.5" />
                {t.label}
              </button>
            ))}
          </nav>
        </div>
      </header>

      <main className="max-w-7xl mx-auto px-4 sm:px-6 py-6 w-full flex-1">
        {tab === 'desk' && <DeskCaller serviceCode={serviceCode} notify={notify} />}
        {tab === 'queues' && <QueuesPanel notify={notify} onChanged={() => window.location.reload()} />}
        {tab === 'bans' && <BansPanel serviceCode={serviceCode} notify={notify} />}
        {tab === 'account' && <AccountPanel notify={notify} />}
      </main>

      {toast && <Toast message={toast.message} kind={toast.kind} onDone={() => setToast(null)} />}
    </div>
  );
}

ReactDOM.createRoot(document.getElementById('root')).render(<App />);
</script>
</body>
</html>
