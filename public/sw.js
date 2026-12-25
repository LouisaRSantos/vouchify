// Vouchify service worker (fix 8, docs/optimization.md, Installed app). It keeps only the built styles, scripts and fonts
// (public/build/assets, named by their content) and the icons, so the app opens without downloading them again, and it shows
// offline.html when a page load fails for want of a network. It never touches pages, API calls or anything else, so no voucher
// code, customer data or signed-in answer is ever stored here.
// The list comes from /build/sw-assets.js, written by `npm run build` (vite.config.js): a new build changes that file, the
// browser sees it and installs this worker again, and the page offers "Update available".
importScripts('/build/sw-assets.js'); // self.BUILD (the build's id) and self.SHELL (what to keep at once)

const CACHE = 'vouchify-' + self.BUILD;
const OFFLINE = '/offline.html';
const ICONS = ['/favicon.ico', '/apple-touch-icon.png', '/icon-192.png', '/icon-512.png', '/icon-maskable-512.png'];

addEventListener('install', (e) => {
    e.waitUntil(
        caches
            .open(CACHE)
            .then((c) => c.addAll([OFFLINE, ...ICONS, ...self.SHELL].map((u) => new Request(u, { cache: 'reload' }))))
            .then(() => skipWaiting()),
    );
});

// the last build's files stay one build longer, so a screen still open on it can load what it lazily needs
addEventListener('activate', (e) => {
    e.waitUntil(
        caches
            .keys()
            .then((keys) => keys.filter((k) => k !== CACHE))
            .then((old) => Promise.all(old.slice(0, -1).map((k) => caches.delete(k))))
            .then(() => clients.claim()),
    );
});

addEventListener('fetch', (e) => {
    const r = e.request;
    if (r.mode === 'navigate') return e.respondWith(fetch(r).catch(() => caches.match(OFFLINE)));
    if (r.method !== 'GET') return;
    const u = new URL(r.url);
    if (u.origin !== location.origin) return;
    if (u.pathname.startsWith('/build/assets/')) e.respondWith(caches.match(r).then((hit) => hit || keep(r)));
    else if (ICONS.includes(u.pathname)) e.respondWith(caches.match(r).then((hit) => hit || fetch(r)));
});

// a built file not kept yet (a screen's own script, the 3D egg): fetched once, kept for this build
async function keep(r) {
    const res = await fetch(r);
    if (res.status === 200 && res.type === 'basic') {
        const copy = res.clone();
        caches.open(CACHE).then((c) => c.put(r, copy));
    }
    return res;
}
