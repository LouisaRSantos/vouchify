// Vouchify service worker. It does one thing: when a page load fails because there is no network, show offline.html.
// It never touches the API calls, scripts, styles or any page that loads, so nothing with a customer's data is ever stored.
// Change CACHE's number when offline.html changes (a new sw.js is picked up by the browser on its own).
const CACHE = 'vouchify-offline-1';
const OFFLINE = '/offline.html';

addEventListener('install', (e) => {
    e.waitUntil(
        caches
            .open(CACHE)
            .then((c) => c.add(new Request(OFFLINE, { cache: 'reload' })))
            .then(() => skipWaiting()),
    );
});

addEventListener('activate', (e) => {
    e.waitUntil(
        caches
            .keys()
            .then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k))))
            .then(() => clients.claim()),
    );
});

addEventListener('fetch', (e) => {
    if (e.request.mode !== 'navigate') return;
    e.respondWith(fetch(e.request).catch(() => caches.match(OFFLINE)));
});
