/**
 * Queue Buddy - service worker
 *
 * Does one thing: show a notification when a push arrives, and focus the queue
 * page when it is tapped. No business logic, no caching of the API (a stale
 * queue is worse than a slow one).
 */

const CACHE = 'queue-buddy-v1';
const OFFLINE_URLS = ['/', '/index.php'];

self.addEventListener('install', (event) => {
  self.skipWaiting();
  event.waitUntil(
    caches.open(CACHE).then((cache) => cache.addAll(OFFLINE_URLS).catch(() => {}))
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((keys) =>
      Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k)))
    ).then(() => self.clients.claim())
  );
});

/**
 * Push received. The payload shape comes from lib/push.php.
 */
self.addEventListener('push', (event) => {
  let data = {};
  try {
    data = event.data ? event.data.json() : {};
  } catch (e) {
    data = { title: "It's your turn", body: 'Go to the desk.' };
  }

  const title = data.title || "It's your turn";
  const options = {
    body: data.body || (data.ticket_no ? `Ticket ${data.ticket_no} — go to the desk.` : 'Go to the desk.'),
    tag: 'qb-call',
    renotify: true,
    requireInteraction: true,
    vibrate: [400, 200, 400, 200, 800],
    data: { url: data.url || '/' },
    icon: '/assets/icon-192.png',
    badge: '/assets/badge-72.png',
  };

  event.waitUntil(self.registration.showNotification(title, options));
});

/**
 * Tapping the notification focuses an open queue tab, or opens one.
 */
self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  const target = (event.notification.data && event.notification.data.url) || '/';

  event.waitUntil(
    self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((clientList) => {
      for (const client of clientList) {
        if (client.url.includes('/queue-buddy') && 'focus' in client) {
          client.navigate(target);
          return client.focus();
        }
      }
      if (self.clients.openWindow) {
        return self.clients.openWindow(target);
      }
    })
  );
});
