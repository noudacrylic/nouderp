/* Service worker PWA "Kamera Packing" (HP perekam video packing).
 * Dilayani via route /packing-sw.js (header Service-Worker-Allowed) dengan scope
 * /erp/pos/fulfillment/meja-packing/ — terpisah dari SW notifikasi ERP (/erp/sw.js) yang
 * SENGAJA tanpa handler fetch. Chrome Android baru menawarkan "Instal aplikasi" (WebAPK
 * layar penuh, ikon sendiri) bila halaman dikendalikan SW yang punya handler fetch.
 *
 * Tidak ada cache: halaman & unggahan video selalu dari jaringan. Unggahan (POST) tidak
 * disentuh sama sekali. Navigasi gagal (WiFi putus) → layar pesan sederhana.
 */
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));

self.addEventListener('fetch', (event) => {
    const req = event.request;
    if (req.method !== 'GET' || req.mode !== 'navigate') return;

    event.respondWith(fetch(req).catch(() => new Response(
        '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        + '<title>Kamera Packing</title><body style="margin:0;height:100vh;display:flex;align-items:center;'
        + 'justify-content:center;background:#111827;color:#f9fafb;font-family:system-ui,sans-serif;text-align:center">'
        + '<div><h2>Tidak tersambung ke server</h2><p>Periksa WiFi HP, lalu</p>'
        + '<button onclick="location.reload()" style="font-size:18px;padding:10px 20px;border-radius:8px">Coba lagi</button></div>',
        { headers: { 'Content-Type': 'text/html; charset=utf-8' } }
    )));
});
