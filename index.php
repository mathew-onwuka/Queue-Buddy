<?php
/**
 * Queue Buddy - public queue page
 *
 * One page for the person waiting: join, watch your position, get the takeover
 * alert. React + Tailwind via CDN, no build step, no server state.
 *
 * The page never talks to MySQL. It only calls /api/ endpoints.
 */

declare(strict_types=1);

require __DIR__ . '/lib/bootstrap.php';

$pdo = qb_db();

// Every queue, for the picker. Public fields only.
$services = [];
foreach ($pdo->query('SELECT service_id, code, name, location, description, is_open, avg_service_minutes FROM services ORDER BY created_at ASC') as $s) {
    $sid = (int) $s['service_id'];
    $services[] = [
        'code'      => $s['code'],
        'name'      => $s['name'],
        'location'  => $s['location'],
        'desc'      => $s['description'],
        'is_open'   => (bool) $s['is_open'],
        'waiting'   => qb_waiting_count($sid),
        'serving'   => qb_now_serving($sid)['ticket_no'] ?? null,
        'avg'       => (int) $s['avg_service_minutes'],
    ];
}

$primary = $services[0] ?? null;

$policy = qb_policy_all();

$boot = [
    'services'   => $services,
    'primary'    => $primary['code'] ?? null,
    'pollMs'     => (int) ($policy['poll_interval_ms'] ?? 2000),
    'api'        => './api',
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= htmlspecialchars($primary['name'] ?? 'Queue Buddy') ?> &middot; Live Queue</title>
<meta name="theme-color" content="#090a0f">
<script src="./assets/js/theme.js"></script>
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
      warn:  { 400:'#fbbf24', 500:'#f59e0b' },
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
    -webkit-tap-highlight-color: transparent;
  }
  .grid-pattern {
    background-image: radial-gradient(rgba(255,255,255,.06) 1px, transparent 1px);
    background-size: 24px 24px;
  }
  input, select, textarea, button { font-family: inherit; }
  select option { background: #161922; color: #f1f5f9; }

  @keyframes qb-pulse {
    0%, 100% { transform: scale(1); opacity: 1; }
    50%      { transform: scale(1.06); opacity: .85; }
  }
  @keyframes qb-ring {
    0%   { transform: scale(.9); opacity: .8; }
    100% { transform: scale(1.9); opacity: 0; }
  }
  @keyframes qb-slide-up {
    from { transform: translateY(14px); opacity: 0; }
    to   { transform: translateY(0); opacity: 1; }
  }
  .qb-ring  { animation: qb-ring 2s ease-out infinite; }
  .qb-pulse { animation: qb-pulse 1.6s ease-in-out infinite; }
  .qb-slide { animation: qb-slide-up .28s cubic-bezier(.22,1,.36,1) both; }
  @media (prefers-reduced-motion: reduce) {
    .qb-ring, .qb-pulse, .qb-slide { animation: none !important; }
  }
  .no-scrollbar::-webkit-scrollbar { display: none; }
  .no-scrollbar { -ms-overflow-style: none; scrollbar-width: none; }
</style>
<link rel="stylesheet" href="./assets/css/theme.css">
</head>
<body class="min-h-screen grid-pattern">
<div id="root"></div>

<script>
window.QB_BOOT = <?= json_encode($boot, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>;
</script>

<script src="https://unpkg.com/react@18.3.1/umd/react.production.min.js" crossorigin></script>
<script src="https://unpkg.com/react-dom@18.3.1/umd/react-dom.production.min.js" crossorigin></script>
<script src="https://unpkg.com/@babel/standalone@7.26.4/babel.min.js"></script>

<script type="text/babel">
const { useState, useEffect, useCallback, useMemo } = React;

const BOOT = window.QB_BOOT;
const API = BOOT.api;
const POLL_MS = BOOT.pollMs || 2000;
const STORE_KEY = 'qb_ticket';

function ThemeToggle() {
  const [theme, setTheme] = useState(() => window.QBTheme.current());
  const nextTheme = theme === 'dark' ? 'light' : 'dark';

  return (
    <button
      type="button"
      onClick={() => setTheme(window.QBTheme.toggle())}
      aria-label={`Switch to ${nextTheme} mode`}
      className="inline-flex items-center gap-1.5 rounded-xl border border-dark-border bg-dark-cardSub px-2.5 py-2 text-xs font-semibold text-slate-300 transition hover:border-brand-500/50"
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
  const res = await fetch(API + path, {
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    ...options,
  });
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

/* ------------------------------------------------------------------ */
/* audio - armed by the join tap because autoplay is blocked until a    */
/* user gesture. Sound is best effort; vibration is the reliable one.   */
/* ------------------------------------------------------------------ */
function armAlertSound() {
  try {
    const Ctx = window.AudioContext || window.webkitAudioContext;
    if (!Ctx) return;
    if (!window.__qbAudioCtx) window.__qbAudioCtx = new Ctx();
    if (window.__qbAudioCtx.state === 'suspended') window.__qbAudioCtx.resume();
  } catch (e) { /* ignore */ }
}

function playAlertSound() {
  const ctx = window.__qbAudioCtx;
  if (!ctx) return;
  try {
    const now = ctx.currentTime;
    [0, 0.28, 0.56].forEach((offset) => {
      const osc = ctx.createOscillator();
      const gain = ctx.createGain();
      osc.type = 'sine';
      osc.frequency.value = 880;
      gain.gain.setValueAtTime(0.0001, now + offset);
      gain.gain.exponentialRampToValueAtTime(0.25, now + offset + 0.02);
      gain.gain.exponentialRampToValueAtTime(0.0001, now + offset + 0.22);
      osc.connect(gain).connect(ctx.destination);
      osc.start(now + offset);
      osc.stop(now + offset + 0.24);
    });
  } catch (e) { /* ignore */ }
}

/* ------------------------------------------------------------------ */
/* push subscription - best effort, never blocks the join (R10, R11)   */
/* ------------------------------------------------------------------ */
function urlBase64ToUint8Array(base64String) {
  const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
  const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
  const raw = atob(base64);
  const out = new Uint8Array(raw.length);
  for (let i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i);
  return out;
}

async function registerPush(ticketNo, serviceCode) {
  try {
    if (!('serviceWorker' in navigator) || !('PushManager' in window)) return;

    const registration = await navigator.serviceWorker.register('./sw.js', { scope: './' });
    await navigator.serviceWorker.ready;

    if (Notification.permission !== 'granted') return;

    const existing = await registration.pushManager.getSubscription();
    let sub = existing;

    if (!sub) {
      const keyRes = await fetch(API + '/push-key.php', { headers: { Accept: 'application/json' } });
      if (!keyRes.ok) return;
      const keyData = await keyRes.json().catch(() => null);
      if (!keyData || !keyData.publicKey) return;

      sub = await registration.pushManager.subscribe({
        userVisibleOnly: true,
        applicationServerKey: urlBase64ToUint8Array(keyData.publicKey),
      });
    }

    await api('/subscribe.php', {
      method: 'POST',
      body: JSON.stringify({
        service: serviceCode,
        ticket: ticketNo,
        subscription: sub.toJSON(),
      }),
    });
  } catch (e) {
    // Push is a bonus. The takeover alert is the guaranteed channel.
  }
}

/* ------------------------------------------------------------------ */
/* takeover alert - the guaranteed channel (R9)                        */
/* ------------------------------------------------------------------ */
function TakeoverAlert({ ticket, serviceName, onDismiss }) {
  useEffect(() => {
    if (navigator.vibrate) {
      navigator.vibrate([400, 200, 400, 200, 800]);
      const id = setInterval(() => navigator.vibrate([400, 200, 400]), 3000);
      return () => clearInterval(id);
    }
  }, []);

  return (
    <div className="fixed inset-0 z-[100] flex flex-col items-center justify-center px-6 text-center"
         style={{ background: 'radial-gradient(circle at 50% 30%, #064e3b 0%, #04150f 55%, #090a0f 100%)' }}
         role="alert" aria-live="assertive">

      <div className="relative flex items-center justify-center mb-8">
        <span className="absolute h-40 w-40 rounded-full border-2 border-brand-400/40 qb-ring"></span>
        <span className="absolute h-56 w-56 rounded-full border border-brand-500/20 qb-ring" style={{ animationDelay: '.6s' }}></span>
        <div className="h-24 w-24 rounded-3xl bg-brand-500 flex items-center justify-center text-black shadow-2xl shadow-brand-500/50 qb-pulse">
          <Icon d="M15 17h5l-1.4-1.4A2 2 0 0118 14.2V11a6 6 0 10-12 0v3.2c0 .5-.2 1-.6 1.4L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9" className="w-11 h-11" stroke={2.2} />
        </div>
      </div>

      <div className="text-xs font-mono font-bold tracking-[.2em] text-brand-400 uppercase mb-3">
        It's your turn
      </div>

      <div className="text-6xl sm:text-7xl font-extrabold font-mono tracking-tight text-white mb-4 select-all">
        {ticket}
      </div>

      <p className="text-lg sm:text-xl font-bold text-brand-300 mb-1">
        Go to the desk now
      </p>
      <p className="text-sm text-slate-400 max-w-xs mb-8">
        {serviceName} is ready for you. Show this ticket number to staff.
      </p>

      <button
        onClick={onDismiss}
        className="px-8 py-3.5 rounded-2xl bg-white text-black font-bold text-sm active:scale-95 transition-transform"
      >
        I'm on my way
      </button>

      <p className="text-[11px] text-slate-600 mt-6 font-mono">
        Keep this page open until you are checked in
      </p>
    </div>
  );
}

/* ------------------------------------------------------------------ */
/* join form                                                           */
/* ------------------------------------------------------------------ */
function JoinModal({ services, initialCode, onClose, onJoined }) {
  const [code, setCode] = useState(initialCode || (services[0] ? services[0].code : ''));
  const [name, setName] = useState('');
  const [phone, setPhone] = useState('');
  const [email, setEmail] = useState('');
  const [presence, setPresence] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);
  const [existing, setExisting] = useState(null);

  const service = services.find(s => s.code === code) || services[0];

  async function submit(e) {
    e.preventDefault();
    setError(null);
    setExisting(null);
    setBusy(true);

    // Ask for notification permission here, on a user gesture (R11).
    try {
      if ('Notification' in window && Notification.permission === 'default') {
        await Notification.requestPermission();
      }
    } catch (e) { /* ignore */ }

    const { ok, body } = await api('/join.php', {
      method: 'POST',
      body: JSON.stringify({
        service: code,
        name,
        phone,
        email,
        presence_code: presence,
      }),
    });

    setBusy(false);

    if (ok) {
      armAlertSound();
      registerPush(body.ticket_no, code);
      onJoined(body);
      return;
    }

    if (body && body.error === 'ALREADY_IN_QUEUE') {
      setExisting(body);
      return;
    }

    setError((body && body.message) || 'Something went wrong. Try again.');
  }

  return (
    <div className="fixed inset-0 z-50 flex items-end sm:items-center justify-center p-0 sm:p-6"
         style={{ background: 'rgba(4,6,10,.82)', backdropFilter: 'blur(6px)' }}>
      <div className="w-full sm:max-w-lg bg-dark-card border border-dark-border rounded-t-3xl sm:rounded-3xl shadow-glow max-h-[92vh] overflow-y-auto no-scrollbar qb-slide">

        <div className="px-6 py-5 border-b border-dark-border flex items-center justify-between sticky top-0 bg-dark-card z-10">
          <div>
            <div className="text-[10px] font-mono uppercase tracking-wider text-brand-400 font-semibold">Join the queue</div>
            <h2 className="text-base font-bold mt-0.5">{service ? service.name : 'Select a queue'}</h2>
          </div>
          <button onClick={onClose} className="h-9 w-9 rounded-xl bg-dark-cardSub border border-dark-border flex items-center justify-center text-slate-400 active:scale-95 transition" aria-label="Close">
            <Icon d="M6 18L18 6M6 6l12 12" />
          </button>
        </div>

        <form onSubmit={submit} className="p-6 space-y-4">

          {services.length > 1 && (
            <div>
              <label className="block text-[11px] font-semibold text-slate-400 mb-1.5">Queue</label>
              <select value={code} onChange={e => setCode(e.target.value)}
                      className="w-full bg-dark-cardSub border border-dark-border rounded-xl px-3.5 py-2.5 text-sm text-white outline-none focus:border-brand-500">
                {services.map(s => (
                  <option key={s.code} value={s.code} disabled={!s.is_open}>
                    {s.name}{!s.is_open ? ' (closed)' : ''}
                  </option>
                ))}
              </select>
            </div>
          )}

          <div>
            <label className="block text-[11px] font-semibold text-slate-400 mb-1.5">Full name</label>
            <input value={name} onChange={e => setName(e.target.value)} required autoComplete="name"
                   className="w-full bg-dark-cardSub border border-dark-border rounded-xl px-3.5 py-2.5 text-sm text-white placeholder-slate-600 outline-none focus:border-brand-500"
                   placeholder="Your full name" />
          </div>

          <div>
            <label className="block text-[11px] font-semibold text-slate-400 mb-1.5">Phone number</label>
            <input value={phone} onChange={e => setPhone(e.target.value)} required inputMode="tel" autoComplete="tel"
                   className="w-full bg-dark-cardSub border border-dark-border rounded-xl px-3.5 py-2.5 text-sm text-white placeholder-slate-600 outline-none focus:border-brand-500 font-mono"
                   placeholder="0803 123 4567" />
            <p className="text-[10px] text-slate-500 mt-1.5">You will need the last 4 digits to leave the queue.</p>
          </div>

          <div>
            <label className="block text-[11px] font-semibold text-slate-400 mb-1.5">Email address</label>
            <input value={email} onChange={e => setEmail(e.target.value)} required type="email" autoComplete="email"
                   className="w-full bg-dark-cardSub border border-dark-border rounded-xl px-3.5 py-2.5 text-sm text-white placeholder-slate-600 outline-none focus:border-brand-500"
                   placeholder="you@university.edu" />
          </div>

          <div>
            <label className="block text-[11px] font-semibold text-slate-400 mb-1.5">Presence code</label>
            <input value={presence} onChange={e => setPresence(e.target.value.toUpperCase())} required
                   className="w-full bg-dark-cardSub border border-brand-500/40 rounded-xl px-3.5 py-2.5 text-base text-white placeholder-slate-600 outline-none focus:border-brand-500 font-mono font-bold tracking-[.15em] uppercase text-center"
                   placeholder="CB-47" maxLength={16} />
            <p className="text-[10px] text-slate-500 mt-1.5 text-center">
              Posted in the corridor. It proves you are actually here.
            </p>
          </div>

          {error && (
            <div className="rounded-xl border border-red-900/40 bg-red-950/30 px-4 py-3 text-xs text-red-300">
              {error}
            </div>
          )}

          {existing && (
            <div className="rounded-xl border border-brand-500/30 bg-brand-500/10 px-4 py-3">
              <div className="text-xs text-brand-300 font-semibold">You already hold a place</div>
              <div className="text-lg font-mono font-bold text-white mt-1">{existing.ticket_no}</div>
              <button type="button"
                      onClick={() => onJoined({ ticket_no: existing.ticket_no, service: { code } })}
                      className="mt-2 text-[11px] font-semibold text-brand-400 underline">
                Show my position
              </button>
            </div>
          )}

          <div className="rounded-xl bg-dark-cardSub border border-dark-border px-4 py-3">
            <div className="flex items-start gap-2.5">
              <Icon d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" className="w-4 h-4 text-brand-400 shrink-0 mt-0.5" />
              <p className="text-[11px] text-slate-400 leading-relaxed">
                Your name, phone and email are deleted the moment staff check you in.
                Only your ticket number and times are kept.
              </p>
            </div>
          </div>

          <button type="submit" disabled={busy || !service || !service.is_open}
                  className="w-full py-3 rounded-xl bg-brand-500 hover:bg-brand-400 disabled:opacity-40 disabled:cursor-not-allowed text-black font-bold text-sm active:scale-[.99] transition">
            {busy ? 'Joining&hellip;' : (!service || !service.is_open ? 'Queue closed' : 'Join queue')}
          </button>
        </form>
      </div>
    </div>
  );
}

/* ------------------------------------------------------------------ */
/* ticket tracker                                                      */
/* ------------------------------------------------------------------ */
function TicketCard({ ticket, onLeave, onAlert }) {
  const [state, setState] = useState(null);
  const [leaving, setLeaving] = useState(false);
  const [leaveError, setLeaveError] = useState(null);
  const [last4, setLast4] = useState('');
  const [showLeave, setShowLeave] = useState(false);

  const poll = useCallback(async () => {
    const { ok, status, body } = await api(`/status.php?service=${encodeURIComponent(ticket.service)}&ticket=${encodeURIComponent(ticket.ticket_no)}`);
    if (ok && body) {
      if (['SERVED', 'LEFT', 'BANNED'].includes(body.status)) {
        onLeave();
        return;
      }
      setState(body);
    } else if (status === 404 && body && ['TICKET_NOT_FOUND', 'INVALID_SERVICE'].includes(body.error)) {
      onLeave();
    }
  }, [ticket.service, ticket.ticket_no, onLeave]);

  useEffect(() => {
    poll();
    const id = setInterval(poll, POLL_MS);
    return () => clearInterval(id);
  }, [poll]);

  // Fire the takeover the first time the server says CALLED.
  useEffect(() => {
    if (state && state.status === 'CALLED') onAlert();
  }, [state && state.status]);

  async function doLeave() {
    setLeaveError(null);
    setLeaving(true);
    const { ok, body } = await api('/leave.php', {
      method: 'POST',
      body: JSON.stringify({ service: ticket.service, ticket: ticket.ticket_no, phone_last4: last4 }),
    });
    setLeaving(false);
    if (ok) { onLeave(); return; }
    setLeaveError((body && body.message) || 'Could not leave.');
  }

  if (!state) {
    return (
      <div className="rounded-3xl bg-dark-card border border-dark-border p-6 text-center shadow-glow" role="status">
        <p className="text-sm text-slate-400">Checking your queue status&hellip;</p>
      </div>
    );
  }

  const status = state ? state.status : 'WAITING';
  const finished = status === 'SERVED' || status === 'LEFT' || status === 'BANNED';

  return (
    <div className="rounded-3xl bg-dark-card border border-dark-border overflow-hidden shadow-glow relative">
      <div className="absolute -right-16 -top-16 w-48 h-48 bg-brand-500/10 rounded-full blur-3xl pointer-events-none"></div>

      <div className="p-5 sm:p-6 border-b border-dark-border/60 flex items-center justify-between">
        <div className="flex items-center gap-2">
          <span className="h-2 w-2 rounded-full bg-brand-500 animate-pulse"></span>
          <span className="text-[11px] font-mono font-semibold uppercase tracking-wider text-slate-400">
            Your active ticket
          </span>
        </div>
        <span className={`text-[11px] font-mono px-2.5 py-1 rounded-full border flex items-center gap-1.5 ${
          status === 'CALLED'
            ? 'bg-warn-400/15 text-warn-400 border-warn-400/30'
            : finished
              ? 'bg-slate-800 text-slate-400 border-slate-700'
              : 'bg-brand-500/15 text-brand-400 border-brand-500/30'
        }`}>
          <span className={`h-1.5 w-1.5 rounded-full ${
            status === 'CALLED' ? 'bg-warn-400' : finished ? 'bg-slate-500' : 'bg-brand-500'
          }`}></span>
          {status === 'CALLED' ? 'Your turn' : finished ? status.charAt(0) + status.slice(1).toLowerCase() : 'In queue'}
        </span>
      </div>

      <div className="px-5 sm:px-6 py-6 flex flex-col items-center text-center">
        <span className="text-[11px] text-slate-400 font-medium uppercase tracking-widest mb-1">Ticket number</span>
        <div className="text-5xl sm:text-6xl font-extrabold tracking-tight font-mono text-white mb-2 select-all">
          {ticket.ticket_no}
        </div>

        {finished ? (
          <p className="text-sm text-slate-400 mt-3">
            {status === 'SERVED' ? 'All done &mdash; thanks for using Queue Buddy.' : 'You are no longer in this queue.'}
          </p>
        ) : (
          <div className="grid grid-cols-3 gap-2.5 w-full mt-5">
            <div className="p-3 rounded-2xl bg-dark-cardSub border border-dark-border/80 flex flex-col items-center">
              <span className="text-[9px] uppercase font-semibold text-slate-400 tracking-wider">Position</span>
              <span className="text-2xl font-black font-mono text-brand-400 mt-0.5">
                {status === 'CALLED' ? '&mdash;' : (state && state.position ? '#' + state.position : '&hellip;')}
              </span>
              <span className="text-[9px] text-slate-500 mt-0.5">in line</span>
            </div>
            <div className="p-3 rounded-2xl bg-dark-cardSub border border-dark-border/80 flex flex-col items-center">
              <span className="text-[9px] uppercase font-semibold text-slate-400 tracking-wider">Ahead</span>
              <span className="text-2xl font-black font-mono text-white mt-0.5">
                {status === 'CALLED' ? '0' : (state && state.ahead !== null ? state.ahead : '&hellip;')}
              </span>
              <span className="text-[9px] text-slate-500 mt-0.5">waiting</span>
            </div>
            <div className="p-3 rounded-2xl bg-dark-cardSub border border-dark-border/80 flex flex-col items-center">
              <span className="text-[9px] uppercase font-semibold text-slate-400 tracking-wider">Est. wait</span>
              <span className="text-2xl font-black font-mono text-warn-400 mt-0.5">
                {status === 'CALLED' ? 'now' : (state && state.est_wait_min !== null ? '~' + state.est_wait_min + 'm' : '&hellip;')}
              </span>
              <span className="text-[9px] text-slate-500 mt-0.5">estimate</span>
            </div>
          </div>
        )}
      </div>

      <div className="px-5 sm:px-6 py-3.5 bg-dark-bg/60 border-t border-dark-border flex items-center justify-between text-[11px]">
        <div className="flex items-center gap-2 text-slate-400">
          <Icon d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"
                className="w-3.5 h-3.5 text-brand-400 animate-spin" />
          <span>Live, every {Math.round(POLL_MS / 1000)}s</span>
        </div>
        {!finished && (
          <button onClick={() => setShowLeave(v => !v)} className="text-slate-400 hover:text-white font-medium">
            Leave queue
          </button>
        )}
      </div>

      {showLeave && !finished && (
        <div className="px-5 sm:px-6 py-4 border-t border-dark-border bg-dark-cardSub/60 qb-slide">
          <label className="block text-[11px] font-semibold text-slate-400 mb-1.5">
            Confirm with the last 4 digits of your phone
          </label>
          <div className="flex gap-2">
            <input value={last4} onChange={e => setLast4(e.target.value.replace(/\D/g, '').slice(0, 4))}
                   inputMode="numeric" placeholder="4471"
                   className="flex-1 bg-dark-card border border-dark-border rounded-xl px-3.5 py-2 text-sm text-white placeholder-slate-600 outline-none focus:border-brand-500 font-mono tracking-[.3em] text-center" />
            <button onClick={doLeave} disabled={leaving || last4.length !== 4}
                    className="px-4 py-2 rounded-xl bg-red-600/90 hover:bg-red-600 disabled:opacity-40 text-white text-xs font-bold transition">
              {leaving ? 'Leaving&hellip;' : 'Leave'}
            </button>
          </div>
          {leaveError && <p className="text-[11px] text-red-400 mt-2">{leaveError}</p>}
        </div>
      )}
    </div>
  );
}

/* ------------------------------------------------------------------ */
/* live board - now serving + ticket lookup                            */
/* ------------------------------------------------------------------ */
function LiveBoard({ serviceCode, onTrack }) {
  const [data, setData] = useState(null);
  const [query, setQuery] = useState('');
  const [lookup, setLookup] = useState(null);
  const [lookupError, setLookupError] = useState(null);

  useEffect(() => {
    let alive = true;
    async function poll() {
      const { ok, body } = await api(`/queue.php?service=${encodeURIComponent(serviceCode)}`);
      if (alive && ok && body) setData(body);
    }
    poll();
    const id = setInterval(poll, POLL_MS);
    return () => { alive = false; clearInterval(id); };
  }, [serviceCode]);

  async function track(e) {
    e.preventDefault();
    setLookupError(null);
    setLookup(null);
    const t = query.trim().toUpperCase();
    if (!t) return;
    const { ok, body } = await api(`/status.php?service=${encodeURIComponent(serviceCode)}&ticket=${encodeURIComponent(t)}`);
    if (ok && body) { setLookup(body); onTrack(t); }
    else setLookupError((body && body.message) || 'Ticket not found.');
  }

  return (
    <div className="flex flex-col gap-5">
      <div className="rounded-3xl bg-dark-card border border-dark-border overflow-hidden shadow-glow">
        <div className="p-5 sm:p-6">
          <div className="flex items-start justify-between gap-4">
            <div>
              <div className="text-[10px] font-mono uppercase tracking-wider text-slate-400 font-semibold mb-1">
                Currently at desk
              </div>
              <div className="text-4xl sm:text-5xl font-extrabold font-mono text-white tracking-tight">
                {data && data.now_serving ? data.now_serving : '\u2014'}
              </div>
              <div className="text-[11px] text-slate-500 mt-1">
                {data && data.now_serving ? 'Being served now' : 'Nobody at the desk yet'}
              </div>
            </div>
            <div className="text-right shrink-0">
              <div className="text-[10px] font-mono uppercase tracking-wider text-slate-500">Waiting</div>
              <div className="text-2xl font-extrabold font-mono text-brand-400">
                {data ? data.waiting_count : '\u2014'}
              </div>
            </div>
          </div>
        </div>
        <div className="px-5 sm:px-6 py-3 bg-dark-bg/60 border-t border-dark-border flex items-center justify-between text-[11px]">
          <span className="text-slate-400 font-mono">
            {data && data.service ? data.service.name : ''}
          </span>
          <span className={`font-mono ${data && data.service && data.service.is_open ? 'text-brand-400' : 'text-slate-500'}`}>
            {data && data.service ? (data.service.is_open ? 'Open' : 'Closed') : '\u2026'}
          </span>
        </div>
      </div>

      <div className="rounded-3xl bg-dark-card border border-dark-border p-5 sm:p-6">
        <div className="text-[10px] font-mono uppercase tracking-wider text-slate-400 font-semibold mb-2">
          Check a ticket
        </div>
        <form onSubmit={track} className="flex gap-2">
          <input value={query} onChange={e => setQuery(e.target.value.toUpperCase())}
                 placeholder="CB-014"
                 className="flex-1 bg-dark-cardSub border border-dark-border rounded-xl px-3.5 py-2.5 text-sm text-white placeholder-slate-600 outline-none focus:border-brand-500 font-mono uppercase tracking-wider" />
          <button type="submit" className="px-4 py-2.5 rounded-xl bg-dark-cardSub border border-dark-border hover:border-brand-500/50 text-xs font-semibold text-slate-200 transition">
            Check
          </button>
        </form>

        {lookupError && <p className="text-[11px] text-red-400 mt-2">{lookupError}</p>}

        {lookup && (
          <div className="mt-3 rounded-xl bg-dark-cardSub border border-brand-500/25 px-4 py-3 qb-slide">
            <div className="flex items-center justify-between">
              <span className="font-mono font-bold text-white">{lookup.ticket_no}</span>
              <span className="text-[10px] font-mono px-2 py-0.5 rounded bg-brand-500/15 text-brand-400 border border-brand-500/25">
                {lookup.status}
              </span>
            </div>
            <div className="text-[11px] text-slate-400 mt-1">
              {lookup.status === 'WAITING'
                ? `Position ${lookup.position} \u00b7 ${lookup.ahead} ahead \u00b7 ~${lookup.est_wait_min} min`
                : lookup.status === 'CALLED'
                  ? 'Being served now \u2014 go to the desk'
                  : 'This ticket is finished'}
            </div>
          </div>
        )}
      </div>
    </div>
  );
}

/* ------------------------------------------------------------------ */
/* app                                                                 */
/* ------------------------------------------------------------------ */
function App() {
  const services = BOOT.services || [];
  const [ticket, setTicket] = useState(null);
  const [showJoin, setShowJoin] = useState(false);
  const [alerting, setAlerting] = useState(false);
  const alertedRef = React.useRef(null);

  useEffect(() => {
    try {
      const raw = localStorage.getItem(STORE_KEY);
      if (raw) {
        const saved = JSON.parse(raw);
        if (saved && saved.ticket_no && saved.service) setTicket(saved);
      }
    } catch (e) { /* ignore */ }
  }, []);

  useEffect(() => {
    const params = new URLSearchParams(window.location.search);
    const t = params.get('ticket');
    if (t && services.length) {
      setTicket({ ticket_no: t.toUpperCase(), service: services[0].code });
    }
  }, []);

  const saveTicket = useCallback((t) => {
    setTicket(t);
    try { localStorage.setItem(STORE_KEY, JSON.stringify(t)); } catch (e) {}
  }, []);

  const clearTicket = useCallback(() => {
    setTicket(null);
    setAlerting(false);
    alertedRef.current = null;
    try { localStorage.removeItem(STORE_KEY); } catch (e) {}
  }, []);

  // Only alert once per ticket, no matter how many polls return CALLED.
  const triggerAlert = useCallback(() => {
    if (alertedRef.current === (ticket && ticket.ticket_no)) return;
    alertedRef.current = ticket && ticket.ticket_no;
    setAlerting(true);
    playAlertSound();
    if (document.title.indexOf('\u2605') === -1) document.title = '\u2605 ' + document.title;
  }, [ticket]);

  const activeService = useMemo(() => {
    if (!ticket) return services[0] || null;
    return services.find(s => s.code === ticket.service) || services[0] || null;
  }, [ticket, services]);

  return (
    <div className="min-h-screen flex flex-col">

      <header className="border-b border-dark-border/80 bg-dark-bg/85 backdrop-blur-md sticky top-0 z-40">
        <div className="max-w-7xl mx-auto px-4 sm:px-8 py-3 flex items-center justify-between gap-3">
          <div className="flex items-center gap-2.5 min-w-0">
            <div className="h-9 w-9 rounded-xl bg-gradient-to-br from-brand-400 to-brand-600 flex items-center justify-center shadow-lg shadow-brand-500/20 shrink-0">
              <Icon d="M13 10V3L4 14h7v7l9-11h-7z" className="w-5 h-5 text-black" stroke={2.5} />
            </div>
            <div className="min-w-0">
              <div className="flex items-center gap-2">
                <span className="font-extrabold text-base tracking-tight text-white">Queue Buddy</span>
                <span className="hidden sm:inline text-[10px] font-mono px-2 py-0.5 rounded-full bg-brand-500/10 text-brand-400 border border-brand-500/20">
                  Live
                </span>
              </div>
              <span className="text-[11px] text-slate-400 block -mt-0.5 truncate">
                {activeService ? activeService.name : 'Campus queues'}
              </span>
            </div>
          </div>

          <div className="flex items-center gap-2">
            <ThemeToggle />
            <a href="./admin/" className="hidden sm:block text-xs text-slate-400 hover:text-slate-200 px-3 py-1.5 rounded-lg hover:bg-dark-card transition">
              Staff
            </a>
            <button
              onClick={() => { armAlertSound(); setShowJoin(true); }}
              className="bg-white hover:bg-slate-100 text-black font-semibold text-xs px-4 py-2 rounded-xl transition active:scale-95 flex items-center gap-1.5"
            >
              <Icon d="M12 4v16m8-8H4" className="w-3.5 h-3.5" stroke={2.5} />
              Join queue
            </button>
          </div>
        </div>
      </header>

      <main className="max-w-7xl mx-auto px-4 sm:px-8 py-6 sm:py-8 w-full flex-1 grid grid-cols-12 gap-5 sm:gap-8 items-start">
        <div className="col-span-12 lg:col-span-5 flex flex-col gap-5">
          {ticket ? (
            <TicketCard ticket={ticket} onLeave={clearTicket} onAlert={triggerAlert} />
          ) : (
            <div className="rounded-3xl bg-dark-card border border-dark-border p-6 sm:p-8 text-center shadow-glow">
              <div className="h-14 w-14 mx-auto rounded-2xl bg-brand-500/10 border border-brand-500/25 flex items-center justify-center text-brand-400 mb-4">
                <Icon d="M15 5v2m0 4v2m0 4v2M5 5h14a2 2 0 012 2v3a2 2 0 000 4v3a2 2 0 01-2 2H5a2 2 0 01-2-2v-3a2 2 0 000-4V7a2 2 0 012-2z" className="w-7 h-7" />
              </div>
              <h2 className="text-lg font-extrabold text-white">No active queue</h2>
              <p className="text-xs text-slate-400 mt-1.5 max-w-xs mx-auto leading-relaxed">
                Join the queue from the corridor and your live position will appear here.
              </p>
              <button
                onClick={() => { armAlertSound(); setShowJoin(true); }}
                className="mt-5 px-6 py-2.5 rounded-xl bg-brand-500 hover:bg-brand-400 text-black font-bold text-xs transition active:scale-95"
              >
                Join queue
              </button>
            </div>
          )}

          <div className="flex items-start gap-2.5 px-4 py-3 rounded-2xl bg-dark-card/50 border border-dark-border/60 text-[11px] text-slate-400">
            <Icon d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"
                  className="w-4 h-4 text-brand-400 shrink-0 mt-0.5" />
            <span>
              When you are checked in, your name, email and phone are permanently
              cleared from the system.
            </span>
          </div>
        </div>

        <div className="col-span-12 lg:col-span-7">
          <LiveBoard
            serviceCode={activeService ? activeService.code : ''}
            onTrack={(t) => saveTicket({ ticket_no: t, service: activeService.code })}
          />
        </div>
      </main>

      <footer className="border-t border-dark-border/80 px-4 sm:px-8 py-3 text-[11px] text-slate-600 font-mono">
        <div className="max-w-7xl mx-auto flex items-center justify-between">
          <span>Queue Buddy</span>
          <span className="flex items-center gap-1.5">
            <span className="h-1.5 w-1.5 rounded-full bg-brand-500"></span>
            polling {Math.round(POLL_MS / 1000)}s
          </span>
        </div>
      </footer>

      {showJoin && (
        <JoinModal
          services={services}
          initialCode={activeService ? activeService.code : ''}
          onClose={() => setShowJoin(false)}
          onJoined={(body) => {
            const svc = (body.service && body.service.code) || activeService.code;
            saveTicket({ ticket_no: body.ticket_no, service: svc });
            setShowJoin(false);
          }}
        />
      )}

      {alerting && ticket && (
        <TakeoverAlert
          ticket={ticket.ticket_no}
          serviceName={activeService ? activeService.name : 'Your queue'}
          onDismiss={() => {
            setAlerting(false);
            document.title = document.title.replace('\u2605 ', '');
          }}
        />
      )}
    </div>
  );
}

ReactDOM.createRoot(document.getElementById('root')).render(<App />);
</script>
</body>
</html>
