// RookeryList service worker: lets the app itself open with no connection.
// Network first (so you always get the newest version when online), falling back to the
// copy saved on this device. List data is NOT handled here: /api/ requests always go to the
// network, and the app keeps its own offline copy of your lists (assets/js/offline.js).
// Keep SHELL in sync with the files in public/assets (a test checks it).
const CACHE = 'rookery-shell-v19';
const SHELL = [
  '/',
  '/manifest.webmanifest',
  '/assets/css/app.css',
  '/assets/img/apple-touch-icon.png',
  '/assets/img/art-rising.svg',
  '/assets/img/icon-192.png',
  '/assets/img/icon-512.png',
  '/assets/img/icon-maskable-192.png',
  '/assets/img/icon-maskable-512.png',
  '/assets/img/icon.svg',
  '/assets/js/api.js',
  '/assets/js/app.js',
  '/assets/js/dom.js',
  '/assets/js/export.js',
  '/assets/js/guide.js',
  '/assets/js/import.js',
  '/assets/js/lists.js',
  '/assets/js/offline.js',
  '/assets/js/outbox.js',
  '/assets/js/store.js',
  '/assets/js/theme.js',
  '/assets/js/webauthn.js',
];

self.addEventListener('install', (event) => {
  event.waitUntil(caches.open(CACHE).then((c) => c.addAll(SHELL)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
  event.waitUntil(caches.keys()
    .then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k))))
    .then(() => self.clients.claim()));
});

self.addEventListener('fetch', (event) => {
  const req = event.request;
  const url = new URL(req.url);
  if (req.method !== 'GET' || url.origin !== self.location.origin || url.pathname.startsWith('/api/')) return;
  // Pages are all the same app shell; assets are cached by path.
  const key = req.mode === 'navigate' ? '/' : url.pathname;
  if (req.mode !== 'navigate' && !SHELL.includes(key)) return;
  event.respondWith(
    fetch(req).then((res) => {
      // Host down or restarting: use the saved copy if there is one.
      if (res.status >= 502 && res.status <= 504) return caches.match(key).then((hit) => hit || res);
      if (res.ok) {
        const copy = res.clone();
        caches.open(CACHE).then((c) => c.put(key, copy));
      }
      return res;
    }).catch(() => caches.match(key).then((hit) => hit || Response.error())),
  );
});
