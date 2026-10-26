// Keeps the Library Attendance Kiosk loadable while the internet is down.
// Scans themselves are queued by the page (see resources/views/library/kiosk.blade.php).
const CACHE = 'library-kiosk-v1';
const SHELL = ['/library/kiosk', '/images/pshs.png'];

self.addEventListener('install', (event) => {
  event.waitUntil(caches.open(CACHE).then((c) => c.addAll(SHELL)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (event) => {
  const req = event.request;
  if (req.method !== 'GET') return;
  const url = new URL(req.url);
  if (url.pathname !== '/library/kiosk' && url.pathname !== '/images/pshs.png') return;

  // Network first so a fresh CSRF token / deploy is picked up; cache is the offline fallback.
  event.respondWith(
    fetch(req)
      .then((res) => {
        if (res && res.ok) {
          const copy = res.clone();
          caches.open(CACHE).then((c) => c.put(url.pathname, copy));
        }
        return res;
      })
      .catch(() => caches.match(url.pathname, { ignoreSearch: true }))
  );
});
