/* Service worker minimal Aplikasi Mitra NOUD (scope /mitra/).
 * Network-first untuk navigasi; cache hanya halaman offline — data pesanan & tagihan
 * tidak pernah di-cache supaya partner tak melihat angka basi.
 */
const CACHE = 'noud-mitra-v1';
const OFFLINE_URL = '/mitra/offline';

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(CACHE).then((c) => c.add(OFFLINE_URL)).catch(() => {}));
    self.skipWaiting();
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
    if (req.method !== 'GET' || req.mode !== 'navigate') return;

    event.respondWith(fetch(req).catch(() => caches.match(OFFLINE_URL)));
});
