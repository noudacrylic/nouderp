<?php

use Illuminate\Support\Facades\Route;
use App\Core\Period\PeriodService;
use App\DTO\JournalEntryDTO;
use App\DTO\JournalLineDTO;
use App\Core\Journal\JournalPostingService;
use App\Http\Controllers\Inventory\WarehouseController;
use App\Http\Controllers\Inventory\ProductController;
use App\Http\Controllers\Inventory\ProductBundleController;
use App\Http\Controllers\Sales\QuotationController;

use App\Http\Controllers\Inventory\StockController;
use App\Http\Controllers\Inventory\StockLedgerController;
use App\Http\Controllers\Inventory\PreorderController;
use App\Http\Controllers\Inventory\InventoryTransferController;
use App\Http\Controllers\Inventory\InventoryAdjustmentController;
use App\Http\Controllers\Sales\SalesOrderController;
use App\Http\Controllers\Sales\SalesDeliveryController;
use App\Http\Controllers\CustomerBranchController;
use App\Http\Controllers\CustomerController;
use App\Core\Inventory\StockLayer;
use App\Core\Inventory\ProductStock;
use App\Core\Journal\Journal;

// Auth routes (di luar middleware group)
Route::get ('/login',  [\App\Http\Controllers\Auth\AuthController::class, 'showLogin'])->name('login');
Route::post('/login',  [\App\Http\Controllers\Auth\AuthController::class, 'login'])->name('login.attempt');
Route::post('/logout', [\App\Http\Controllers\Auth\AuthController::class, 'logout'])->middleware('auth')->name('logout');

Route::get('/', function () {
    return redirect(auth()->check() ? user_landing_url() : '/login');
});

// ── Midtrans public pay & webhook (NO auth) ──────────────────────────
Route::get ('/pay/{token}',          [\App\Modules\Payment\Controllers\MidtransPublicController::class, 'show'])->name('pay.show');
Route::post('/pay/{token}/charge',   [\App\Modules\Payment\Controllers\MidtransPublicController::class, 'charge'])->name('pay.charge');
Route::post('/pay/{token}/snap',     [\App\Modules\Payment\Controllers\MidtransPublicController::class, 'snap'])->name('pay.snap');
Route::get ('/pay/{token}/status',   [\App\Modules\Payment\Controllers\MidtransPublicController::class, 'status'])->name('pay.status');
Route::get ('/pay/{token}/done',     [\App\Modules\Payment\Controllers\MidtransPublicController::class, 'done'])->name('pay.done');
Route::get ('/pay/{token}/invoice.pdf', [\App\Modules\Payment\Controllers\MidtransPublicController::class, 'invoicePdf'])->name('pay.invoice.pdf');
Route::get ('/pay/{token}/so.pdf',      [\App\Modules\Payment\Controllers\MidtransPublicController::class, 'soPdf'])->name('pay.so.pdf');

// Unduhan di halaman status pesanan — memakai token PESANAN, yang tetap hidup setelah tautan bayar selesai.
Route::middleware('throttle:10,1')->group(function () {
    Route::get('/pesanan-dokumen/{token}/so.pdf', [\App\Modules\Payment\Controllers\MidtransPublicController::class, 'pesananSoPdf'])->name('pesanan.dokumen.so');
    Route::get('/pesanan-dokumen/{token}/invoice/{invoice}.pdf', [\App\Modules\Payment\Controllers\MidtransPublicController::class, 'pesananInvoicePdf'])->whereNumber('invoice')->name('pesanan.dokumen.invoice');
});

// Faktur versi web (struk gaya marketplace) untuk pesanan etalase — publik via public_token.
Route::get ('/faktur/{token}',          [\App\Http\Controllers\WebFakturController::class, 'show'])->name('faktur.web');
Route::post('/midtrans/notify',   [\App\Modules\Payment\Controllers\MidtransWebhookController::class, 'handle'])
    ->middleware('midtrans.signature')->name('midtrans.notify');

// ── Jubelio webhook (server-to-server) — auth via TOKEN DI PATH ──
// Jubelio MEMBUANG query string & signature-nya tak bisa diverifikasi, jadi token ditaruh di
// path (mirip webhook Telegram). Set URL webhook Jubelio: .../jubelio/webhook/<event>/<webhook_secret>
Route::prefix('jubelio/webhook')->middleware('jubelio.signature')->group(function () {
    Route::post('/salesorder/{token?}',  [\App\Modules\Marketplace\Jubelio\Controllers\JubelioWebhookController::class, 'salesOrder'])->name('jubelio.webhook.salesorder');
    Route::post('/salesreturn/{token?}', [\App\Modules\Marketplace\Jubelio\Controllers\JubelioWebhookController::class, 'salesReturn'])->name('jubelio.webhook.salesreturn');
    Route::post('/stock/{token?}',       [\App\Modules\Marketplace\Jubelio\Controllers\JubelioWebhookController::class, 'stock'])->name('jubelio.webhook.stock');
});

// ── Jubelio SHIPMENT webhook (status pengiriman) — beda produk dari webhook di atas ──
// Dijaga tanda tangan `x-jubelio-signature`, jadi tidak perlu token di path.
Route::post('/jubelio-shipment/webhook', [\App\Modules\Shipping\Controllers\JubelioShipmentWebhookController::class, 'handle'])
    ->name('shipping.jubelio.webhook');

// ── Telegram "Noud Bot" webhook (NO auth/CSRF, server-to-server) ──
// {secret} = telegram_settings.webhook_secret. Menangkap chat_id saat /start.
Route::post('/telegram/webhook/{secret}', [\App\Http\Controllers\TelegramWebhookController::class, 'handle'])
    ->name('telegram.webhook');

// ── QRISLY (Komerce) webhook pembayaran QRIS (NO auth/CSRF, server-to-server) ──
// {secret} = payment_settings.config.qris_webhook_secret. Status selalu diverifikasi
// ulang ke API sebelum uang diakui.
Route::post('/qrisly/webhook/{secret}', \App\Http\Controllers\Api\QrislyWebhookController::class)
    ->name('qrisly.webhook');

// -- CRM chat webhook (NO auth/CSRF, server-to-server) --
// URL-nya disetel di dasbor vendor (endpoint webhook mereka read-only lewat API).
// Keamanannya BUKAN dari rahasia di path melainkan HMAC-SHA256 atas RAW body,
// diperiksa middleware; tanpa tanda tangan yang cocok, permintaan tidak pernah
// menyentuh basis data.
Route::post('/crm/webhook', [\App\Modules\CRM\Controllers\CrmWebhookController::class, 'handle'])
    ->middleware('crm.signature')
    ->name('crm.webhook');

// Varian bertoken: dipakai selama signing secret vendor belum bisa didapat
// (api.co.id menandatangani, tapi tidak memperlihatkan kuncinya). Token acak
// 40 karakter di URL HTTPS — pola yang sama dengan webhook Telegram & QRISLY.
// Begitu Rahasia Webhook (HMAC) diisi, HMAC yang jadi penjaga dan token
// diabaikan; lihat VerifyCrmWebhookSignature.
Route::post('/crm/webhook/{token}', [\App\Modules\CRM\Controllers\CrmWebhookController::class, 'handle'])
    ->middleware('crm.signature')
    ->name('crm.webhook.token');

// -- Cermin chat nomor utama lewat WAHA (NO auth/CSRF, server-to-server) --
// Dipanggil container WAHA di server yang SAMA lewat 127.0.0.1 — tidak pernah
// menyeberangi internet. Penjaganya token acak di path, ditambah HMAC-SHA512
// bila `hmac.key` dipasang di sesi WAHA; lihat VerifyWahaWebhook.
// Endpoint ini hanya MENULIS cermin baca-saja: tak ada jalur balik ke pelanggan.
Route::post('/crm/waha/webhook/{token}', [\App\Modules\CRM\Controllers\WahaWebhookController::class, 'handle'])
    ->middleware('waha.webhook')
    ->name('crm.waha.webhook');

// -- Lampiran KELUAR untuk diambil Meta (tanpa login, wajib bertanda tangan) --
// Vendor hanya menerima `media_url`; berkas yang kita kirim harus bisa diambil
// sendiri oleh Meta. Penjaganya tanda tangan berumur pendek + rute ini menolak
// lampiran arah MASUK, jadi kiriman pelanggan tetap tertutup.
Route::get('/crm/media/{attachment}', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'mediaPublik'])
    ->middleware('signed')
    ->name('crm.media');

Route::prefix('erp')->group(function () {
    Route::view('/health', 'erp.health');

    // -- Kotak Nota: foto nota kiriman PWA HP yang belum ditempel ke dokumen --
    Route::prefix('nota-kotak')->name('nota-kotak.')->middleware('auth')->group(function () {
        Route::get('/', [\App\Http\Controllers\KotakNotaController::class, 'index'])->name('index');
        Route::get('/daftar', [\App\Http\Controllers\KotakNotaController::class, 'daftar'])->name('daftar');
        Route::get('/{lampiran}/gambar', [\App\Http\Controllers\KotakNotaController::class, 'gambar'])->whereNumber('lampiran')->name('gambar');
        Route::delete('/{lampiran}', [\App\Http\Controllers\KotakNotaController::class, 'destroy'])->whereNumber('lampiran')->name('destroy');
    });

    // -- Karyawan Virtual: otomasi berbentuk karyawan (skill + jurnal kerja). Akses = izin
    //    menu `karyawan-virtual` (EnsureMenuAccess); ganti mode skill: super_admin. --
    Route::prefix('karyawan-virtual')->name('karyawan-virtual.')->middleware('auth')->group(function () {
        $c = \App\Modules\KaryawanVirtual\Controllers\KaryawanVirtualController::class;
        Route::get('/', [$c, 'index'])->name('index');
        Route::get('/{kode}', [$c, 'show'])->name('show');
        Route::post('/{kode}/skill/{skill}/mode', [$c, 'ubahMode'])->name('mode');
        Route::post('/{kode}/skill/{skill}/jalankan', [$c, 'jalankan'])->name('jalankan');
        Route::post('/{kode}/usulan/{usulan}', [$c, 'putuskan'])->whereNumber('usulan')->name('usulan.putuskan');
        $cnc = \App\Modules\KaryawanVirtual\Controllers\PengaturanCncController::class;
        Route::get('/{kode}/pengaturan-cnc', [$cnc, 'show'])->name('cnc.pengaturan');
        Route::post('/{kode}/pengaturan-cnc', [$cnc, 'simpan'])->name('cnc.pengaturan.simpan');
    });

    // -- Intercom divisi: layar stasiun + log panggilan (sinyal via Reverb) --
    Route::prefix('intercom')->name('intercom.')->middleware('auth')->group(function () {
        Route::get('/', [\App\Http\Controllers\IntercomController::class, 'index'])->name('index');
        Route::post('/log', [\App\Http\Controllers\IntercomController::class, 'catat'])->name('log');
        // Alarm "mesin CNC selesai memotong" untuk perangkat stasiun CNC.
        Route::get('/mesin-cnc', \App\Modules\Production\Controllers\AlarmMesinController::class)->name('mesin-cnc');
    });

    // -- CRM: inbox percakapan, triase & notifikasi pesanan --
    Route::prefix('crm')->name('crm.')->group(function () {
        Route::get('/', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'index'])->name('inbox.index');
        // Angka lencana menu CRM di sidebar — ditanya berkala dari halaman mana pun.
        Route::get('/lencana', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'lencana'])
            ->middleware('auth')->name('lencana');
        // Tab "Custom" di panel kanan: hitung harga produk custom tanpa pindah ke Analisa.
        // WAJIB sebelum '/{conversation}' (sama seperti 'template' & 'label').
        Route::get('/harga-custom/form',  [\App\Modules\Analysis\Controllers\CustomPriceController::class, 'panelCrm'])->name('inbox.harga-custom.form');
        Route::get('/harga-custom/hitung', [\App\Modules\Analysis\Controllers\CustomPriceController::class, 'hitungCrm'])->name('inbox.harga-custom.hitung');
        Route::get('/harga-custom/pesanan', [\App\Modules\Analysis\Controllers\CustomPriceController::class, 'pesanan'])->name('inbox.harga-custom.pesanan');
        Route::post('/harga-custom/pesanan', [\App\Modules\Analysis\Controllers\CustomPriceController::class, 'simpanPesanan'])->name('inbox.harga-custom.pesanan.simpan');

        Route::get('/notifikasi', [\App\Modules\CRM\Controllers\CrmNotifikasiController::class, 'index'])->name('notifikasi.index');
        Route::post('/notifikasi/kirim', [\App\Modules\CRM\Controllers\CrmNotifikasiController::class, 'kirimSekarang'])->name('notifikasi.kirim');
        Route::post('/notifikasi/jenis', [\App\Modules\CRM\Controllers\CrmNotifikasiController::class, 'simpanJenis'])->name('notifikasi.jenis');
        // Pengajuan template ke Meta duduk DI SINI, bukan di layar Template
        // Pesan: bunyi notifikasi milik kode (satu bunyi, dua jalur, wajib sama
        // persis), jadi yang bisa dilakukan dari layar cuma mengajukannya.
        Route::post('/notifikasi/template/ajukan', [\App\Modules\CRM\Controllers\CrmNotifikasiController::class, 'ajukanTemplate'])->name('notifikasi.template.ajukan');
        Route::post('/notifikasi/{outbox}/ulangi', [\App\Modules\CRM\Controllers\CrmNotifikasiController::class, 'ulangi'])->name('notifikasi.ulangi');

        // Template & memulai percakapan baru. WAJIB didaftarkan SEBELUM rute
        // '/{conversation}' di bawah, kalau tidak 'template' & 'baru' ditangkap
        // sebagai id percakapan dan halamannya 404.
        // Master label percakapan. Sama seperti 'template', WAJIB berdiri
        // sebelum '/{conversation}' supaya 'label' tidak ditangkap sebagai id.
        Route::get   ('/label',          [\App\Modules\CRM\Controllers\CrmLabelController::class, 'index'])->name('label.index');
        Route::post  ('/label',          [\App\Modules\CRM\Controllers\CrmLabelController::class, 'store'])->name('label.store');
        Route::post  ('/label/dasar',    [\App\Modules\CRM\Controllers\CrmLabelController::class, 'dasar'])->name('label.dasar');
        Route::post  ('/label/{label}',  [\App\Modules\CRM\Controllers\CrmLabelController::class, 'update'])->name('label.update');
        Route::delete('/label/{label}',  [\App\Modules\CRM\Controllers\CrmLabelController::class, 'destroy'])->name('label.destroy');
        // Chip label yang tampil di kolom kiri Inbox — pilihan PER ADMIN.
        Route::post  ('/label-tampil',   [\App\Modules\CRM\Controllers\CrmInboxController::class, 'simpanLabelTampil'])->name('inbox.label-tampil');

        // Agen AI (Tahap 8). Sama seperti tetangganya, WAJIB berdiri sebelum
        // '/{conversation}' supaya 'agen' tidak ditangkap sebagai id percakapan.
        Route::get ('/agen',                 [\App\Modules\CRM\Controllers\CrmAgenController::class, 'index'])->name('agen.index');
        // Berdiri sebelum '/agen/{agen}' supaya 'saran' tidak dibaca sebagai agen.
        Route::get ('/agen/saran',           [\App\Modules\CRM\Controllers\CrmSaranPeriksaController::class, 'index'])->name('agen.saran.index');
        Route::post('/agen/saran/{saran}/tinjau', [\App\Modules\CRM\Controllers\CrmSaranPeriksaController::class, 'tinjau'])->name('agen.saran.tinjau');
        Route::get ('/agen/followup',        [\App\Modules\CRM\Controllers\CrmFollowupController::class, 'index'])->name('agen.followup.index');
        Route::post('/agen/followup',        [\App\Modules\CRM\Controllers\CrmFollowupController::class, 'simpan'])->name('agen.followup.simpan');
        Route::get ('/agen/{agen}',          [\App\Modules\CRM\Controllers\CrmAgenController::class, 'edit'])->name('agen.edit');
        Route::post('/agen/{agen}',          [\App\Modules\CRM\Controllers\CrmAgenController::class, 'update'])->name('agen.update');
        Route::post('/agen/{agen}/pengetahuan', [\App\Modules\CRM\Controllers\CrmAgenController::class, 'simpanPengetahuan'])->name('agen.pengetahuan.simpan');
        Route::post('/agen/{agen}/pengetahuan/{pengetahuan}/pakai', [\App\Modules\CRM\Controllers\CrmAgenController::class, 'pakaiPengetahuan'])->name('agen.pengetahuan.pakai');
        // Menjalankan agen TANPA mengirim apa pun ke pelanggan — satu-satunya
        // jalur yang menghidupkan agen di ronde ini.
        Route::post('/agen/{agen}/uji',      [\App\Modules\CRM\Controllers\CrmAgenController::class, 'uji'])->name('agen.uji');

        // Unduh percakapan tersaring sebagai teks, bahan menyusun pengetahuan agen.
        Route::get ('/ekspor',         [\App\Modules\CRM\Controllers\CrmInboxController::class, 'ekspor'])->name('inbox.ekspor');

        // Sakelar mode WhatsApp Web (darurat selama Coexistence belum keluar di
        // akun Meta): melipat kolom thread supaya layar muat di setengah monitor
        // di samping jendela web.whatsapp.com. Berdiri SEBELUM '/{conversation}'
        // seperti tetangganya, kalau tidak 'mode-wa' dibaca sebagai id chat.
        Route::post('/mode-wa',        [\App\Modules\CRM\Controllers\CrmInboxController::class, 'modeWa'])->name('inbox.mode-wa');
        // Mode WhatsApp Web: buka/buat percakapan dari nomor tanpa mengirim apa
        // pun, supaya tab Pesanan & Buat SO punya kontak untuk ditempeli.
        Route::post('/buka-kontak',    [\App\Modules\CRM\Controllers\CrmInboxController::class, 'bukaKontak'])->name('inbox.buka-kontak');

        Route::get ('/template',       [\App\Modules\CRM\Controllers\CrmTemplateController::class, 'index'])->name('template.index');
        // 'baru' WAJIB berdiri sebelum '/template/{template}' di bawah, kalau
        // tidak ia ditangkap sebagai id template dan halamannya 404.
        Route::get ('/template/baru',  [\App\Modules\CRM\Controllers\CrmTemplateController::class, 'formBaru'])->name('template.baru');
        Route::post('/template/mulai', [\App\Modules\CRM\Controllers\CrmTemplateController::class, 'mulai'])->name('template.mulai');
        Route::post('/template',       [\App\Modules\CRM\Controllers\CrmTemplateController::class, 'store'])->name('template.store');
        Route::post('/template/{template}',        [\App\Modules\CRM\Controllers\CrmTemplateController::class, 'update'])->name('template.update');
        Route::delete('/template/{template}',      [\App\Modules\CRM\Controllers\CrmTemplateController::class, 'destroy'])->name('template.destroy');
        // Buat + submit ke Meta dalam satu langkah — memisahkannya adalah
        // jebakan: yang dibuat tapi lupa diajukan tampak "sudah ada",
        // PENDING selamanya, dan tak pernah sampai ke Meta.
        Route::post('/template/{template}/ajukan', [\App\Modules\CRM\Controllers\CrmTemplateController::class, 'ajukan'])->name('template.ajukan');

        // Potongan balasan ("template teks") — milik kita, gratis, hanya sah di
        // dalam jendela 24 jam. Beda dari template Meta di /crm/template.
        // Rail Produk: mencari produk etalase untuk dikirim tautannya ke chat.
        Route::get   ('/produk',             [\App\Modules\CRM\Controllers\CrmInboxController::class, 'cariProduk'])->name('produk.cari');
        // Tautan luar per SKU (Shopee dsb.). Ditaruh SEBELUM '/{conversation}'
        // seperti tetangganya — kalau tidak, 'produk' dibaca sebagai id chat.
        Route::post  ('/produk/{product}/tautan', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'tambahTautanProduk'])->name('produk.tautan.simpan');
        Route::post  ('/produk/tautan/{link}',    [\App\Modules\CRM\Controllers\CrmInboxController::class, 'ubahTautanProduk'])->name('produk.tautan.ubah');
        Route::delete('/produk/tautan/{link}',    [\App\Modules\CRM\Controllers\CrmInboxController::class, 'hapusTautanProduk'])->name('produk.tautan.hapus');
        // Sub-tab Custom: harga & berat barang buatan ditetapkan dari layar chat,
        // karena di situlah angkanya lahir.
        Route::post  ('/produk/{product}/harga',  [\App\Modules\CRM\Controllers\CrmInboxController::class, 'simpanHargaProduk'])->name('produk.harga');
        // Stok Jubelio produk custom diisi TANGAN — lihat simpanStokJubelio():
        // stok ERP sengaja tidak ikut berubah.
        Route::post  ('/produk/{product}/stok-jubelio', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'simpanStokJubelio'])->name('produk.stok-jubelio');
        Route::post  ('/produk/{product}/stok-shopee',  [\App\Modules\CRM\Controllers\CrmInboxController::class, 'simpanStokShopee'])->name('produk.stok-shopee');
        Route::post  ('/produk/{product}/min-beli-shopee', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'simpanMinBeliShopee'])->name('produk.min-beli-shopee');
        // Sub-tab Market Place: daftar nama+alamat bebas, tidak menempel ke SKU.
        Route::get   ('/pasar',           [\App\Modules\CRM\Controllers\CrmInboxController::class, 'daftarTautanPasar'])->name('pasar.index');
        Route::post  ('/pasar',           [\App\Modules\CRM\Controllers\CrmInboxController::class, 'simpanTautanPasar'])->name('pasar.store');
        Route::post  ('/pasar/{tautan}',  [\App\Modules\CRM\Controllers\CrmInboxController::class, 'ubahTautanPasar'])->name('pasar.update');
        Route::delete('/pasar/{tautan}',  [\App\Modules\CRM\Controllers\CrmInboxController::class, 'hapusTautanPasar'])->name('pasar.destroy');
        // Titipan "kabari kalau stok ada". Rutenya berdiri SEBELUM
        // '/{conversation}' seperti tetangganya, kalau tidak 'titipan-stok'
        // ditangkap sebagai id chat.
        Route::delete('/titipan-stok/{watch}', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'hapusTitipanStok'])->name('titipan-stok.destroy');
        // Pemicu manual pengunduh lampiran; penjadwal bisa mati (di lokal tak
        // pernah hidup), dan lampiran tak boleh menggantung tanpa jalan keluar.
        Route::post  ('/lampiran/unduh',     [\App\Modules\CRM\Controllers\CrmInboxController::class, 'unduhLampiran'])->name('lampiran.unduh');
        // Teruskan pesan: pencarian tujuan + pengirimannya. Sama seperti
        // 'template' di atas, keduanya WAJIB berdiri sebelum '/{conversation}'
        // supaya 'percakapan' dan 'pesan' tidak ditangkap sebagai id chat.
        Route::get ('/percakapan',           [\App\Modules\CRM\Controllers\CrmInboxController::class, 'cariPercakapan'])->name('percakapan.cari');
        // Kontak untuk popup "Mulai Chat": percakapan lama + pelanggan ERP.
        // Sama seperti tetangganya, WAJIB berdiri sebelum '/{conversation}'.
        Route::get ('/kontak',               [\App\Modules\CRM\Controllers\CrmInboxController::class, 'cariKontak'])->name('kontak.cari');
        Route::post('/pesan/{message}/teruskan', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'teruskan'])->name('pesan.teruskan');
        // Lampiran pesan (nota pemasok via WA) → Kotak Nota; dijaga FotoNotaService::bolehNota().
        Route::post('/pesan/{message}/kotak-nota', [\App\Http\Controllers\KotakNotaController::class, 'dariChat'])->name('pesan.kotak-nota');
        // Tambah/hapus template kilat dari rail kanan. Layar Template Pesan
        // punya CRUD penuh; ini jalur pintas untuk kalimat yang baru saja
        // diketik dan ternyata akan dipakai lagi.
        Route::post  ('/template-cepat',             [\App\Modules\CRM\Controllers\CrmInboxController::class, 'simpanTemplateCepat'])->name('template.cepat.store');
        Route::delete('/template-cepat/{template}',  [\App\Modules\CRM\Controllers\CrmInboxController::class, 'hapusTemplateCepat'])->name('template.cepat.destroy');

        // Lampiran disajikan controller (disk privat), bukan lewat /storage.
        Route::get('/lampiran/{attachment}', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'lampiran'])->name('inbox.lampiran');
        Route::post('/lampiran/{attachment}/unduh', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'unduhSatuLampiran'])->name('inbox.lampiran.unduh');

        // Penyegar kolom kiri. WAJIB di atas '/{conversation}': wildcard itu
        // akan menelannya sebagai id percakapan dan membalas 404 yang sunyi.
        Route::get('/daftar-segar', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'daftarSegar'])->name('inbox.daftar-segar');
        Route::get('/pesanan-cari', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'cariPesananTautan'])->name('inbox.pesanan.cari');
        // Tab Foto panel Produk: telusur folder Foto Produk (NAS), hanya lihat. WAJIB di atas '/{conversation}'.
        Route::get('/foto-referensi', [\App\Modules\Galeri\Controllers\FotoReferensiController::class, 'cari'])->name('inbox.foto.cari');
        Route::get('/foto-referensi/thumb', [\App\Modules\Galeri\Controllers\FotoReferensiController::class, 'thumb'])->name('inbox.foto.thumb');
        Route::get('/foto-referensi/berkas', [\App\Modules\Galeri\Controllers\FotoReferensiController::class, 'berkas'])->name('inbox.foto.berkas');
        // Tombol "Chat" di kartu Pemrosesan Pesanan → chat pembeli pesanan itu.
        Route::get('/pesanan/{order}/chat', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'chatPesanan'])->name('inbox.chat-pesanan');
        Route::post('/tutup-otomatis', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'tutupOtomatis'])->name('inbox.tutup-otomatis');

        Route::get('/{conversation}', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'show'])->name('inbox.show');
        Route::post('/{conversation}/balas', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'balas'])->name('inbox.balas');
        // Saran balasan AI CS Shopee (mode saran) — dibaca kotak 💡 di atas kotak ketik.
        Route::get ('/{conversation}/saran-ai', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'saranAi'])->name('inbox.saran-ai');
        Route::post('/{conversation}/saran-ai/{saran}/abaikan', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'abaikanSaranAi'])->name('inbox.saran-ai.abaikan');
        Route::post('/{conversation}/saran-ai/{saran}/pesanan', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'pesananSaranAi'])->name('inbox.saran-ai.pesanan');
        // Pancingan: template bertombol yang membuka lagi jendela 24 jam yang
        // habis di tengah pembahasan (hari libur, di luar jam kerja).
        Route::post('/{conversation}/pancingan', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'pancingan'])->name('inbox.pancingan');
        // Tandai chat sudah dibaca di HP CS (WAHA sendSeen). Manual, tak pernah
        // otomatis: ia memunculkan centang biru di HP pelanggan.
        Route::post('/{conversation}/tandai-dibaca', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'tandaiDibaca'])->name('inbox.tandai-dibaca');
        // Kirim foto produk (etalase) sebagai gambar berikut caption — pratinjau
        // tautan WhatsApp tidak bisa diandalkan, lihat kirimFotoProduk().
        Route::post('/{conversation}/kirim-foto', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'kirimFotoProduk'])->name('inbox.kirim-foto');
        Route::get ('/{conversation}/titipan-stok', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'daftarTitipanStok'])->name('inbox.titipan-stok');
        Route::post('/{conversation}/titipan-stok', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'tandaiTitipanStok'])->name('inbox.titipan-stok.simpan');
        // Dipanggil berkala oleh thread supaya pesan masuk muncul tanpa muat ulang.
        Route::get('/{conversation}/pesan-baru', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'pesanBaru'])->name('inbox.pesan-baru');
        // Riwayat lebih tua — thread dibuka dengan 60 pesan terbaru saja.
        Route::get('/{conversation}/pesan-lama', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'pesanLama'])->name('inbox.pesan-lama');
        Route::post('/{conversation}/oper', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'oper'])->name('inbox.oper');
        Route::post('/{conversation}/reset-pin-toko', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'resetPinToko'])->name('inbox.reset-pin-toko');
        Route::post('/{conversation}/antrean', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'antrean'])->name('inbox.antrean');
        Route::post('/{conversation}/arsip', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'arsip'])->name('inbox.arsip');
        Route::post('/{conversation}/selalu-tutup', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'selaluTutup'])->name('inbox.selalu-tutup');
        Route::post('/{conversation}/distributor', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'distributor'])->name('inbox.distributor');
        // Kembalikan tanda "belum dibaca" — dipakai saat chat terlanjur dibuka
        // tapi belum sempat dikerjakan.
        Route::post('/{conversation}/belum-dibaca', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'belumDibaca'])->name('inbox.belum-dibaca');
        Route::post('/{conversation}/catatan', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'catatan'])->name('inbox.catatan');
        // Nama kontak untuk lead yang belum beli (ketik sendiri / ambil nama profil WhatsApp).
        Route::post('/{conversation}/nama', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'nama'])->name('inbox.nama');
        // Susun SO draft langsung dari layar chat (tab "Pesanan" di rail kanan).
        Route::post('/{conversation}/buat-so', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'buatSo'])->name('inbox.buat-so');
        // Penawaran dari keranjang yang sama — beda urutan dagang, bukan beda alat.
        Route::post('/{conversation}/buat-penawaran', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'buatPenawaran'])->name('inbox.buat-penawaran');
        // Simpan keranjang setengah jadi (alamat, ongkir, produk) supaya tidak
        // hilang saat halaman dimuat ulang atau chat lain dibuka.
        Route::post('/{conversation}/draft-pesanan', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'simpanDraftPesanan'])->name('inbox.draft-pesanan');
        Route::post('/{conversation}/wilayah-dari-alamat', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'wilayahDariAlamat'])->name('inbox.wilayah-dari-alamat');
        Route::get('/{conversation}/pesanan', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'daftarPesanan'])->name('inbox.pesanan');
        // Promo yang berlaku untuk keranjang yang sedang disusun.
        Route::post('/{conversation}/promo', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'promoKeranjang'])->name('inbox.promo');
        // Rincian siap kirim (barang + ongkir + total + tautan bayar).
        Route::post('/{conversation}/pesanan/cek-shopee', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'cekPesananShopee'])->name('inbox.pesanan.cek-shopee');
        Route::post('/{conversation}/pesanan/{order}/rincian', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'rincianPesanan'])->name('inbox.pesanan.rincian');
        Route::post('/{conversation}/pesanan/{order}/lacak', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'lacakPesanan'])->name('inbox.pesanan.lacak');
        Route::post('/{conversation}/pesanan/{order}/nota', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'notaPesanan'])->name('inbox.pesanan.nota');
        Route::post('/{conversation}/pesanan/{order}/tautkan', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'tautkanPesanan'])->name('inbox.pesanan.tautkan');
        Route::post('/{conversation}/pesanan/{order}/lepas', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'lepasPesanan'])->name('inbox.pesanan.lepas');
        Route::post('/{conversation}/pesanan/{order}/instruksi', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'instruksiPesanan'])->name('inbox.pesanan.instruksi');
    });
    Route::get('/dashboard', [\App\Http\Controllers\DashboardController::class, 'index'])->name('dashboard.index');
    Route::get('/dashboard/chart', [\App\Http\Controllers\DashboardController::class, 'chartData'])->name('dashboard.chart');
    Route::get('/dashboard/kanal', [\App\Http\Controllers\DashboardController::class, 'channelData'])->name('dashboard.kanal');
    Route::get('/dashboard/saldo-kas', [\App\Http\Controllers\DashboardController::class, 'saldoKasData'])->name('dashboard.saldo-kas');
    Route::post('/dashboard/saldo-kas/pilihan', [\App\Http\Controllers\DashboardController::class, 'simpanPilihanSaldo'])->name('dashboard.saldo-kas.pilihan');
    Route::get('/dashboard/audit',[\App\Http\Controllers\DashboardController::class, 'audit'])->name('dashboard.audit');

    // Panduan penggunaan in-app (semua user yang login)
    Route::get('/panduan', [\App\Http\Controllers\PanduanController::class, 'index'])->name('panduan.index');

    // Marketplace Settings
    Route::prefix('settings')->group(function () {
        Route::get('/inventory', [\App\Http\Controllers\Inventory\InventorySettingController::class, 'edit'])
            ->name('settings.inventory');
        Route::post('/inventory', [\App\Http\Controllers\Inventory\InventorySettingController::class, 'update'])
            ->name('settings.inventory.update');

        Route::get('/marketplace', [\App\Http\Controllers\Settings\MarketplaceConfigController::class, 'index'])->name('settings.marketplace.index');
        Route::get('/marketplace/stores', [\App\Http\Controllers\Settings\MarketplaceConfigController::class, 'fetchStores'])->name('settings.marketplace.stores');
        Route::post('/marketplace', [\App\Http\Controllers\Settings\MarketplaceConfigController::class, 'store'])->name('settings.marketplace.store');
        Route::put('/marketplace/{id}', [\App\Http\Controllers\Settings\MarketplaceConfigController::class, 'update'])->name('settings.marketplace.update');
        Route::delete('/marketplace/{id}', [\App\Http\Controllers\Settings\MarketplaceConfigController::class, 'destroy'])->name('settings.marketplace.destroy');
        
        Route::resource('payment-fee', \App\Http\Controllers\Settings\PaymentFeeSettingController::class)->names('settings.payment-fee');

        Route::get('/freight', [\App\Http\Controllers\Settings\FreightSettingController::class, 'edit'])->name('settings.freight.edit');
        Route::post('/freight', [\App\Http\Controllers\Settings\FreightSettingController::class, 'update'])->name('settings.freight.update');
        Route::post('/freight/reconcile', [\App\Http\Controllers\Settings\FreightSettingController::class, 'reconcile'])->name('settings.freight.reconcile');

        Route::get('/business-profile', [\App\Http\Controllers\Settings\BusinessProfileController::class, 'edit'])->name('settings.business-profile.edit');
        Route::post('/business-profile', [\App\Http\Controllers\Settings\BusinessProfileController::class, 'update'])->name('settings.business-profile.update');

        // Integrasi — hub aplikasi yang terhubung dengan Noud ERP (Midtrans, Biteship, dst)
        Route::get('/integrations', [\App\Http\Controllers\Settings\IntegrationsController::class, 'index'])->name('settings.integrations.index');

        // Integrasi — Claude AI (Anthropic): asisten pencatat keuangan via Telegram
        Route::get ('/anthropic', [\App\Http\Controllers\Settings\AnthropicSettingController::class, 'edit'])->name('settings.anthropic.edit');
        Route::post('/anthropic', [\App\Http\Controllers\Settings\AnthropicSettingController::class, 'update'])->name('settings.anthropic.update');

        // Integrasi — Telegram "Noud Bot" (notifikasi izin, dll)
        Route::get ('/telegram',              [\App\Http\Controllers\Settings\TelegramSettingController::class, 'edit'])->name('settings.telegram.edit');
        Route::post('/telegram',              [\App\Http\Controllers\Settings\TelegramSettingController::class, 'update'])->name('settings.telegram.update');
        Route::post('/telegram/set-webhook',  [\App\Http\Controllers\Settings\TelegramSettingController::class, 'setWebhook'])->name('settings.telegram.set-webhook');
        Route::post('/telegram/delete-webhook',[\App\Http\Controllers\Settings\TelegramSettingController::class, 'deleteWebhook'])->name('settings.telegram.delete-webhook');
        Route::post('/telegram/link',         [\App\Http\Controllers\Settings\TelegramSettingController::class, 'link'])->name('settings.telegram.link');
        Route::post('/telegram/unlink',       [\App\Http\Controllers\Settings\TelegramSettingController::class, 'unlink'])->name('settings.telegram.unlink');

        // Integrasi — CRM WhatsApp (api.co.id Chat Gateway): kredensial, saklar
        // jangan-kirim, daftar putih penerima & pemantau endpoint webhook.
        Route::get ('/crm',                  [\App\Http\Controllers\Settings\CrmSettingController::class, 'edit'])->name('settings.crm.edit');
        Route::post('/crm',                  [\App\Http\Controllers\Settings\CrmSettingController::class, 'update'])->name('settings.crm.update');
        Route::post('/crm/uji',              [\App\Http\Controllers\Settings\CrmSettingController::class, 'uji'])->name('settings.crm.uji');
        Route::post('/crm/aktifkan-webhook', [\App\Http\Controllers\Settings\CrmSettingController::class, 'aktifkanWebhook'])->name('settings.crm.aktifkan-webhook');
        Route::post('/crm/token-baru',       [\App\Http\Controllers\Settings\CrmSettingController::class, 'regenerateToken'])->name('settings.crm.token-baru');

        // Integrasi — WhatsApp self-host (WAHA). Layar terpisah dari CRM
        // api.co.id: vendor berbeda, kunci berbeda, jatuh sendiri-sendiri.
        // QR & pemutusan sesi dikunci ke admin di dalam controller — menautkan
        // nomor = memberi WAHA kendali penuh atas sebuah akun WhatsApp.
        //
        // {peran} WAJIB ada dan tidak boleh punya nilai bawaan: satu container
        // memegang dua nomor, dan "Putuskan" yang tidak menyebut nomor mana
        // adalah cara termudah memutus nomor utama toko karena mengira sedang
        // mengganti nomor notifikasi.
        $peranWaha = implode('|', \App\Modules\CRM\Support\PeranWaha::SEMUA);

        Route::get ('/waha',                 [\App\Http\Controllers\Settings\WahaSettingController::class, 'edit'])->name('settings.waha.edit');
        Route::post('/waha',                 [\App\Http\Controllers\Settings\WahaSettingController::class, 'update'])->name('settings.waha.update');
        Route::post('/waha/{peran}/uji',      [\App\Http\Controllers\Settings\WahaSettingController::class, 'uji'])->where('peran', $peranWaha)->name('settings.waha.uji');
        Route::post('/waha/{peran}/cermin',   [\App\Http\Controllers\Settings\WahaSettingController::class, 'pasangWebhook'])->where('peran', $peranWaha)->name('settings.waha.cermin');
        Route::post('/waha/{peran}/tarik',    [\App\Http\Controllers\Settings\WahaSettingController::class, 'tarikTertinggal'])->where('peran', $peranWaha)->name('settings.waha.tarik');
        Route::post('/waha/{peran}/tautkan',  [\App\Http\Controllers\Settings\WahaSettingController::class, 'tautkan'])->where('peran', $peranWaha)->name('settings.waha.tautkan');
        Route::post('/waha/{peran}/putuskan', [\App\Http\Controllers\Settings\WahaSettingController::class, 'putuskan'])->where('peran', $peranWaha)->name('settings.waha.putuskan');
        Route::get ('/waha/{peran}/qr',       [\App\Http\Controllers\Settings\WahaSettingController::class, 'qr'])->where('peran', $peranWaha)->name('settings.waha.qr');
        Route::get ('/waha/{peran}/status',   [\App\Http\Controllers\Settings\WahaSettingController::class, 'status'])->where('peran', $peranWaha)->name('settings.waha.status');

        Route::get('/midtrans', [\App\Http\Controllers\Settings\MidtransSettingController::class, 'edit'])->name('settings.midtrans.edit');
        Route::post('/midtrans', [\App\Http\Controllers\Settings\MidtransSettingController::class, 'update'])->name('settings.midtrans.update');
        Route::post('/midtrans/reconcile', [\App\Http\Controllers\Settings\MidtransSettingController::class, 'reconcilePending'])->name('settings.midtrans.reconcile');
        Route::post('/midtrans/pencairan', [\App\Http\Controllers\Settings\MidtransSettingController::class, 'tarikPencairan'])->name('settings.midtrans.pencairan');

        // Integrasi — Pembayaran toko online (Transfer Bank + Kode Unik)
        Route::get ('/payment', [\App\Http\Controllers\Settings\PaymentSettingController::class, 'edit'])->name('settings.payment.edit');
        Route::post('/payment', [\App\Http\Controllers\Settings\PaymentSettingController::class, 'update'])->name('settings.payment.update');
        Route::post('/payment/qris-upload', [\App\Http\Controllers\Settings\PaymentSettingController::class, 'uploadQris'])->name('settings.payment.qris-upload');
        Route::post('/payment/mutasi', [\App\Http\Controllers\Settings\PaymentSettingController::class, 'simpanMutasi'])->name('settings.payment.mutasi');
        Route::post('/payment/mutasi/tarik', [\App\Http\Controllers\Settings\PaymentSettingController::class, 'tarikMutasi'])->name('settings.payment.mutasi-tarik');

        // Integrasi — Cloudflare R2 (penyimpanan media etalase / Produk Store)
        Route::get ('/r2',      [\App\Http\Controllers\Settings\R2SettingController::class, 'edit'])->name('settings.r2.edit');
        Route::post('/r2',      [\App\Http\Controllers\Settings\R2SettingController::class, 'update'])->name('settings.r2.update');
        Route::post('/r2/test', [\App\Http\Controllers\Settings\R2SettingController::class, 'test'])->name('settings.r2.test');

        // Integrasi — Etalase Website (kunci API jembatan /api/storefront/*)
        Route::get ('/storefront',          [\App\Http\Controllers\Settings\StorefrontSettingController::class, 'edit'])->name('settings.storefront.edit');
        Route::post('/storefront',          [\App\Http\Controllers\Settings\StorefrontSettingController::class, 'update'])->name('settings.storefront.update');
        Route::post('/storefront/generate', [\App\Http\Controllers\Settings\StorefrontSettingController::class, 'generate'])->name('settings.storefront.generate');

        // Integrasi marketplace — Jubelio
        Route::get('/jubelio', [\App\Http\Controllers\Settings\JubelioSettingController::class, 'edit'])->name('settings.jubelio.edit');
        Route::get('/jubelio/history', [\App\Http\Controllers\Settings\JubelioSyncLogController::class, 'index'])->name('settings.jubelio.history');
        Route::get('/jubelio/locations', [\App\Http\Controllers\Settings\JubelioSettingController::class, 'fetchLocations'])->name('settings.jubelio.locations');
        Route::post('/jubelio', [\App\Http\Controllers\Settings\JubelioSettingController::class, 'update'])->name('settings.jubelio.update');
        Route::post('/jubelio/test', [\App\Http\Controllers\Settings\JubelioSettingController::class, 'testConnection'])->name('settings.jubelio.test');
        Route::post('/jubelio/reconcile', [\App\Http\Controllers\Settings\JubelioSettingController::class, 'reconcileStock'])->name('settings.jubelio.reconcile');
        Route::post('/jubelio/channel-map', [\App\Http\Controllers\Settings\JubelioSettingController::class, 'storeChannelMap'])->name('settings.jubelio.channel-map.store');
        Route::post('/jubelio/marketplace-config', [\App\Http\Controllers\Settings\JubelioSettingController::class, 'saveMarketplaceConfig'])->name('settings.jubelio.marketplace-config.store');
        Route::delete('/jubelio/channel-map/{id}', [\App\Http\Controllers\Settings\JubelioSettingController::class, 'destroyChannelMap'])->name('settings.jubelio.channel-map.destroy');

        // Integrasi kurir — Biteship
        Route::get('/shipping/rajaongkir', [\App\Http\Controllers\Settings\ShippingSettingController::class, 'rajaongkir'])->name('settings.shipping.rajaongkir');
        Route::post('/shipping/rajaongkir', [\App\Http\Controllers\Settings\ShippingSettingController::class, 'updateRajaongkir'])->name('settings.shipping.rajaongkir.update');
        Route::get('/shipping/rajaongkir/areas', \App\Http\Controllers\Shipping\AreaSearchController::class)->name('settings.shipping.rajaongkir.areas');
        Route::get('/shipping/biteship', [\App\Http\Controllers\Settings\ShippingSettingController::class, 'biteship'])->name('settings.shipping.biteship');
        Route::post('/shipping/biteship', [\App\Http\Controllers\Settings\ShippingSettingController::class, 'updateBiteship'])->name('settings.shipping.biteship.update');
        Route::get('/shipping/kiriminaja', [\App\Http\Controllers\Settings\ShippingSettingController::class, 'kiriminaja'])->name('settings.shipping.kiriminaja');
        Route::post('/shipping/kiriminaja', [\App\Http\Controllers\Settings\ShippingSettingController::class, 'updateKiriminaja'])->name('settings.shipping.kiriminaja.update');
        Route::get('/shipping/jubelio-shipment', [\App\Http\Controllers\Settings\ShippingSettingController::class, 'jubelioShipment'])->name('settings.shipping.jubelio-shipment');
        Route::post('/shipping/jubelio-shipment', [\App\Http\Controllers\Settings\ShippingSettingController::class, 'updateJubelioShipment'])->name('settings.shipping.jubelio-shipment.update');
        Route::post('/shipping/jubelio-shipment/test', [\App\Http\Controllers\Settings\ShippingSettingController::class, 'testJubelioShipment'])->name('settings.shipping.jubelio-shipment.test');

        // Jasa Kirim — kurir manual (ekspedisi non-API)
        Route::get('/shipping-couriers', [\App\Http\Controllers\Settings\ManualCourierController::class, 'index'])->name('settings.shipping-couriers.index');
        Route::post('/shipping-couriers', [\App\Http\Controllers\Settings\ManualCourierController::class, 'store'])->name('settings.shipping-couriers.store');
        Route::put('/shipping-couriers/{manualCourier}', [\App\Http\Controllers\Settings\ManualCourierController::class, 'update'])->name('settings.shipping-couriers.update');
        Route::post('/shipping-couriers/{manualCourier}/toggle', [\App\Http\Controllers\Settings\ManualCourierController::class, 'toggle'])->name('settings.shipping-couriers.toggle');
        Route::delete('/shipping-couriers/{manualCourier}', [\App\Http\Controllers\Settings\ManualCourierController::class, 'destroy'])->name('settings.shipping-couriers.destroy');

        // User & Akses (super_admin & admin only — di-guard di controller)
        Route::resource('users', \App\Http\Controllers\Settings\UserController::class)
            ->names('settings.users')
            ->parameters(['users' => 'user'])
            ->except(['create','show','edit']);
        Route::post('users/{user}/toggle-active', [\App\Http\Controllers\Settings\UserController::class, 'toggleActive'])
            ->name('settings.users.toggle-active');
    });
});

// SDM Module
Route::prefix('erp/sdm')->name('sdm.')->group(function () {
    // Penilaian Karyawan (owner) — dipindah dari Produksi → Waktu Standar (29 Nov 2026).
    Route::get ('penilaian', [\App\Modules\SDM\Controllers\PenilaianKaryawanController::class, 'index'])->name('penilaian.index');
    Route::get ('penilaian/assembling', [\App\Modules\Production\Controllers\WaktuStandarController::class, 'rapor'])->name('penilaian.assembling');
    Route::get ('penilaian/cnc', [\App\Modules\Production\Controllers\WaktuStandarController::class, 'cnc'])->name('penilaian.cnc');
    Route::get ('penilaian/packing', [\App\Modules\SDM\Controllers\PenilaianKaryawanController::class, 'packing'])->name('penilaian.packing');
    Route::post('penilaian/packing', [\App\Modules\SDM\Controllers\PenilaianKaryawanController::class, 'simpanPacking'])->name('penilaian.packing.simpan');
    Route::get ('penilaian/pengaturan', [\App\Modules\Production\Controllers\WaktuStandarController::class, 'penilaian'])->name('penilaian.pengaturan');
    Route::post('penilaian/pengaturan', [\App\Modules\Production\Controllers\WaktuStandarController::class, 'simpanParam'])->name('penilaian.pengaturan.simpan');
    Route::post('karyawan/{id}/archive', [\App\Modules\SDM\Controllers\KaryawanController::class, 'archive'])->name('karyawan.archive');
    Route::post('karyawan/{id}/restore', [\App\Modules\SDM\Controllers\KaryawanController::class, 'restore'])->name('karyawan.restore');
    Route::resource('karyawan', \App\Modules\SDM\Controllers\KaryawanController::class);

    // Absensi dashboard — per-karyawan per-bulan dengan kolom gaji/lembur/tunjangan.
    Route::get ('absensi',                [\App\Modules\SDM\Controllers\AttendanceController::class, 'dashboard'])     ->name('absensi.index');
    Route::post('absensi/update-status',  [\App\Modules\SDM\Controllers\AttendanceController::class, 'updateStatus'])  ->name('absensi.update-status');
    Route::post('absensi/upload-excel',   [\App\Modules\SDM\Controllers\AttendanceController::class, 'uploadExcel'])   ->name('absensi.upload-excel');
    Route::post('absensi/save-notes',     [\App\Modules\SDM\Controllers\AttendanceController::class, 'saveNotes'])    ->name('absensi.save-notes');

    Route::get('periode-gaji', [\App\Modules\SDM\Controllers\PeriodePenggajianController::class, 'index'])->name('periode-gaji.index');
    Route::get('periode-gaji/create', [\App\Modules\SDM\Controllers\PeriodePenggajianController::class, 'create'])->name('periode-gaji.create');
    Route::post('periode-gaji', [\App\Modules\SDM\Controllers\PeriodePenggajianController::class, 'store'])->name('periode-gaji.store');
    Route::match(['get', 'post'], 'periode-gaji/open-or-create', [\App\Modules\SDM\Controllers\PeriodePenggajianController::class, 'openOrCreate'])->name('periode-gaji.open-or-create');
    Route::get('periode-gaji/settings', [\App\Modules\SDM\Controllers\PeriodePenggajianController::class, 'settings'])->name('periode-gaji.settings');
    Route::post('periode-gaji/ensure-current', [\App\Modules\SDM\Controllers\PeriodePenggajianController::class, 'ensureCurrentMonth'])->name('periode-gaji.ensure-current');
    Route::get('periode-gaji/{id}', [\App\Modules\SDM\Controllers\PeriodePenggajianController::class, 'show'])->name('periode-gaji.show');
    Route::delete('periode-gaji/{id}', [\App\Modules\SDM\Controllers\PeriodePenggajianController::class, 'destroy'])->name('periode-gaji.destroy');
    Route::post('periode-gaji/{id}/upload-excel', [\App\Modules\SDM\Controllers\PeriodePenggajianController::class, 'uploadExcel'])->name('periode-gaji.upload');
    Route::post('periode-gaji/{id}/generate-slips', [\App\Modules\SDM\Controllers\PeriodePenggajianController::class, 'generateSlips'])->name('periode-gaji.generate-slips');
    Route::post('periode-gaji/{id}/finalize', [\App\Modules\SDM\Controllers\PeriodePenggajianController::class, 'finalize'])->name('periode-gaji.finalize');
    Route::post('periode-gaji/{id}/void', [\App\Modules\SDM\Controllers\PeriodePenggajianController::class, 'void'])->name('periode-gaji.void');
    Route::get('periode-gaji/{id}/print-all', [\App\Modules\SDM\Controllers\PeriodePenggajianController::class, 'printAll'])->name('periode-gaji.print-all');

    Route::get('slip-gaji/{id}', [\App\Modules\SDM\Controllers\SlipGajiController::class, 'show'])->name('slip-gaji.show');
    Route::get('slip-gaji/{id}/edit', [\App\Modules\SDM\Controllers\SlipGajiController::class, 'edit'])->name('slip-gaji.edit');
    Route::put('slip-gaji/{id}', [\App\Modules\SDM\Controllers\SlipGajiController::class, 'update'])->name('slip-gaji.update');
    Route::get('slip-gaji/{id}/print', [\App\Modules\SDM\Controllers\SlipGajiController::class, 'print'])->name('slip-gaji.print');
    Route::post('slip-gaji/{id}/regenerate', [\App\Modules\SDM\Controllers\SlipGajiController::class, 'regenerate'])->name('slip-gaji.regenerate');

    Route::get('attendance/{periodeId}', [\App\Modules\SDM\Controllers\AttendanceController::class, 'index'])->name('attendance.index');
    Route::get('attendance/{periodeId}/{id}/edit', [\App\Modules\SDM\Controllers\AttendanceController::class, 'edit'])->name('attendance.edit');
    Route::put('attendance/{id}', [\App\Modules\SDM\Controllers\AttendanceController::class, 'update'])->name('attendance.update');

    // Mesin Fingerprint
    Route::get   ('mesin',                [\App\Modules\SDM\Controllers\FingerprintMachineController::class, 'index'])  ->name('mesin.index');
    Route::get   ('mesin/create',         [\App\Modules\SDM\Controllers\FingerprintMachineController::class, 'create']) ->name('mesin.create');
    Route::post  ('mesin',                [\App\Modules\SDM\Controllers\FingerprintMachineController::class, 'store'])  ->name('mesin.store');
    Route::get   ('mesin/{id}',           [\App\Modules\SDM\Controllers\FingerprintMachineController::class, 'show'])   ->name('mesin.show');
    Route::get   ('mesin/{id}/edit',      [\App\Modules\SDM\Controllers\FingerprintMachineController::class, 'edit'])   ->name('mesin.edit');
    Route::put   ('mesin/{id}',           [\App\Modules\SDM\Controllers\FingerprintMachineController::class, 'update']) ->name('mesin.update');
    Route::delete('mesin/{id}',           [\App\Modules\SDM\Controllers\FingerprintMachineController::class, 'destroy'])->name('mesin.destroy');
    Route::post  ('mesin/{id}/test',      [\App\Modules\SDM\Controllers\FingerprintMachineController::class, 'testConnection'])->name('mesin.test');
    Route::post  ('mesin/{id}/sync',      [\App\Modules\SDM\Controllers\FingerprintMachineController::class, 'syncAttendance'])->name('mesin.sync');
    Route::post  ('mesin/{id}/archive',   [\App\Modules\SDM\Controllers\FingerprintMachineController::class, 'archive'])  ->name('mesin.archive');
    Route::post  ('mesin/{id}/unarchive', [\App\Modules\SDM\Controllers\FingerprintMachineController::class, 'unarchive'])->name('mesin.unarchive');
    Route::get   ('mesin/{id}/logs',      [\App\Modules\SDM\Controllers\FingerprintMachineController::class, 'logs'])   ->name('mesin.logs');
    Route::get   ('mesin/{id}/adms-activity', [\App\Modules\SDM\Controllers\FingerprintMachineController::class, 'admsActivity'])->name('mesin.adms-activity');

    // Izin / Jadwal Lembur (sub-tab Absensi)
    Route::get   ('izin',          [\App\Modules\SDM\Controllers\IzinController::class, 'index'])  ->name('izin.index');
    Route::get   ('izin/create',   [\App\Modules\SDM\Controllers\IzinController::class, 'create']) ->name('izin.create');
    Route::post  ('izin',          [\App\Modules\SDM\Controllers\IzinController::class, 'store'])  ->name('izin.store');
    Route::delete('izin/{id}',     [\App\Modules\SDM\Controllers\IzinController::class, 'destroy'])->name('izin.destroy');

    // Pengajuan Izin dari PWA karyawan (kotak masuk approval, sub-tab Absensi)
    Route::get ('pengajuan-izin',              [\App\Modules\SDM\Controllers\PengajuanIzinController::class, 'index'])  ->name('pengajuan-izin.index');
    Route::get ('pengajuan-izin/{id}',         [\App\Modules\SDM\Controllers\PengajuanIzinController::class, 'show'])->whereNumber('id')->name('pengajuan-izin.show');
    Route::post('pengajuan-izin/{id}/approve', [\App\Modules\SDM\Controllers\PengajuanIzinController::class, 'approve'])->name('pengajuan-izin.approve');
    Route::post('pengajuan-izin/{id}/reject',  [\App\Modules\SDM\Controllers\PengajuanIzinController::class, 'reject']) ->name('pengajuan-izin.reject');
    Route::post('pengajuan-izin/{id}/cancel',  [\App\Modules\SDM\Controllers\PengajuanIzinController::class, 'cancel']) ->name('pengajuan-izin.cancel');

    // Surat Peringatan (sub-tab Absensi)
    Route::resource('sp', \App\Modules\SDM\Controllers\SpHistoryController::class)->except(['show']);

    // Kebijakan Penggajian (sub-tab Absensi) — landing redirect ke Rule
    Route::get ('kebijakan',          [\App\Modules\SDM\Controllers\KebijakanController::class, 'index'])->name('kebijakan.index');
    Route::get ('kebijakan/kolom',    [\App\Modules\SDM\Controllers\KebijakanController::class, 'kolomIndex'])->name('kebijakan.kolom.index');
    Route::post('kebijakan/kolom',    [\App\Modules\SDM\Controllers\KebijakanController::class, 'kolomStore'])->name('kebijakan.kolom.store');
    Route::put ('kebijakan/kolom/{id}',    [\App\Modules\SDM\Controllers\KebijakanController::class, 'kolomUpdate'])->name('kebijakan.kolom.update');
    Route::delete('kebijakan/kolom/{id}',  [\App\Modules\SDM\Controllers\KebijakanController::class, 'kolomDestroy'])->name('kebijakan.kolom.destroy');
    Route::post('kebijakan/summary',  [\App\Modules\SDM\Controllers\KebijakanController::class, 'summaryStore'])->name('kebijakan.summary.store');
    Route::put ('kebijakan/summary/{id}',   [\App\Modules\SDM\Controllers\KebijakanController::class, 'summaryUpdate'])->name('kebijakan.summary.update');
    Route::delete('kebijakan/summary/{id}', [\App\Modules\SDM\Controllers\KebijakanController::class, 'summaryDestroy'])->name('kebijakan.summary.destroy');
    Route::post('kebijakan/summary/{id}/value', [\App\Modules\SDM\Controllers\KebijakanController::class, 'summaryValueSave'])->name('kebijakan.summary.value.save');
    Route::get ('kebijakan/rule',     [\App\Modules\SDM\Controllers\KebijakanController::class, 'ruleIndex'])->name('kebijakan.rule.index');
    Route::get ('kebijakan/rule/create',     [\App\Modules\SDM\Controllers\KebijakanController::class, 'ruleCreate'])->name('kebijakan.rule.create');
    Route::post('kebijakan/rule',     [\App\Modules\SDM\Controllers\KebijakanController::class, 'ruleStore'])->name('kebijakan.rule.store');
    Route::get ('kebijakan/rule/{id}/edit',  [\App\Modules\SDM\Controllers\KebijakanController::class, 'ruleEdit'])->name('kebijakan.rule.edit');
    Route::put ('kebijakan/rule/{id}',       [\App\Modules\SDM\Controllers\KebijakanController::class, 'ruleUpdate'])->name('kebijakan.rule.update');
    Route::delete('kebijakan/rule/{id}',     [\App\Modules\SDM\Controllers\KebijakanController::class, 'ruleDestroy'])->name('kebijakan.rule.destroy');

    // Pengaturan Akun & Rate Payroll (sub-tab Kebijakan)
    Route::get('kebijakan/pengaturan', [\App\Modules\SDM\Controllers\PayrollSettingController::class, 'edit'])  ->name('kebijakan.pengaturan.edit');
    Route::put('kebijakan/pengaturan', [\App\Modules\SDM\Controllers\PayrollSettingController::class, 'update'])->name('kebijakan.pengaturan.update');

    // Hari Libur Nasional (sub-tab Absensi)
    Route::resource('libur', \App\Modules\SDM\Controllers\NationalHolidayController::class)->except(['show']);

    // Kasbon (sub-tab Absensi)
    Route::get   ('kasbon',                 [\App\Modules\SDM\Controllers\KasbonController::class, 'index'])  ->name('kasbon.index');
    Route::get   ('kasbon/create',          [\App\Modules\SDM\Controllers\KasbonController::class, 'create']) ->name('kasbon.create');
    Route::post  ('kasbon',                 [\App\Modules\SDM\Controllers\KasbonController::class, 'store'])  ->name('kasbon.store');
    Route::get   ('kasbon/{id}',            [\App\Modules\SDM\Controllers\KasbonController::class, 'show'])   ->name('kasbon.show');
    Route::get   ('kasbon/{id}/edit',       [\App\Modules\SDM\Controllers\KasbonController::class, 'edit'])   ->name('kasbon.edit');
    Route::put   ('kasbon/{id}',            [\App\Modules\SDM\Controllers\KasbonController::class, 'update']) ->name('kasbon.update');
    Route::delete('kasbon/{id}',            [\App\Modules\SDM\Controllers\KasbonController::class, 'destroy'])->name('kasbon.destroy');
    Route::post  ('kasbon/{id}/post',       [\App\Modules\SDM\Controllers\KasbonController::class, 'post'])   ->name('kasbon.post');
    Route::post  ('kasbon/{id}/void',       [\App\Modules\SDM\Controllers\KasbonController::class, 'void'])   ->name('kasbon.void');

    // Pembayaran Kasbon Manual (sub-tab Absensi)
    Route::get   ('kasbon-pembayaran',           [\App\Modules\SDM\Controllers\KasbonPembayaranController::class, 'index'])  ->name('kasbon-pembayaran.index');
    Route::get   ('kasbon-pembayaran/create',    [\App\Modules\SDM\Controllers\KasbonPembayaranController::class, 'create']) ->name('kasbon-pembayaran.create');
    Route::post  ('kasbon-pembayaran',           [\App\Modules\SDM\Controllers\KasbonPembayaranController::class, 'store'])  ->name('kasbon-pembayaran.store');
    Route::get   ('kasbon-pembayaran/{id}',      [\App\Modules\SDM\Controllers\KasbonPembayaranController::class, 'show'])   ->name('kasbon-pembayaran.show');
    Route::get   ('kasbon-pembayaran/{id}/edit', [\App\Modules\SDM\Controllers\KasbonPembayaranController::class, 'edit'])   ->name('kasbon-pembayaran.edit');
    Route::put   ('kasbon-pembayaran/{id}',      [\App\Modules\SDM\Controllers\KasbonPembayaranController::class, 'update']) ->name('kasbon-pembayaran.update');
    Route::delete('kasbon-pembayaran/{id}',      [\App\Modules\SDM\Controllers\KasbonPembayaranController::class, 'destroy'])->name('kasbon-pembayaran.destroy');
    Route::post  ('kasbon-pembayaran/{id}/post', [\App\Modules\SDM\Controllers\KasbonPembayaranController::class, 'post'])   ->name('kasbon-pembayaran.post');
    Route::post  ('kasbon-pembayaran/{id}/void', [\App\Modules\SDM\Controllers\KasbonPembayaranController::class, 'void'])   ->name('kasbon-pembayaran.void');

});

// ADMS endpoints untuk fingerprint machine (tanpa CSRF — di-exclude di bootstrap/app.php)
Route::prefix('iclock')->group(function () {
    Route::get   ('ping',       [\App\Modules\SDM\Controllers\AdmsController::class, 'ping']);
    Route::match (['get','post'], 'cdata', [\App\Modules\SDM\Controllers\AdmsController::class, 'cdata']);
    Route::get   ('getrequest', [\App\Modules\SDM\Controllers\AdmsController::class, 'getrequest']);
    Route::post  ('devicecmd',  [\App\Modules\SDM\Controllers\AdmsController::class, 'devicecmd']);
    // Catch-all: log path apapun yang mesin coba akses, return 404
    Route::any   ('{any}',      [\App\Modules\SDM\Controllers\AdmsController::class, 'catchAll'])->where('any', '.*');
});

// API helper SDM
Route::get('/erp/api/karyawan/by-department/{deptId}', [\App\Modules\SDM\Controllers\KaryawanController::class, 'searchByDepartment'])->name('api.karyawan.by-department');
Route::get('/erp/api/karyawan/except-department/{deptId}', [\App\Modules\SDM\Controllers\KaryawanController::class, 'searchExceptDepartment'])->name('api.karyawan.except-department');

Route::prefix('erp/master')->group(function () {
    // Pelanggan kembar — WAJIB di atas resource, kalau tidak 'kembar' tertangkap sebagai {customer}.
    Route::get('customers/kembar', [CustomerController::class, 'kembar'])->name('customers.kembar');
    Route::post('customers/kembar/gabung', [CustomerController::class, 'gabungKembar'])->name('customers.kembar.gabung');
    Route::resource('customers', CustomerController::class);
    Route::post('customers/{id}/archive', [CustomerController::class, 'archive'])->name('customers.archive');
    Route::post('customers/{id}/restore', [CustomerController::class, 'restore'])->name('customers.restore');

    // Cabang pelanggan — alamat kirim tambahan. Bersarang di bawah pelanggannya
    // supaya kepemilikannya terbaca dari URL dan tak pernah jadi daftar lepas.
    Route::prefix('customers/{customer}/cabang')->name('customers.branches.')->group(function () {
        Route::get('create', [CustomerBranchController::class, 'create'])->name('create');
        Route::post('/', [CustomerBranchController::class, 'store'])->name('store');
        Route::get('{cabang}/edit', [CustomerBranchController::class, 'edit'])->name('edit');
        Route::put('{cabang}', [CustomerBranchController::class, 'update'])->name('update');
        Route::post('{cabang}/archive', [CustomerBranchController::class, 'archive'])->name('archive');
        Route::post('{cabang}/restore', [CustomerBranchController::class, 'restore'])->name('restore');
        Route::delete('{cabang}', [CustomerBranchController::class, 'destroy'])->name('destroy');
    });
});

Route::get('/erp/api/customers/search', [CustomerController::class, 'search']);
Route::get('/erp/api/products/search', [ProductController::class, 'search']);
Route::get('/erp/api/products/{id}/stock', [ProductController::class, 'stock']);
Route::get('/erp/api/products/{id}/units', [ProductController::class, 'units']);
Route::get('/erp/api/products/{id}/prices', [ProductController::class, 'prices']);
Route::get('/erp/api/products/{id}/components', [ProductController::class, 'components']);
Route::get('/erp/api/bundle/{id}/components', [ProductBundleController::class, 'components']);

Route::get('/erp/customers/address/{id}', function ($id, \Illuminate\Http\Request $request) {
    // `?branch=` — alamat cabang bila pesanannya untuk cabang. Tanpa ini kolom
    // alamat di form Penawaran selalu terisi alamat pusat.
    $tujuan = \App\Models\CustomerBranch::tujuanUntuk($id, $request->input('branch'));

    return response()->json([
        'shipping_address' => $tujuan?->shipping_address,
    ]);
});

Route::post('/erp/customers/store-ajax', [CustomerController::class, 'storeAjax']);
Route::post('/customers/store', [CustomerController::class, 'storeAjax']);

// Embed cek ongkir (SO/Invoice): alamat customer + rates + area search (tanpa nama → lolos menu-gate utk semua authed)
Route::get('/erp/api/customers/{id}/shipping', [CustomerController::class, 'shippingInfo']);
Route::post('/erp/api/customers/{id}/shipping', [CustomerController::class, 'updateShipping']);
Route::match(['get', 'post'], '/erp/api/shipping/rates', \App\Http\Controllers\Shipping\RatesController::class);
Route::get('/erp/api/shipping/areas', \App\Http\Controllers\Shipping\AreaSearchController::class);
Route::get('/erp/api/shipping/reverse-geocode', \App\Http\Controllers\Shipping\ReverseGeocodeController::class);
Route::post('/erp/api/shipping/weight', \App\Http\Controllers\Shipping\WeightController::class);

Route::get('/erp/api/quotation/{id}', function ($id) {
    $q = \App\Models\SalesQuotation::with('items.product', 'customer')
        ->findOrFail($id);
    return response()->json($q);
});

Route::get('/erp/api/quotations/{id}', [QuotationController::class, 'showApi']);
Route::get('/erp/api/sales-order/{id}', [SalesOrderController::class, 'info']);
Route::get('/erp/api/sales-orders/{id}', [SalesOrderController::class, 'showApi']);
Route::get('/erp/api/product-stock/{product}', [\App\Http\Controllers\Inventory\ProductController::class, 'stock']);

Route::get('/erp/api/product-stock/{productId}/{warehouseId}', function ($productId, $warehouseId) {
    $stock = \App\Core\Inventory\ProductStock::where([
        'product_id' => $productId,
        'warehouse_id' => $warehouseId
    ])->first();

    $reserved = \App\Core\Inventory\StockReservation::where([
        'product_id' => $productId,
        'warehouse_id' => $warehouseId
    ])->sum('qty_reserved');

    return response()->json([
        'qty_on_hand' => (float) ($stock->qty_on_hand ?? 0),
        'qty_reserved' => (float) $reserved,
        'qty_available' => (float) (($stock->qty_on_hand ?? 0) - $reserved),
        'available_stock' => (float) (($stock->qty_on_hand ?? 0) - $reserved)
    ]);
});

Route::prefix('erp/accounting')->group(function () {
    Route::prefix('accounts')->group(function () {
        Route::get('/', [\App\Http\Controllers\Accounting\AccountController::class, 'index'])->name('accounts.index');
        Route::get('/create', [\App\Http\Controllers\Accounting\AccountController::class, 'create'])->name('accounts.create');
        Route::post('/', [\App\Http\Controllers\Accounting\AccountController::class, 'store'])->name('accounts.store');
        Route::get('/{account}/edit', [\App\Http\Controllers\Accounting\AccountController::class, 'edit'])->name('accounts.edit');
        Route::put('/{account}', [\App\Http\Controllers\Accounting\AccountController::class, 'update'])->name('accounts.update');
        Route::delete('/{account}', [\App\Http\Controllers\Accounting\AccountController::class, 'destroy'])->name('accounts.destroy');
        Route::get('/next-code', [\App\Http\Controllers\Accounting\AccountController::class, 'getNextCode'])->name('accounts.next-code');
        Route::get('/search', [\App\Http\Controllers\Accounting\AccountController::class, 'search'])->name('accounts.search');
        Route::post('/{account}/archive', [\App\Http\Controllers\Accounting\AccountController::class, 'archive'])->name('accounts.archive');
        Route::post('/{account}/restore', [\App\Http\Controllers\Accounting\AccountController::class, 'restore'])->name('accounts.restore');
        Route::get('/opening-balance', [\App\Http\Controllers\Accounting\OpeningBalanceController::class, 'index'])->name('accounts.opening-balance.index');
        Route::get('/opening-balance/create', [\App\Http\Controllers\Accounting\OpeningBalanceController::class, 'create'])->name('accounts.opening-balance.create');
        Route::post('/opening-balance', [\App\Http\Controllers\Accounting\OpeningBalanceController::class, 'store'])->name('accounts.opening-balance.store');
        Route::get('/opening-balance/products/template', [\App\Http\Controllers\Accounting\OpeningBalanceController::class, 'productsImportTemplate'])->name('accounts.opening-balance.products.template');
        Route::post('/opening-balance/products/import', [\App\Http\Controllers\Accounting\OpeningBalanceController::class, 'productsImport'])->name('accounts.opening-balance.products.import');
        Route::get('/opening-balance/{journal}/edit', [\App\Http\Controllers\Accounting\OpeningBalanceController::class, 'edit'])->name('accounts.opening-balance.edit');
        Route::put('/opening-balance/{journal}', [\App\Http\Controllers\Accounting\OpeningBalanceController::class, 'update'])->name('accounts.opening-balance.update');
        Route::delete('/opening-balance/{journal}', [\App\Http\Controllers\Accounting\OpeningBalanceController::class, 'destroy'])->name('accounts.opening-balance.destroy');
        Route::get('/{account}', [\App\Http\Controllers\Accounting\AccountController::class, 'show'])->name('accounts.show');
    });

    Route::get('/period/create/{year}/{month}', function ($year, $month) {
        $service = new PeriodService();
        $service->createPeriod($year, $month);
        return "Period created.";
    });

    Route::prefix('period')->name('accounting.period.')->group(function () {
        Route::get('/list', [\App\Http\Controllers\Accounting\AccountingPeriodController::class, 'index'])->name('index');
        Route::post('/ensure-current', [\App\Http\Controllers\Accounting\AccountingPeriodController::class, 'ensureCurrent'])->name('ensure-current');
        Route::get('/{year}/{month}/preview', [\App\Http\Controllers\Accounting\AccountingPeriodController::class, 'preview'])->whereNumber('year')->whereNumber('month')->name('preview');
        Route::post('/{year}/{month}/close', [\App\Http\Controllers\Accounting\AccountingPeriodController::class, 'close'])->whereNumber('year')->whereNumber('month')->name('close');
        Route::post('/{year}/{month}/reopen', [\App\Http\Controllers\Accounting\AccountingPeriodController::class, 'reopen'])->whereNumber('year')->whereNumber('month')->name('reopen');
    });

    Route::prefix('reports')->name('accounting.reports.')->group(function () {
        Route::get('/balance-sheet', [\App\Http\Controllers\Accounting\FinancialReportController::class, 'balanceSheet'])->name('balance-sheet');
        Route::get('/income-statement', [\App\Http\Controllers\Accounting\FinancialReportController::class, 'incomeStatement'])->name('income-statement');

        // Laporan Pajak — PPh Final UMKM 0,5%
        Route::prefix('pajak')->name('pajak.')->controller(\App\Http\Controllers\Accounting\TaxReportController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/simulasi', 'simulasi')->name('simulasi');
            Route::get('/{tahun}/{bulan}', 'masa')->whereNumber('tahun')->whereNumber('bulan')->name('masa');
            Route::get('/{tahun}/{bulan}/excel', 'excel')->whereNumber('tahun')->whereNumber('bulan')->name('excel');
            Route::post('/setoran', 'storeSetoran')->name('setoran.store');
            Route::post('/omzet-luar', 'storeOmzetLuar')->name('omzet-luar.store');
            Route::post('/setoran/tandai', 'tandaiSetoran')->name('setoran.tandai');
            Route::delete('/setoran/{payment}', 'destroySetoran')->name('setoran.destroy');
            Route::post('/{tahun}/{bulan}/bukukan-hutang', 'bukukanHutang')->whereNumber('tahun')->whereNumber('bulan')->name('hutang.bukukan');
        });
    });
});

/*
|--------------------------------------------------------------------------
| STORE — etalase web (Produk Store + Kategori). Konten untuk noudakrilik.com.
|--------------------------------------------------------------------------
*/
Route::prefix('erp/store')->group(function () {
    // Beranda etalase — isi halaman depan noudakrilik.com (teks, gambar, FAQ).
    Route::get   ('/homepage',       [\App\Http\Controllers\Store\StoreHomepageController::class, 'edit'])->name('store.homepage.edit');
    Route::put   ('/homepage',       [\App\Http\Controllers\Store\StoreHomepageController::class, 'update'])->name('store.homepage.update');
    Route::post  ('/homepage/reset', [\App\Http\Controllers\Store\StoreHomepageController::class, 'reset'])->name('store.homepage.reset');

    // Bank kata kunci SEO (riset AI + Search Console + manual) — bahan caption foto Galeri web.
    Route::prefix('kata-kunci')->name('store.kata-kunci.')->controller(\App\Modules\Seo\Controllers\KataKunciController::class)->group(function () {
        Route::get   ('/',              'index')->name('index');
        Route::post  ('/',              'simpan')->name('simpan');
        Route::put   ('/{kata}',        'ubah')->whereNumber('kata')->name('ubah');
        Route::delete('/{kata}',        'hapus')->whereNumber('kata')->name('hapus');
        Route::post  ('/riset',         'riset')->name('riset');
        Route::post  ('/jenis',         'simpanJenis')->name('jenis.simpan');
        Route::put   ('/jenis/{jenis}', 'ubahJenis')->whereNumber('jenis')->name('jenis.ubah');
        Route::post  ('/tarik-gsc',     'tarikGsc')->name('tarik-gsc');
        Route::post  ('/kelompokkan',   'kelompokkan')->name('kelompokkan');
        Route::post  ('/hitung-skor',   'hitungSkor')->name('hitung-skor');
        Route::post  ('/jenis/{jenis}/autocomplete', 'autocomplete')->whereNumber('jenis')->name('autocomplete');
        // Laporan halaman tampil-tapi-tak-diklik + usulan judul/deskripsi.
        Route::get   ('/halaman',                 'halaman')->name('halaman');
        Route::post  ('/halaman/susun',           'susunHalaman')->name('halaman.susun');
        Route::post  ('/halaman/{saran}/pakai',   'pakaiSaran')->whereNumber('saran')->name('halaman.pakai');
        Route::post  ('/halaman/{saran}/abaikan', 'abaikanSaran')->whereNumber('saran')->name('halaman.abaikan');
        // Sambungan Search Console lewat login Google (OAuth) — kunci JSON diblokir kebijakan org.
        Route::post  ('/google/klien',    'simpanKlien')->name('google.klien');
        Route::get   ('/google/sambung',  'sambung')->name('google.sambung');
        Route::get   ('/google/callback', 'callback')->name('google.callback');
        Route::post  ('/google/putus',    'putus')->name('google.putus');
    });

    // Kategori
    Route::get('/categories',            [\App\Http\Controllers\Store\StoreCategoryController::class, 'index'])->name('store.categories.index');
    Route::get('/categories/create',     [\App\Http\Controllers\Store\StoreCategoryController::class, 'create'])->name('store.categories.create');
    Route::post('/categories',           [\App\Http\Controllers\Store\StoreCategoryController::class, 'store'])->name('store.categories.store');
    Route::get('/categories/{id}/edit',  [\App\Http\Controllers\Store\StoreCategoryController::class, 'edit'])->name('store.categories.edit');
    Route::put('/categories/{id}',       [\App\Http\Controllers\Store\StoreCategoryController::class, 'update'])->name('store.categories.update');
    Route::delete('/categories/{id}',    [\App\Http\Controllers\Store\StoreCategoryController::class, 'destroy'])->name('store.categories.destroy');

    // Produk Store
    Route::get('/products',              [\App\Http\Controllers\Store\StoreProductController::class, 'index'])->name('store.products.index');
    Route::get('/products/create',       [\App\Http\Controllers\Store\StoreProductController::class, 'create'])->name('store.products.create');
    Route::post('/products',             [\App\Http\Controllers\Store\StoreProductController::class, 'store'])->name('store.products.store');
    Route::get('/products/{id}/edit',    [\App\Http\Controllers\Store\StoreProductController::class, 'edit'])->name('store.products.edit');
    Route::put('/products/{id}',         [\App\Http\Controllers\Store\StoreProductController::class, 'update'])->name('store.products.update');
    Route::delete('/products/{id}',      [\App\Http\Controllers\Store\StoreProductController::class, 'destroy'])->name('store.products.destroy');

    // Galeri media Produk Store (foto/video) — endpoint JSON, dikelola di halaman edit.
    Route::post('/products/{id}/media',                   [\App\Http\Controllers\Store\StoreProductMediaController::class, 'storeImages'])->name('store.products.media.store');
    Route::post('/products/{id}/media/video',             [\App\Http\Controllers\Store\StoreProductMediaController::class, 'storeVideo'])->name('store.products.media.video');
    Route::post('/products/{id}/media/youtube',           [\App\Http\Controllers\Store\StoreProductMediaController::class, 'storeYoutube'])->name('store.products.media.youtube');
    Route::put('/products/{id}/media/reorder',            [\App\Http\Controllers\Store\StoreProductMediaController::class, 'reorder'])->name('store.products.media.reorder');
    Route::put('/products/{id}/media/{mediaId}/primary',  [\App\Http\Controllers\Store\StoreProductMediaController::class, 'setPrimary'])->name('store.products.media.primary');
    Route::put('/products/{id}/media/{mediaId}/alt',      [\App\Http\Controllers\Store\StoreProductMediaController::class, 'updateAlt'])->name('store.products.media.alt');
    Route::put('/products/{id}/media/{mediaId}/caption',  [\App\Http\Controllers\Store\StoreProductMediaController::class, 'updateCaption'])->name('store.products.media.caption');
    Route::delete('/products/{id}/media/{mediaId}',       [\App\Http\Controllers\Store\StoreProductMediaController::class, 'destroy'])->name('store.products.media.destroy');

    // Blog/Artikel SEO
    Route::get('/articles',              [\App\Http\Controllers\Store\StoreArticleController::class, 'index'])->name('store.articles.index');
    Route::get('/articles/create',       [\App\Http\Controllers\Store\StoreArticleController::class, 'create'])->name('store.articles.create');
    Route::post('/articles',             [\App\Http\Controllers\Store\StoreArticleController::class, 'store'])->name('store.articles.store');
    Route::get('/articles/{id}/edit',    [\App\Http\Controllers\Store\StoreArticleController::class, 'edit'])->name('store.articles.edit');
    Route::put('/articles/{id}',         [\App\Http\Controllers\Store\StoreArticleController::class, 'update'])->name('store.articles.update');
    Route::delete('/articles/{id}',      [\App\Http\Controllers\Store\StoreArticleController::class, 'destroy'])->name('store.articles.destroy');
    Route::post('/articles/{id}/image',  [\App\Http\Controllers\Store\StoreArticleController::class, 'uploadImage'])->name('store.articles.image');

    // Tutorial pemasangan (tujuan QR pada stiker produk)
    Route::get('/tutorials',              [\App\Http\Controllers\Store\StoreTutorialController::class, 'index'])->name('store.tutorials.index');
    Route::get('/tutorials/create',       [\App\Http\Controllers\Store\StoreTutorialController::class, 'create'])->name('store.tutorials.create');
    Route::post('/tutorials',             [\App\Http\Controllers\Store\StoreTutorialController::class, 'store'])->name('store.tutorials.store');
    Route::get('/tutorials/{id}/edit',    [\App\Http\Controllers\Store\StoreTutorialController::class, 'edit'])->name('store.tutorials.edit');
    Route::get('/tutorials/{id}/qr',      [\App\Http\Controllers\Store\StoreTutorialController::class, 'qr'])->name('store.tutorials.qr');
    Route::put('/tutorials/{id}',         [\App\Http\Controllers\Store\StoreTutorialController::class, 'update'])->name('store.tutorials.update');
    Route::delete('/tutorials/{id}',      [\App\Http\Controllers\Store\StoreTutorialController::class, 'destroy'])->name('store.tutorials.destroy');
    Route::post('/tutorials/{id}/image',  [\App\Http\Controllers\Store\StoreTutorialController::class, 'uploadImage'])->name('store.tutorials.image');

    // Kategori artikel
    Route::get('/article-categories',              [\App\Http\Controllers\Store\StoreArticleCategoryController::class, 'index'])->name('store.article-categories.index');
    Route::get('/article-categories/create',       [\App\Http\Controllers\Store\StoreArticleCategoryController::class, 'create'])->name('store.article-categories.create');
    Route::post('/article-categories',             [\App\Http\Controllers\Store\StoreArticleCategoryController::class, 'store'])->name('store.article-categories.store');
    Route::get('/article-categories/{id}/edit',    [\App\Http\Controllers\Store\StoreArticleCategoryController::class, 'edit'])->name('store.article-categories.edit');
    Route::put('/article-categories/{id}',         [\App\Http\Controllers\Store\StoreArticleCategoryController::class, 'update'])->name('store.article-categories.update');
    Route::delete('/article-categories/{id}',      [\App\Http\Controllers\Store\StoreArticleCategoryController::class, 'destroy'])->name('store.article-categories.destroy');

    // Pembayaran Web (Transfer Bank + Kode Unik) — pantau & konfirmasi/batal manual
    Route::get('/web-payments',              [\App\Http\Controllers\Store\WebPaymentController::class, 'index'])->name('store.web-payments.index');
    Route::post('/web-payments/{id}/confirm',[\App\Http\Controllers\Store\WebPaymentController::class, 'confirm'])->name('store.web-payments.confirm');
    Route::post('/web-payments/{id}/cancel', [\App\Http\Controllers\Store\WebPaymentController::class, 'cancel'])->name('store.web-payments.cancel');
});

Route::prefix('erp/inventory')->group(function () {

    Route::get('/warehouses/areas', \App\Http\Controllers\Shipping\AreaSearchController::class)->name('inventory.warehouses.areas');
    Route::get('/warehouses', [WarehouseController::class, 'index'])->name('inventory.warehouses.index');
    Route::get('/warehouses/create', [WarehouseController::class, 'create'])->name('inventory.warehouses.create');
    Route::post('/warehouses', [WarehouseController::class, 'store'])->name('inventory.warehouses.store');
    Route::get('/warehouses/{id}', [WarehouseController::class, 'show'])->whereNumber('id')->name('inventory.warehouses.show');
    Route::get('/warehouses/{id}/edit', [WarehouseController::class, 'edit'])->name('inventory.warehouses.edit');
    Route::put('/warehouses/{id}', [WarehouseController::class, 'update'])->name('inventory.warehouses.update');
    Route::delete('/warehouses/{id}', [WarehouseController::class, 'destroy'])->name('inventory.warehouses.destroy');
    Route::post('/warehouses/{id}/archive', [WarehouseController::class, 'archive'])->name('inventory.warehouses.archive');
    Route::post('/warehouses/{id}/restore', [WarehouseController::class, 'restore'])->name('inventory.warehouses.restore');
    Route::get('/warehouses/{id}/ledger', [WarehouseController::class, 'ledger'])->name('inventory.warehouses.ledger');
    Route::get('/warehouse-stock', [WarehouseController::class, 'warehouseStock'])->name('inventory.warehouses.stock');

    Route::get('/products', [ProductController::class, 'index'])->name('inventory.products.index');
    Route::get('/products/create', [ProductController::class, 'create'])->name('inventory.products.create');
    Route::post('/products', [ProductController::class, 'store'])->name('inventory.products.store');
    Route::get('/products/bulk-import', [ProductController::class, 'bulkImport'])->name('inventory.products.bulk-import');
    Route::get('/products/bulk-import-template', [ProductController::class, 'bulkImportTemplate'])->name('inventory.products.bulk-import-template');
    Route::post('/products/bulk-import', [ProductController::class, 'bulkImportStore'])->name('inventory.products.bulk-import-store');
    Route::get('/products/export', [ProductController::class, 'export'])->name('inventory.products.export');
    Route::get('/products/{id}/edit', [ProductController::class, 'edit'])->name('inventory.products.edit');
    Route::post('/products/update-price', [ProductController::class, 'updatePrice'])->name('products.updatePrice');
    Route::post('/products/update-sellable', [ProductController::class, 'updateSellable'])->name('products.updateSellable');
    Route::post('/products/update-jubelio', [ProductController::class, 'updateSyncJubelio'])->name('products.updateSyncJubelio');
    Route::post('/products/update-made-to-order', [ProductController::class, 'updateMadeToOrder'])->name('products.updateMadeToOrder');
    Route::delete('/products/{id}', [ProductController::class, 'destroy'])->name('inventory.products.destroy');
    Route::post('/products/{id}/archive', [ProductController::class, 'archive'])->name('inventory.products.archive');
    Route::get('/products/{product}/ledger', [StockLedgerController::class, 'index'])->name('inventory.products.ledger');
    Route::post('/products/{product}/restore', [ProductController::class, 'restore'])->name('inventory.products.restore');
    Route::post('/products/{product}/update-info', [ProductController::class, 'updateInfo'])->name('inventory.products.update-info');
    Route::get('/products/{product}/setup', [ProductController::class, 'setup'])->name('inventory.products.setup');

    // Type-specific setup routes
    Route::get('/products/{product}/setup-ready', [ProductController::class, 'setupReady'])->name('inventory.products.setup.ready');
    Route::get('/products/{product}/setup-preorder', [ProductController::class, 'setupPreorder'])->name('inventory.products.setup.preorder');
    Route::get('/products/{product}/setup-bundle', [ProductController::class, 'setupBundle'])->name('inventory.products.setup.bundle');
    Route::get('/products/{product}/setup-service', [ProductController::class, 'setupService'])->name('inventory.products.setup.service');
    Route::get('/products/{product}/setup-non-stock', [ProductController::class, 'setupNonStock'])->name('inventory.products.setup.non-stock');

    Route::post('/products/{product}/units', [ProductController::class, 'storeUnits'])->name('inventory.products.units.store');
    Route::post('/products/{product}/price', [ProductController::class, 'storePrice'])->name('inventory.products.price.store');
    Route::post('/products/{product}/cost', [ProductController::class, 'saveCost'])->name('inventory.products.cost.store');
    Route::post('/products/{product}/preorder-config', [ProductController::class, 'savePreorderConfig'])->name('inventory.products.preorder-config');
    Route::post('/products/{product}/finish', [ProductController::class, 'finishSetup'])->name('inventory.products.finish');

    Route::get(
        '/products/{id}/components',
        [ProductBundleController::class, 'index']
    );
    Route::post(
        '/products/{id}/components',
        [ProductBundleController::class, 'store']
    );
    Route::post('/products/{product}/bundle', [ProductController::class, 'saveBundle'])->name('inventory.products.bundle.save');
    Route::post('/products/{product}/service-config', [ProductController::class, 'saveServiceConfig'])->name('inventory.products.service-config');
    Route::post('/products/{product}/non-stock-config', [ProductController::class, 'saveNonStockConfig'])->name('inventory.products.non-stock-config');

    Route::get(
        '/products/{id}/preorder',
        [PreorderController::class, 'edit']
    );
    Route::post(
        '/products/{id}/preorder',
        [PreorderController::class, 'update']
    );
    Route::get(
        '/products/{product}/units',
        [ProductController::class, 'units']
    );



    Route::get('/stocks', [StockController::class, 'index'])->name('inventory.stocks.index');
    Route::get('/stocks/{product}/orders',    [StockController::class, 'orders'])->name('inventory.stocks.api.orders');
    Route::get('/stocks/{product}/shipments', [StockController::class, 'shipments'])->name('inventory.stocks.api.shipments');
    Route::patch('/products/{id}/min-stock', [\App\Http\Controllers\Inventory\ProductMinStockController::class, 'update'])->name('inventory.products.minstock');
    Route::get('/product-stock-adjustment', [StockController::class, 'getStock'])->name('inventory.product-stock');
    // Dipakai HANYA oleh halaman Transfer Stok (create/edit) utk cek stok gudang asal.
    // Namanya harus di bawah `inventory.transfers.*` supaya EnsureMenuAccess mengizinkan
    // pemegang menu Transfer Stok (mis. divisi Packing) — sebelumnya bernama 'product-stock'
    // yang terpetakan ke menu 'inventory.warehouses' sehingga kena 403 & stok kebaca 0.
    Route::get('/product-stock/{product}/{warehouse}', [InventoryTransferController::class, 'productStock'])->name('inventory.transfers.product-stock');

    Route::prefix('transfers')->name('inventory.transfers.')->group(function () {
        Route::get('/', [InventoryTransferController::class, 'index'])->name('index');
        Route::get('/create', [InventoryTransferController::class, 'create'])->name('create');
        Route::post('/', [InventoryTransferController::class, 'store'])->name('store');
        Route::get('/{id}/edit', [InventoryTransferController::class, 'edit'])->name('edit');
        Route::get('/{id}', [InventoryTransferController::class, 'show'])->name('show');
        Route::put('/{id}', [InventoryTransferController::class, 'update'])->name('update');
        Route::delete('/{id}', [InventoryTransferController::class, 'destroy'])->name('destroy');
        Route::post('/{id}/post', [InventoryTransferController::class, 'post'])->name('post');
        Route::post('/{id}/void', [InventoryTransferController::class, 'void'])->name('void');
    });

    Route::get('/adjustments', [InventoryAdjustmentController::class, 'index'])
        ->name('inventory.adjustments.index');
    Route::get('/adjustments/create', [InventoryAdjustmentController::class, 'create'])
        ->name('inventory.adjustments.create');
    Route::post('/adjustments', [InventoryAdjustmentController::class, 'store'])
        ->name('inventory.adjustments.store');
    Route::post('/adjustments/{id}/post', [InventoryAdjustmentController::class, 'post'])
        ->name('inventory.adjustments.post');
    Route::post('/adjustments/{id}/void', [InventoryAdjustmentController::class, 'void'])
        ->name('inventory.adjustments.void');
    Route::get('/adjustments/{id}/edit', [InventoryAdjustmentController::class, 'edit'])
        ->name('inventory.adjustments.edit');
    Route::put('/adjustments/{id}', [InventoryAdjustmentController::class, 'update'])
        ->name('inventory.adjustments.update');
    Route::delete('/adjustments/{id}', [InventoryAdjustmentController::class, 'destroy'])
        ->name('inventory.adjustments.destroy');

    Route::get('/reports/valuation', [\App\Http\Controllers\Inventory\InventoryReportController::class, 'valuation'])
        ->name('inventory.reports.valuation');
    Route::get('/reports/stock-card/{productId}', [\App\Http\Controllers\Inventory\InventoryReportController::class, 'stockCard'])
        ->name('inventory.reports.stock-card');

    // Arus Barang & HPP — memperlihatkan jeda antara barang keluar gudang (Surat Jalan)
    // dan saat harga pokoknya masuk buku besar (faktur).
    Route::get('/reports/flow', [\App\Http\Controllers\Inventory\InventoryFlowReportController::class, 'index'])
        ->name('inventory.reports.flow');

    Route::post('/products/{id}/opening-balance', [\App\Http\Controllers\Inventory\ProductController::class, 'postOpeningBalance'])
        ->name('products.opening.post');
});

// use App\Http\Controllers\Sales\QuotationController; // Moved to top
use App\Http\Controllers\Integration\MarketplaceController;

Route::prefix('erp/integrations')->group(function () {
    Route::get('/marketplace', [MarketplaceController::class, 'index'])
        ->name('integrations.marketplace.index');

    Route::get('/marketplace/create', [MarketplaceController::class, 'create'])
        ->name('integrations.marketplace.create');

    Route::post('/marketplace', [MarketplaceController::class, 'store'])
        ->name('integrations.marketplace.store');

    Route::get('/marketplace/{id}/edit', [MarketplaceController::class, 'edit'])
        ->name('integrations.marketplace.edit');

    Route::post('/marketplace/{id}', [MarketplaceController::class, 'update'])
        ->name('integrations.marketplace.update');
});

Route::prefix('erp/sales')->name('sales.')->group(function () {

    // Cek Ongkir (standalone)
    Route::get('/cek-ongkir', [\App\Http\Controllers\Sales\CekOngkirController::class, 'index'])->name('cek-ongkir');
    Route::get('/cek-ongkir/areas', \App\Http\Controllers\Shipping\AreaSearchController::class)->name('cek-ongkir.areas');
    Route::get('/cek-ongkir/resolve', \App\Http\Controllers\Shipping\ReverseGeocodeController::class)->name('cek-ongkir.resolve');
    Route::post('/cek-ongkir', [\App\Http\Controllers\Sales\CekOngkirController::class, 'check'])->name('cek-ongkir.check');

    // Promosi (CRUD + resolve AJAX untuk Kasir/form). resolve harus sebelum resource/{id}.
    Route::get('/promosi/resolve', [\App\Http\Controllers\Sales\PromosiController::class, 'resolveApi'])->name('promosi.resolve');
    Route::resource('promosi', \App\Http\Controllers\Sales\PromosiController::class)->parameters(['promosi' => 'promosi'])->except(['show']);

    // Cetak gabungan (harus sebelum resource/{id} agar tidak tertangkap wildcard)
    Route::get('/orders/print-bulk', [SalesOrderController::class, 'printBulk'])->name('orders.print-bulk');
    Route::get('/deliveries/print-bulk', [SalesDeliveryController::class, 'printBulk'])->name('deliveries.print-bulk');
    Route::get('/deliveries/print-resi-bulk', [SalesDeliveryController::class, 'printResiBulk'])->name('deliveries.print-resi-bulk');
    Route::get('/deliveries/print-label-bulk', [SalesDeliveryController::class, 'printLabelBulk'])->name('deliveries.print-label-bulk');

    Route::resource('orders', SalesOrderController::class);
    Route::get('/orders/from-quotation/{quotation}', [SalesOrderController::class, 'createFromQuotation'])->name('orders.createFromQuotation');
    Route::post('/orders/{id}/confirm', [SalesOrderController::class, 'confirm'])->name('orders.confirm');
    Route::post('/orders/{id}/post', [SalesOrderController::class, 'confirm'])->name('orders.post');
    Route::post('/orders/{id}/pickup', [SalesOrderController::class, 'pickup'])->name('orders.pickup');
    // Antar ke halaman lacak milik pembeli (etalase). Token dibuat saat diklik.
    Route::get('/orders/{id}/lacak', [SalesOrderController::class, 'publicTracking'])->name('orders.public-tracking');
    Route::post('/orders/{id}/pickup-date', [SalesOrderController::class, 'updatePickupDate'])->name('orders.pickup-date');
    Route::post('/orders/{id}/update-shipping', [SalesOrderController::class, 'updateShipping'])->name('orders.update-shipping');
    Route::delete('/orders/{id}/hitungan-custom/{calc}', [SalesOrderController::class, 'destroyCustomCalc'])->whereNumber(['id', 'calc'])->name('orders.custom-calc.destroy');
    Route::post('/orders/{id}/void', [SalesOrderController::class, 'void'])->name('orders.void');
    Route::get('/orders/{id}/ganti', [SalesOrderController::class, 'replaceForm'])->name('orders.replace');
    Route::get('/orders/{id}/print', [SalesOrderController::class, 'print'])->name('orders.print');
    Route::get('/orders/{id}/label', [SalesOrderController::class, 'printLabel'])->name('orders.label');
    Route::get('/orders/{id}/pdf', [SalesOrderController::class, 'downloadPdf'])->name('orders.pdf');
    Route::post('/orders/{id}/cancel', [SalesOrderController::class, 'destroy'])->name('orders.cancel');

    Route::resource('quotations', QuotationController::class);
    Route::post('/quotations/{id}/convert', [QuotationController::class, 'convertToSO'])->name('quotations.convert');
    Route::post('/quotations/{id}/cancel', [QuotationController::class, 'cancel'])->name('quotations.cancel');
    Route::get('/quotations/{id}/print', [QuotationController::class, 'print'])->name('quotations.print');
    Route::get('/quotations/{id}/pdf', [QuotationController::class, 'downloadPdf'])->name('quotations.pdf');
    Route::get('/api/quotation/{id}', [QuotationController::class, 'apiShow'])->name('quotations.apiShow');

    Route::get('deliveries', [SalesDeliveryController::class, 'index'])->name('deliveries.index');
    Route::get('deliveries/create', [SalesDeliveryController::class, 'create'])->name('deliveries.create');
    Route::get('deliveries/create/{soId}', [SalesDeliveryController::class, 'create'])->name('deliveries.createFromSO');
    Route::post('deliveries', [SalesDeliveryController::class, 'store'])->name('deliveries.store');
    Route::get('deliveries/{delivery}', [SalesDeliveryController::class, 'show'])->name('deliveries.show');
    Route::get('deliveries/{delivery}/edit', [SalesDeliveryController::class, 'edit'])->name('deliveries.edit');
    Route::put('deliveries/{delivery}', [SalesDeliveryController::class, 'update'])->name('deliveries.update');
    Route::delete('deliveries/{delivery}', [SalesDeliveryController::class, 'destroy'])->name('deliveries.destroy');
    Route::post('deliveries/{delivery}/post', [SalesDeliveryController::class, 'post'])->name('deliveries.post');
    Route::get('deliveries/{id}/ship-info', [SalesDeliveryController::class, 'shipInfo'])->name('deliveries.ship-info');
    Route::post('deliveries/{id}/book', [SalesDeliveryController::class, 'bookShipment'])->name('deliveries.book');
    Route::get('deliveries/{id}/resi', [SalesDeliveryController::class, 'printResi'])->name('deliveries.resi');
    Route::get('deliveries/{id}/label', [SalesDeliveryController::class, 'printLabel'])->name('deliveries.label');
    Route::post('deliveries/{delivery}/void', [SalesDeliveryController::class, 'void'])->name('deliveries.void');
    Route::get('deliveries/{delivery}/print', [SalesDeliveryController::class, 'print'])->name('deliveries.print');
    Route::get('deliveries/{delivery}/pdf', [SalesDeliveryController::class, 'downloadPdf'])->name('deliveries.pdf');

    Route::get(
        '/invoices',
        [\App\Http\Controllers\DebugInvoiceController::class, 'index']
    )->name('invoices.index');

    Route::get(
        '/invoices/excel-import',
        [\App\Http\Controllers\DebugInvoiceController::class, 'excelImportForm']
    )->name('invoices.excel-import.form');

    Route::post(
        '/invoices/excel-import',
        [\App\Http\Controllers\DebugInvoiceController::class, 'excelImport']
    )->name('invoices.excel-import.store');

    Route::get(
        '/invoices/print-bulk',
        [\App\Http\Controllers\DebugInvoiceController::class, 'printBulk']
    )->name('invoices.print-bulk');

    Route::get(
        '/invoices/{id}',
        [\App\Http\Controllers\DebugInvoiceController::class, 'show']
    )->whereNumber('id')->name('invoices.show');

    Route::get(
        '/invoices/create',
        [\App\Http\Controllers\DebugInvoiceController::class, 'create']
    )->name('invoices.create');

    Route::get(
        '/invoices/create/{soId}',
        [\App\Http\Controllers\DebugInvoiceController::class, 'createFromSO']
    )->name('invoices.create.from.so');

    Route::post(
        '/invoices/store',
        [\App\Http\Controllers\DebugInvoiceController::class, 'store']
    )->name('invoices.store');

    Route::get(
        '/invoices/{id}/print',
        [\App\Http\Controllers\DebugInvoiceController::class, 'print']
    )->name('invoices.print');

    Route::get(
        '/invoices/{id}/pdf',
        [\App\Http\Controllers\DebugInvoiceController::class, 'downloadPdf']
    )->name('invoices.pdf');

    Route::post(
        '/invoices/{id}/post',
        [\App\Http\Controllers\DebugInvoiceController::class, 'post']
    )->name('invoices.post');

    Route::post(
        '/invoices/{id}/cancel',
        [\App\Http\Controllers\DebugInvoiceController::class, 'cancel']
    )->name('invoices.cancel');

    Route::post(
        '/invoices/{id}/void',
        [\App\Http\Controllers\DebugInvoiceController::class, 'void']
    )->name('invoices.void');

    Route::delete(
        '/invoices/{id}',
        [\App\Http\Controllers\DebugInvoiceController::class, 'destroy']
    )->name('invoices.destroy');

    Route::get(
        '/invoices/{id}/edit',
        [\App\Http\Controllers\DebugInvoiceController::class, 'edit']
    )->name('invoices.edit');

    Route::put(
        '/invoices/{id}',
        [\App\Http\Controllers\DebugInvoiceController::class, 'update']
    )->whereNumber('id')->name('invoices.update');

    // BILLING
    Route::get('/billing', [\App\Modules\Sales\Controllers\BillingController::class, 'index'])->name('billing.index');
    Route::get('/billing/create', [\App\Modules\Sales\Controllers\BillingController::class, 'create'])->name('billing.create');
    Route::get('/billing/{id}', [\App\Modules\Sales\Controllers\BillingController::class, 'show'])->name('billing.show');
    Route::get('/billing/{id}/edit', [\App\Modules\Sales\Controllers\BillingController::class, 'edit'])->name('billing.edit');
    Route::put('/billing/{id}', [\App\Modules\Sales\Controllers\BillingController::class, 'update'])->name('billing.update');
    Route::post('/billing/store', [\App\Modules\Sales\Controllers\BillingController::class, 'store'])->name('billing.store');
    Route::delete('/billing/{id}', [\App\Modules\Sales\Controllers\BillingController::class, 'destroy'])->name('billing.destroy');
    Route::post('/billing/{id}/void', [\App\Modules\Sales\Controllers\BillingController::class, 'void'])->name('billing.void');
    Route::get('/ajax/billing-open-documents/{customerId}', [\App\Modules\Sales\Controllers\BillingController::class, 'getOpenDocuments'])->name('ajax.billing_open_documents');

    // PAYMENT
    Route::get('/payment', [\App\Modules\Sales\Controllers\PaymentController::class, 'index'])->name('payment.index');
    Route::get('/payment/create', [\App\Modules\Sales\Controllers\PaymentController::class, 'create'])->name('payment.create');
    Route::post('/payment/store', [\App\Modules\Sales\Controllers\PaymentController::class, 'store'])->name('payment.store');
    Route::get('/payment/{id}', [\App\Modules\Sales\Controllers\PaymentController::class, 'show'])->whereNumber('id')->name('payment.show');
    Route::delete('/payment/{id}', [\App\Modules\Sales\Controllers\PaymentController::class, 'destroy'])->whereNumber('id')->name('payment.destroy');
    Route::post('/payment/{id}/post', [\App\Modules\Sales\Controllers\PaymentController::class, 'post'])->whereNumber('id')->name('payment.post');
    Route::post('/payment/{id}/void', [\App\Modules\Sales\Controllers\PaymentController::class, 'void'])->whereNumber('id')->name('payment.void');
    Route::get('/payment/{id}/print', [\App\Modules\Sales\Controllers\PaymentController::class, 'print'])->whereNumber('id')->name('payment.print');
    Route::get('/payment/{id}/pdf', [\App\Modules\Sales\Controllers\PaymentController::class, 'downloadPdf'])->whereNumber('id')->name('payment.pdf');
    Route::get('/ajax/customer-summary/{id}', [\App\Modules\Sales\Controllers\PaymentController::class, 'getCustomerSummary'])->name('ajax.customer_summary');
    Route::get('/ajax/customer-open-items/{id}', [\App\Modules\Sales\Controllers\PaymentController::class, 'getOpenItems'])->name('ajax.customer_open_items');
    Route::get('/ajax/search-customers', [\App\Modules\Sales\Controllers\PaymentController::class, 'searchCustomers'])->name('ajax.search_customers');
    Route::get('/ajax/calculate-fee', [\App\Modules\Sales\Controllers\PaymentController::class, 'calculateFee'])->name('ajax.calculate_fee');
    Route::get('/ajax/check-fee', [\App\Modules\Sales\Controllers\PaymentController::class, 'checkFee'])->name('ajax.check_fee');

    // MIDTRANS — admin actions (di dalam prefix erp/sales, masih ter-auth)
    Route::get('/payment/invoice/{invoice}/midtrans-link', [\App\Modules\Payment\Controllers\MidtransAdminController::class, 'generateLink'])
        ->whereNumber('invoice')->name('midtrans.admin.link');
    Route::get('/payment/sales-order/{so}/midtrans-link', [\App\Modules\Payment\Controllers\MidtransAdminController::class, 'generateSoLink'])
        ->whereNumber('so')->name('midtrans.admin.so-link');
    Route::get('/payment/invoice/{invoice}/midtrans-qris', [\App\Modules\Payment\Controllers\MidtransAdminController::class, 'showQris'])
        ->whereNumber('invoice')->name('midtrans.admin.qris');
    Route::get('/payment/sales-order/{so}/midtrans-qris', [\App\Modules\Payment\Controllers\MidtransAdminController::class, 'showSoQris'])
        ->whereNumber('so')->name('midtrans.admin.so-qris');
    Route::get('/payment/midtrans/{trx}/status', [\App\Modules\Payment\Controllers\MidtransAdminController::class, 'pollStatus'])
        ->whereNumber('trx')->name('midtrans.admin.status');

    // KREDIT PELANGGAN — saldo yang diberikan tanpa uang bergerak (tukar barang, koreksi,
    // kasus lama yang fakturnya tak ada di ERP). Saldonya dipakai saat membayar faktur.
    Route::get ('/kredit-pelanggan',            [\App\Modules\Sales\Controllers\CustomerCreditController::class, 'index'])->name('kredit.index');
    Route::get ('/kredit-pelanggan/create',     [\App\Modules\Sales\Controllers\CustomerCreditController::class, 'create'])->name('kredit.create');
    Route::post('/kredit-pelanggan',            [\App\Modules\Sales\Controllers\CustomerCreditController::class, 'store'])->name('kredit.store');
    Route::post('/kredit-pelanggan/{id}/void',  [\App\Modules\Sales\Controllers\CustomerCreditController::class, 'void'])->whereNumber('id')->name('kredit.void');

    // MITRA DROPSHIP — toko partner yang pesanannya diproduksi & dikirim Noud (lewat Jubelio),
    // ditagih ke partner dengan harga beli saat pesanan selesai.
    Route::get ('/mitra',                         [\App\Modules\Sales\Controllers\MitraDropshipController::class, 'index'])->name('mitra.index');
    Route::get ('/mitra/create',                  [\App\Modules\Sales\Controllers\MitraDropshipController::class, 'create'])->name('mitra.create');
    Route::post('/mitra',                         [\App\Modules\Sales\Controllers\MitraDropshipController::class, 'store'])->name('mitra.store');
    Route::get ('/mitra/{id}',                    [\App\Modules\Sales\Controllers\MitraDropshipController::class, 'show'])->whereNumber('id')->name('mitra.show');
    Route::get ('/mitra/{id}/edit',               [\App\Modules\Sales\Controllers\MitraDropshipController::class, 'edit'])->whereNumber('id')->name('mitra.edit');
    Route::put ('/mitra/{id}',                    [\App\Modules\Sales\Controllers\MitraDropshipController::class, 'update'])->whereNumber('id')->name('mitra.update');
    Route::get ('/mitra/{id}/harga',              [\App\Modules\Sales\Controllers\MitraDropshipController::class, 'harga'])->whereNumber('id')->name('mitra.harga');
    Route::post('/mitra/{id}/harga',              [\App\Modules\Sales\Controllers\MitraDropshipController::class, 'simpanHarga'])->whereNumber('id')->name('mitra.harga.simpan');
    Route::post('/mitra/{id}/tagihkan-tertunda',  [\App\Modules\Sales\Controllers\MitraDropshipController::class, 'tagihkanTertunda'])->whereNumber('id')->name('mitra.tagihkan-tertunda');
    Route::post('/mitra/{id}/akun',               [\App\Modules\Sales\Controllers\MitraDropshipController::class, 'simpanAkun'])->whereNumber('id')->name('mitra.akun');
    Route::post('/mitra/{id}/akun/{userId}/aktif', [\App\Modules\Sales\Controllers\MitraDropshipController::class, 'aktifAkun'])->whereNumber(['id', 'userId'])->name('mitra.akun.aktif');
    Route::post('/mitra/{id}/selesaikan/{linkId}', [\App\Modules\Sales\Controllers\MitraDropshipController::class, 'selesaikan'])->whereNumber(['id', 'linkId'])->name('mitra.selesaikan');
    Route::post('/mitra/{id}/setoran/{setoranId}/terima', [\App\Modules\Sales\Controllers\MitraDropshipController::class, 'terimaSetoran'])->whereNumber(['id', 'setoranId'])->name('mitra.setoran.terima');
    Route::post('/mitra/{id}/setoran/{setoranId}/tolak',  [\App\Modules\Sales\Controllers\MitraDropshipController::class, 'tolakSetoran'])->whereNumber(['id', 'setoranId'])->name('mitra.setoran.tolak');
    Route::get ('/mitra/{id}/setoran/{setoranId}/bukti',  [\App\Modules\Sales\Controllers\MitraDropshipController::class, 'buktiSetoran'])->whereNumber(['id', 'setoranId'])->name('mitra.setoran.bukti');
    Route::post('/mitra/{id}/pinjaman',           [\App\Modules\Sales\Controllers\MitraDropshipController::class, 'cairkanPinjaman'])->whereNumber('id')->name('mitra.pinjaman');
    Route::get ('/mitra/{id}/pinjaman/{mutasiId}/bukti', [\App\Modules\Sales\Controllers\MitraDropshipController::class, 'buktiPinjaman'])->whereNumber(['id', 'mutasiId'])->name('mitra.pinjaman.bukti');

    // RETUR UANG
    Route::get('/returns', [\App\Modules\Sales\Controllers\SalesReturnController::class, 'index'])->name('returns.index');
    Route::get('/returns/create', [\App\Modules\Sales\Controllers\SalesReturnController::class, 'create'])->name('returns.create');
    Route::post('/returns', [\App\Modules\Sales\Controllers\SalesReturnController::class, 'store'])->name('returns.store');
    Route::get('/returns/{id}', [\App\Modules\Sales\Controllers\SalesReturnController::class, 'show'])->name('returns.show');
    Route::get('/returns/{id}/edit', [\App\Modules\Sales\Controllers\SalesReturnController::class, 'edit'])->name('returns.edit');
    Route::delete('/returns/{id}', [\App\Modules\Sales\Controllers\SalesReturnController::class, 'destroy'])->name('returns.destroy');
    Route::post('/returns/{id}/post', [\App\Modules\Sales\Controllers\SalesReturnController::class, 'post'])->name('returns.post');
    Route::post('/returns/{id}/pindah-faktur', [\App\Modules\Sales\Controllers\SalesReturnController::class, 'pindahKeFaktur'])->name('returns.pindah-faktur');
    Route::post('/returns/{id}/void', [\App\Modules\Sales\Controllers\SalesReturnController::class, 'void'])->name('returns.void');
    Route::post('/returns/{id}/batal', [\App\Modules\Sales\Controllers\SalesReturnController::class, 'batal'])->name('returns.batal');
    Route::post('/returns/{id}/penyebab', [\App\Modules\Sales\Controllers\SalesReturnController::class, 'simpanPenyebab'])->whereNumber('id')->name('returns.penyebab');
    Route::get('/returns/{id}/print', [\App\Modules\Sales\Controllers\SalesReturnController::class, 'print'])->name('returns.print');
    Route::get('/ajax/returns/invoices', [\App\Modules\Sales\Controllers\SalesReturnController::class, 'getInvoices'])->name('ajax.returns.invoices');
    Route::get('/ajax/returns/orders', [\App\Modules\Sales\Controllers\SalesReturnController::class, 'getSalesOrders'])->name('ajax.returns.orders');
    Route::get('/ajax/returns/customer-balance', [\App\Modules\Sales\Controllers\SalesReturnController::class, 'getCustomerBalance'])->name('ajax.returns.customer_balance');
    Route::post('/ajax/returns/jurnal-bawaan', [\App\Modules\Sales\Controllers\SalesReturnController::class, 'jurnalBawaan'])->name('ajax.returns.jurnal_bawaan');

    // GARANSI
    Route::get('/warranty', [\App\Modules\Sales\Controllers\WarrantyOrderController::class, 'index'])->name('warranty.index');
    Route::get('/warranty/create', [\App\Modules\Sales\Controllers\WarrantyOrderController::class, 'create'])->name('warranty.create');
    Route::post('/warranty', [\App\Modules\Sales\Controllers\WarrantyOrderController::class, 'store'])->name('warranty.store');
    Route::get('/warranty/{id}', [\App\Modules\Sales\Controllers\WarrantyOrderController::class, 'show'])->name('warranty.show');
    Route::get('/warranty/{id}/edit', [\App\Modules\Sales\Controllers\WarrantyOrderController::class, 'edit'])->name('warranty.edit');
    Route::put('/warranty/{id}', [\App\Modules\Sales\Controllers\WarrantyOrderController::class, 'update'])->name('warranty.update');
    Route::delete('/warranty/{id}', [\App\Modules\Sales\Controllers\WarrantyOrderController::class, 'destroy'])->name('warranty.destroy');
    Route::post('/warranty/{id}/receive', [\App\Modules\Sales\Controllers\WarrantyOrderController::class, 'receive'])->name('warranty.receive');
    Route::post('/warranty/{id}/mark-repaired', [\App\Modules\Sales\Controllers\WarrantyOrderController::class, 'markRepaired'])->name('warranty.mark-repaired');
    Route::post('/warranty/{id}/delivery', [\App\Modules\Sales\Controllers\WarrantyOrderController::class, 'createDelivery'])->name('warranty.delivery.create');
    Route::post('/warranty/{id}/delivery/{deliveryId}/post', [\App\Modules\Sales\Controllers\WarrantyOrderController::class, 'postDelivery'])->name('warranty.delivery.post');
    Route::post('/warranty/{id}/void', [\App\Modules\Sales\Controllers\WarrantyOrderController::class, 'void'])->name('warranty.void');
    Route::get('/ajax/warranty/invoices', [\App\Modules\Sales\Controllers\WarrantyOrderController::class, 'getInvoices'])->name('ajax.warranty.invoices');
    Route::get('/ajax/warranty/orders', [\App\Modules\Sales\Controllers\WarrantyOrderController::class, 'getSalesOrders'])->name('ajax.warranty.orders');

    // ── Update Notes (works on any status) ──────────────────────────────
    Route::post('/orders/{id}/update-notes', [SalesOrderController::class, 'updateNotes'])->name('orders.update-notes');
    Route::post('/orders/{id}/keep-stock', [SalesOrderController::class, 'updateBackorder'])->name('orders.keep-stock');
    Route::post('/orders/{id}/tempo',      [SalesOrderController::class, 'updateTempo'])->name('orders.tempo');
    Route::post('/orders/{id}/desain-gambar', [SalesOrderController::class, 'updateDesainGambar'])->name('orders.desain-gambar');
    Route::post('/orders/{id}/biaya-marketplace', [SalesOrderController::class, 'ambilBiayaMarketplace'])->name('orders.biaya-marketplace');
    Route::post('/quotations/{id}/update-notes', [QuotationController::class, 'updateNotes'])->name('quotations.update-notes');
    Route::post('/invoices/{id}/update-notes', [\App\Http\Controllers\DebugInvoiceController::class, 'updateNotes'])->name('invoices.update-notes');

    // ── Laporan Penjualan ─────────────────────────────────────────────────
    Route::get('/reports/product-sales', [\App\Http\Controllers\Sales\SalesReportController::class, 'productSales'])->name('reports.product-sales');
    Route::get('/reports/manual-sales', [\App\Http\Controllers\Sales\ProductSalesManualController::class, 'index'])->name('reports.manual-sales');
    Route::post('/reports/manual-sales', [\App\Http\Controllers\Sales\ProductSalesManualController::class, 'store'])->name('reports.manual-sales.store');
    Route::get('/reports/manual-sales/template', [\App\Http\Controllers\Sales\ProductSalesManualController::class, 'importTemplate'])->name('reports.manual-sales.template');
    Route::post('/reports/manual-sales/import', [\App\Http\Controllers\Sales\ProductSalesManualController::class, 'import'])->name('reports.manual-sales.import');
    Route::delete('/reports/manual-sales/{id}', [\App\Http\Controllers\Sales\ProductSalesManualController::class, 'destroy'])->name('reports.manual-sales.destroy');
});

// ═══════════════════════════════════════════════════════════════
// POS MODULE — Pemrosesan Pesanan (fulfillment dashboard tim packing)
// ═══════════════════════════════════════════════════════════════

// Service worker notifikasi ERP — dilayani via route (bukan file fisik) agar scope /erp/.
// Closure tanpa nama → lolos EnsureMenuAccess untuk user yang sudah login (lihat middleware).
Route::get('erp/sw.js', function () {
    return response(file_get_contents(resource_path('pwa/erp-sw.js')), 200, [
        'Content-Type'           => 'application/javascript; charset=utf-8',
        'Service-Worker-Allowed' => '/erp/',
        'Cache-Control'          => 'no-cache, must-revalidate',
    ]);
});

/*
 | Web Push ERP — langganan notifikasi milik SENDIRI.
 |
 | Dipindah keluar dari prefix `erp/pos` (11 Sep 2026) karena fiturnya sudah
 | bukan milik POS: notifikasi chat CRM memakai langganan yang sama. Selama ia
 | duduk di bawah `pos.api.*`, EnsureMenuAccess hanya meloloskan staf yang punya
 | akses menu POS — artinya agen CRM berperan `user` TIDAK PERNAH bisa
 | menyalakan notifikasinya, dan gejalanya cuma tombol yang diam.
 |
 | Rutenya dilewati EnsureMenuAccess (lihat middleware): ini bukan menu, dan
 | tiap pengguna ERP berhak mengurus langganannya sendiri.
 */
Route::prefix('erp/push')->name('push.')->group(function () {
    Route::post('/subscribe',   [\App\Http\Controllers\Pos\PushSubscriptionController::class, 'store'])->name('subscribe');
    Route::post('/unsubscribe', [\App\Http\Controllers\Pos\PushSubscriptionController::class, 'destroy'])->name('unsubscribe');
    Route::post('/test',        [\App\Http\Controllers\Pos\PushSubscriptionController::class, 'test'])->name('test');
});

/*
 | Lonceng notifikasi ERP. Sama seperti langganan push di atas: bukan menu, dan
 | isinya milik penggunanya sendiri — jadi dilewati pemeriksaan MENU di
 | EnsureMenuAccess (tetap wajib login). Kalau ia diikat ke satu menu, orang
 | yang menunya sedikit tidak akan pernah bisa membaca notifikasinya sendiri.
 */
Route::prefix('erp/notifikasi')->name('notifikasi.')->group(function () {
    Route::get ('/',                     [\App\Http\Controllers\NotifikasiErpController::class, 'index'])->name('index');
    Route::post('/baca-semua',           [\App\Http\Controllers\NotifikasiErpController::class, 'bacaSemua'])->name('baca-semua');
    Route::post('/{notifikasi}/baca',    [\App\Http\Controllers\NotifikasiErpController::class, 'baca'])->name('baca');
});

Route::prefix('erp/pos')->name('pos.')->group(function () {

    // Kasir POS — buat transaksi langsung (Invoice + Bayar, tanpa SO)
    Route::get('/kasir',          [\App\Modules\POS\Controllers\PosOrderController::class, 'kasir'])->name('kasir');
    Route::get('/kasir/search',   [\App\Modules\POS\Controllers\PosOrderController::class, 'search'])->name('kasir.search');
    Route::post('/kasir/checkout', [\App\Modules\POS\Controllers\PosOrderController::class, 'checkout'])->name('kasir.checkout');
    // Sembunyikan/tampilkan produk di layar Kasir (izin `pos.kasir-atur-produk`).
    Route::post('/kasir/produk/{product}/tampil', [\App\Modules\POS\Controllers\PosOrderController::class, 'aturTampil'])->name('atur-produk-kasir');
    // Batalkan transaksi QRIS yang belum dibayar (void invoice + SJ + balik stok) → boleh transaksi baru.
    Route::post('/kasir/void-pending', [\App\Modules\POS\Controllers\PosOrderController::class, 'voidPending'])->name('kasir.void-pending');
    // Resolve promo untuk Kasir (akses lewat menu pos, supaya kasir non-admin tetap bisa).
    Route::get('/kasir/promo-resolve', [\App\Http\Controllers\Sales\PromosiController::class, 'resolveApi'])->name('kasir.promo-resolve');

    // Meja Packing (29 Nov 2026) — scan resi sebelum packing: data penilaian + penanda Video Packing.
    Route::get ('/fulfillment/meja-packing',          [\App\Modules\POS\Controllers\MejaPackingController::class, 'index'])->name('fulfillment.meja-packing');
    Route::get ('/fulfillment/meja-packing/keadaan',  [\App\Modules\POS\Controllers\MejaPackingController::class, 'keadaan'])->name('fulfillment.meja-packing.keadaan');
    Route::post('/fulfillment/meja-packing/scan',     [\App\Modules\POS\Controllers\MejaPackingController::class, 'scan'])->name('fulfillment.meja-packing.scan');
    Route::post('/fulfillment/meja-packing/selesai',  [\App\Modules\POS\Controllers\MejaPackingController::class, 'selesai'])->name('fulfillment.meja-packing.selesai');
    Route::post('/fulfillment/meja-packing/{catatan}/batal', [\App\Modules\POS\Controllers\MejaPackingController::class, 'batal'])->whereNumber('catatan')->name('fulfillment.meja-packing.batal');
    // Video Packing dari HP (2 Des 2026): layar kamera, potongan video berurutan, putar/unduh.
    Route::get ('/fulfillment/meja-packing/kamera',   [\App\Modules\POS\Controllers\MejaPackingController::class, 'kamera'])->name('fulfillment.meja-packing.kamera');
    Route::post('/fulfillment/meja-packing/{catatan}/video', [\App\Modules\POS\Controllers\MejaPackingController::class, 'videoPotong'])->whereNumber('catatan')->name('fulfillment.meja-packing.video.potong');
    Route::post('/fulfillment/meja-packing/{catatan}/video/tutup', [\App\Modules\POS\Controllers\MejaPackingController::class, 'videoTutup'])->whereNumber('catatan')->name('fulfillment.meja-packing.video.tutup');
    Route::get ('/fulfillment/meja-packing/{catatan}/video', [\App\Modules\POS\Controllers\MejaPackingController::class, 'video'])->whereNumber('catatan')->name('fulfillment.meja-packing.video');

    Route::get('/fulfillment/semua',          [\App\Modules\POS\Controllers\FulfillmentController::class, 'semua'])->name('fulfillment.semua');
    Route::get('/fulfillment/belum-bayar',    [\App\Modules\POS\Controllers\FulfillmentController::class, 'belumBayar'])->name('fulfillment.belum-bayar');
    // Tab lama "Belum Siap" kini sub-tab dari Perlu Diproses — tautan/bookmark lama dialihkan.
    Route::get('/fulfillment/belum-siap',     [\App\Modules\POS\Controllers\FulfillmentController::class, 'belumSiap'])->name('fulfillment.belum-siap');
    Route::get('/fulfillment/perlu-diproses', [\App\Modules\POS\Controllers\FulfillmentController::class, 'perluDiproses'])->name('fulfillment.perlu-diproses');
    Route::post('/fulfillment/so/{so}/ukur',              [\App\Modules\POS\Controllers\FulfillmentController::class, 'simpanUkuran'])->whereNumber('so')->name('fulfillment.ukur');
    Route::post('/fulfillment/so/{so}/batal-ukur',        [\App\Modules\POS\Controllers\FulfillmentController::class, 'batalUkuran'])->whereNumber('so')->name('fulfillment.batal-ukur');
    Route::post('/fulfillment/so/{so}/siap-diambil',       [\App\Modules\POS\Controllers\FulfillmentController::class, 'tandaiSiapDiambil'])->whereNumber('so')->name('fulfillment.siap-diambil');
    Route::post('/fulfillment/so/{so}/batal-siap-diambil', [\App\Modules\POS\Controllers\FulfillmentController::class, 'batalSiapDiambil'])->whereNumber('so')->name('fulfillment.batal-siap-diambil');
    // Kabari pembeli pesanan kirim di "Belum Lunas" untuk melunasi (pasangan manual pos:pindai-pelunasan).
    Route::post('/fulfillment/so/{so}/kabari-pelunasan',   [\App\Modules\POS\Controllers\FulfillmentController::class, 'kabariPelunasan'])->whereNumber('so')->name('fulfillment.kabari-pelunasan');
    Route::post('/fulfillment/so/{so}/bebaskan-produksi', [\App\Modules\POS\Controllers\FulfillmentController::class, 'waiveProduksi'])->whereNumber('so')->name('fulfillment.bebaskan-produksi');
    Route::post('/fulfillment/so/{so}/batal-bebas',       [\App\Modules\POS\Controllers\FulfillmentController::class, 'batalWaiveProduksi'])->whereNumber('so')->name('fulfillment.batal-bebas');
    Route::post('/fulfillment/sj/{delivery}/sampai',       [\App\Modules\POS\Controllers\FulfillmentController::class, 'tandaiSampai'])->whereNumber('delivery')->name('fulfillment.sampai');
    Route::post('/fulfillment/so/{so}/sudah-diambil', [\App\Modules\POS\Controllers\FulfillmentController::class, 'tandaiDiambil'])->whereNumber('so')->name('fulfillment.sudah-diambil');
    Route::post('/fulfillment/sj/{delivery}/batal-sampai', [\App\Modules\POS\Controllers\FulfillmentController::class, 'batalSampai'])->whereNumber('delivery')->name('fulfillment.batal-sampai');
    Route::get('/fulfillment/telah-diproses', [\App\Modules\POS\Controllers\FulfillmentController::class, 'telahDiproses'])->name('fulfillment.telah-diproses');
    Route::get('/fulfillment/dikirim',        [\App\Modules\POS\Controllers\FulfillmentController::class, 'dikirim'])->name('fulfillment.dikirim');
    Route::get('/fulfillment/selesai',        [\App\Modules\POS\Controllers\FulfillmentController::class, 'selesai'])->name('fulfillment.selesai');
    Route::post('/fulfillment/sync-marketplace', [\App\Modules\POS\Controllers\FulfillmentController::class, 'syncMarketplace'])->name('fulfillment.sync-marketplace');
    Route::post('/fulfillment/so/{so}/toggle-printed', [\App\Modules\POS\Controllers\FulfillmentController::class, 'togglePrinted'])->whereNumber('so')->name('fulfillment.toggle-printed');
    Route::get('/fulfillment/retur',          [\App\Modules\POS\Controllers\FulfillmentController::class, 'retur'])->name('fulfillment.retur');
    Route::post('/fulfillment/sync-retur',    [\App\Modules\POS\Controllers\FulfillmentController::class, 'syncRetur'])->name('fulfillment.sync-retur');
    // Pindah tahap retur (Retur Baru ↔ Banding). Tahap saja — tak ada jurnal maupun stok.
    Route::post('/fulfillment/retur/{retur}/tahap', [\App\Modules\POS\Controllers\FulfillmentController::class, 'returTahap'])->whereNumber('retur')->name('fulfillment.retur-tahap');
    // Koreksi: batal sebelum diserahkan ke kurir yang terlanjur jadi retur → void.
    Route::post('/fulfillment/so/{so}/retur-jadi-batal', \App\Modules\POS\Controllers\KoreksiReturBatalController::class)->whereNumber('so')->name('fulfillment.retur-jadi-batal');
    // Setujui batal (Shopee lewat API) lalu void SO + DP + faktur + SJ — lihat SetujuiBatalController.
    Route::post('/fulfillment/so/{so}/setujui-batal', \App\Modules\POS\Controllers\SetujuiBatalController::class)->whereNumber('so')->name('fulfillment.setujui-batal');
    Route::get('/fulfillment/pembatalan',     [\App\Modules\POS\Controllers\FulfillmentController::class, 'pembatalan'])->name('fulfillment.pembatalan');
    Route::post('/fulfillment/sync-cancel',   [\App\Modules\POS\Controllers\FulfillmentController::class, 'syncCancel'])->name('fulfillment.sync-cancel');
    Route::post('/fulfillment/so/{so}/proses', [\App\Modules\POS\Controllers\FulfillmentController::class, 'prosesPesanan'])->whereNumber('so')->name('fulfillment.proses');
    Route::post('/fulfillment/so/{so}/proses-ajax', [\App\Modules\POS\Controllers\FulfillmentController::class, 'prosesAjax'])->whereNumber('so')->name('fulfillment.proses-ajax');
    // Fallback tanpa JS. Jalur normal kini AJAX per-pesanan (lihat prosesAjax) supaya batch
    // besar tidak menembus timeout nginx 60 dtk.
    Route::post('/fulfillment/proses-bulk', [\App\Modules\POS\Controllers\FulfillmentController::class, 'prosesBulk'])->name('fulfillment.proses-bulk');
    Route::post('/fulfillment/book-bulk', [\App\Modules\POS\Controllers\FulfillmentController::class, 'bookBulk'])->name('fulfillment.book-bulk');
    Route::post('/fulfillment/so/{so}/seller-notes', [\App\Modules\POS\Controllers\FulfillmentController::class, 'updateSellerNotes'])->whereNumber('so')->name('fulfillment.seller-notes');
    // Cetak resi/faktur marketplace (label resmi Jubelio) — proxy URL report, same-tab.
    Route::get('/fulfillment/jubelio-resi-bulk', [\App\Modules\POS\Controllers\FulfillmentController::class, 'cetakResiJubelioBulk'])->name('fulfillment.jubelio-resi-bulk');
    Route::get('/fulfillment/so/{so}/jubelio-resi', [\App\Modules\POS\Controllers\FulfillmentController::class, 'cetakResiJubelio'])->whereNumber('so')->name('fulfillment.jubelio-resi');
    Route::get('/fulfillment/so/{so}/jubelio-faktur', [\App\Modules\POS\Controllers\FulfillmentController::class, 'cetakFakturJubelio'])->whereNumber('so')->name('fulfillment.jubelio-faktur');
});

// ═══════════════════════════════════════════════════════════════
// PURCHASING MODULE
// ═══════════════════════════════════════════════════════════════
Route::prefix('erp/purchasing')->name('purchasing.')->group(function () {

    // Suppliers
    Route::get('suppliers', [\App\Modules\Purchasing\Controllers\SupplierController::class, 'index'])->name('suppliers.index');
    Route::get('suppliers/create', [\App\Modules\Purchasing\Controllers\SupplierController::class, 'create'])->name('suppliers.create');
    Route::post('suppliers', [\App\Modules\Purchasing\Controllers\SupplierController::class, 'store'])->name('suppliers.store');
    Route::get('suppliers/{id}', [\App\Modules\Purchasing\Controllers\SupplierController::class, 'show'])->name('suppliers.show');
    Route::get('suppliers/{id}/edit', [\App\Modules\Purchasing\Controllers\SupplierController::class, 'edit'])->name('suppliers.edit');
    Route::put('suppliers/{id}', [\App\Modules\Purchasing\Controllers\SupplierController::class, 'update'])->name('suppliers.update');
    Route::delete('suppliers/{id}', [\App\Modules\Purchasing\Controllers\SupplierController::class, 'destroy'])->name('suppliers.destroy');
    Route::post('suppliers/{id}/archive', [\App\Modules\Purchasing\Controllers\SupplierController::class, 'archive'])->name('suppliers.archive');
    Route::post('suppliers/{id}/restore', [\App\Modules\Purchasing\Controllers\SupplierController::class, 'restore'])->name('suppliers.restore');

    // Purchase Orders
    Route::get('orders', [\App\Modules\Purchasing\Controllers\PurchaseOrderController::class, 'index'])->name('orders.index');
    Route::get('orders/create', [\App\Modules\Purchasing\Controllers\PurchaseOrderController::class, 'create'])->name('orders.create');
    Route::post('orders', [\App\Modules\Purchasing\Controllers\PurchaseOrderController::class, 'store'])->name('orders.store');
    Route::get('orders/{id}', [\App\Modules\Purchasing\Controllers\PurchaseOrderController::class, 'show'])->whereNumber('id')->name('orders.show');
    Route::get('orders/{id}/edit', [\App\Modules\Purchasing\Controllers\PurchaseOrderController::class, 'edit'])->whereNumber('id')->name('orders.edit');
    Route::put('orders/{id}', [\App\Modules\Purchasing\Controllers\PurchaseOrderController::class, 'update'])->whereNumber('id')->name('orders.update');
    Route::delete('orders/{id}', [\App\Modules\Purchasing\Controllers\PurchaseOrderController::class, 'destroy'])->whereNumber('id')->name('orders.destroy');
    Route::get('orders/{id}/print', [\App\Modules\Purchasing\Controllers\PurchaseOrderController::class, 'print'])->whereNumber('id')->name('orders.print');
    Route::get('orders/{id}/pdf', [\App\Modules\Purchasing\Controllers\PurchaseOrderController::class, 'downloadPdf'])->whereNumber('id')->name('orders.pdf');

    // Purchase Invoices
    Route::get('invoices', [\App\Modules\Purchasing\Controllers\PurchaseInvoiceController::class, 'index'])->name('invoices.index');
    Route::get('invoices/create', [\App\Modules\Purchasing\Controllers\PurchaseInvoiceController::class, 'create'])->name('invoices.create');
    Route::post('invoices', [\App\Modules\Purchasing\Controllers\PurchaseInvoiceController::class, 'store'])->name('invoices.store');
    Route::get('invoices/{id}', [\App\Modules\Purchasing\Controllers\PurchaseInvoiceController::class, 'show'])->whereNumber('id')->name('invoices.show');
    Route::get('invoices/{id}/edit', [\App\Modules\Purchasing\Controllers\PurchaseInvoiceController::class, 'edit'])->whereNumber('id')->name('invoices.edit');
    Route::put('invoices/{id}', [\App\Modules\Purchasing\Controllers\PurchaseInvoiceController::class, 'update'])->whereNumber('id')->name('invoices.update');
    Route::delete('invoices/{id}', [\App\Modules\Purchasing\Controllers\PurchaseInvoiceController::class, 'destroy'])->whereNumber('id')->name('invoices.destroy');
    Route::post('invoices/{id}/post', [\App\Modules\Purchasing\Controllers\PurchaseInvoiceController::class, 'post'])->whereNumber('id')->name('invoices.post');
    Route::post('invoices/{id}/void', [\App\Modules\Purchasing\Controllers\PurchaseInvoiceController::class, 'void'])->whereNumber('id')->name('invoices.void');
    Route::patch('invoices/{id}/supplier-ref', [\App\Modules\Purchasing\Controllers\PurchaseInvoiceController::class, 'updateSupplierRef'])->whereNumber('id')->name('invoices.supplier-ref');
    Route::post('invoices/{id}/apply-dp', [\App\Modules\Purchasing\Controllers\PurchaseInvoiceController::class, 'applyDp'])->whereNumber('id')->name('invoices.apply-dp');
    Route::get('invoices/{id}/print', [\App\Modules\Purchasing\Controllers\PurchaseInvoiceController::class, 'print'])->whereNumber('id')->name('invoices.print');
    Route::get('invoices/{id}/pdf', [\App\Modules\Purchasing\Controllers\PurchaseInvoiceController::class, 'downloadPdf'])->whereNumber('id')->name('invoices.pdf');

    // Supplier Payments (DP + pelunasan, 1 menu)
    Route::get('payments', [\App\Modules\Purchasing\Controllers\SupplierPaymentController::class, 'index'])->name('payments.index');
    Route::get('payments/create', [\App\Modules\Purchasing\Controllers\SupplierPaymentController::class, 'create'])->name('payments.create');
    Route::post('payments', [\App\Modules\Purchasing\Controllers\SupplierPaymentController::class, 'store'])->name('payments.store');
    Route::get('payments/{id}', [\App\Modules\Purchasing\Controllers\SupplierPaymentController::class, 'show'])->whereNumber('id')->name('payments.show');
    Route::get('payments/{id}/edit', [\App\Modules\Purchasing\Controllers\SupplierPaymentController::class, 'edit'])->whereNumber('id')->name('payments.edit');
    Route::put('payments/{id}', [\App\Modules\Purchasing\Controllers\SupplierPaymentController::class, 'update'])->whereNumber('id')->name('payments.update');
    Route::delete('payments/{id}', [\App\Modules\Purchasing\Controllers\SupplierPaymentController::class, 'destroy'])->whereNumber('id')->name('payments.destroy');
    Route::post('payments/{id}/post', [\App\Modules\Purchasing\Controllers\SupplierPaymentController::class, 'post'])->whereNumber('id')->name('payments.post');
    Route::post('payments/{id}/void', [\App\Modules\Purchasing\Controllers\SupplierPaymentController::class, 'void'])->whereNumber('id')->name('payments.void');

    // Foto nota (faktur & pembayaran) — tetap bisa ditambah setelah POST. Lihat FotoNotaController.
    foreach (['invoices' => 'purchase_invoice', 'payments' => 'supplier_payment'] as $seg => $jenis) {
        Route::post("$seg/{id}/nota", [\App\Http\Controllers\FotoNotaController::class, 'store'])->whereNumber('id')->defaults('jenis', $jenis)->name("$seg.nota.store");
        Route::get("$seg/{id}/nota/{lampiran}", [\App\Http\Controllers\FotoNotaController::class, 'lihat'])->whereNumber(['id', 'lampiran'])->defaults('jenis', $jenis)->name("$seg.nota.lihat");
        Route::delete("$seg/{id}/nota/{lampiran}", [\App\Http\Controllers\FotoNotaController::class, 'destroy'])->whereNumber(['id', 'lampiran'])->defaults('jenis', $jenis)->name("$seg.nota.destroy");
        Route::post("$seg/{id}/nota/tempel", [\App\Http\Controllers\FotoNotaController::class, 'tempel'])->whereNumber('id')->defaults('jenis', $jenis)->name("$seg.nota.tempel");
        Route::post("$seg/{id}/nota/{lampiran}/putar", [\App\Http\Controllers\FotoNotaController::class, 'putar'])->whereNumber(['id', 'lampiran'])->defaults('jenis', $jenis)->name("$seg.nota.putar");
    }
    Route::get('payments/{id}/print', [\App\Modules\Purchasing\Controllers\SupplierPaymentController::class, 'print'])->whereNumber('id')->name('payments.print');
    Route::get('payments/{id}/pdf', [\App\Modules\Purchasing\Controllers\SupplierPaymentController::class, 'downloadPdf'])->whereNumber('id')->name('payments.pdf');

    // Returns
    Route::get('returns', [\App\Modules\Purchasing\Controllers\PurchaseReturnController::class, 'index'])->name('returns.index');
    Route::get('returns/create', [\App\Modules\Purchasing\Controllers\PurchaseReturnController::class, 'create'])->name('returns.create');
    Route::post('returns', [\App\Modules\Purchasing\Controllers\PurchaseReturnController::class, 'store'])->name('returns.store');
    Route::get('returns/{id}', [\App\Modules\Purchasing\Controllers\PurchaseReturnController::class, 'show'])->whereNumber('id')->name('returns.show');
    Route::get('returns/{id}/edit', [\App\Modules\Purchasing\Controllers\PurchaseReturnController::class, 'edit'])->whereNumber('id')->name('returns.edit');
    Route::put('returns/{id}', [\App\Modules\Purchasing\Controllers\PurchaseReturnController::class, 'update'])->whereNumber('id')->name('returns.update');
    Route::delete('returns/{id}', [\App\Modules\Purchasing\Controllers\PurchaseReturnController::class, 'destroy'])->whereNumber('id')->name('returns.destroy');
    Route::post('returns/{id}/post', [\App\Modules\Purchasing\Controllers\PurchaseReturnController::class, 'post'])->whereNumber('id')->name('returns.post');
    Route::post('returns/{id}/void', [\App\Modules\Purchasing\Controllers\PurchaseReturnController::class, 'void'])->whereNumber('id')->name('returns.void');

    // Ajax helpers
    Route::get('api/suppliers/search', [\App\Modules\Purchasing\Controllers\SupplierController::class, 'search'])->name('api.suppliers.search');
    Route::post('api/suppliers', [\App\Modules\Purchasing\Controllers\SupplierController::class, 'storeAjax'])->name('api.suppliers.store');
    Route::get('api/po/{id}/items', [\App\Modules\Purchasing\Controllers\PurchaseOrderController::class, 'poItems'])->whereNumber('id')->name('api.po.items');
    Route::get('api/expense-accounts/search', [\App\Modules\Purchasing\Controllers\PurchaseOrderController::class, 'searchExpenseAccounts'])->name('api.expense-accounts.search');
    Route::get('api/expense-accounts/frequent', [\App\Modules\Purchasing\Controllers\PurchaseOrderController::class, 'frequentExpenseAccounts'])->name('api.expense-accounts.frequent');
    Route::get('api/suppliers/{id}/open-invoices', [\App\Modules\Purchasing\Controllers\SupplierPaymentController::class, 'openInvoices'])->whereNumber('id')->name('api.suppliers.open-invoices');
    Route::get('api/suppliers/{id}/open-dp', [\App\Modules\Purchasing\Controllers\SupplierPaymentController::class, 'openDp'])->whereNumber('id')->name('api.suppliers.open-dp');
    Route::get('api/suppliers/{id}/open-pos', [\App\Modules\Purchasing\Controllers\SupplierPaymentController::class, 'openPos'])->whereNumber('id')->name('api.suppliers.open-pos');

    // Return ajax endpoints
    Route::get('api/returns/invoices', [\App\Modules\Purchasing\Controllers\PurchaseReturnController::class, 'getInvoices'])->name('api.returns.invoices');
    Route::get('api/returns/orders', [\App\Modules\Purchasing\Controllers\PurchaseReturnController::class, 'getOrders'])->name('api.returns.orders');
    Route::get('api/returns/dp-balance', [\App\Modules\Purchasing\Controllers\PurchaseReturnController::class, 'getDpBalance'])->name('api.returns.dp-balance');
});

// ═══════════════════════════════════════════════════════════════
// FIXED ASSETS MODULE
// ═══════════════════════════════════════════════════════════════
Route::prefix('erp/fixed-assets')->name('fixed-assets.')->group(function () {

    // Daftar Aset
    Route::get('/', [\App\Modules\FixedAsset\Controllers\FixedAssetController::class, 'index'])->name('index');
    Route::get('create', [\App\Modules\FixedAsset\Controllers\FixedAssetController::class, 'create'])->name('create');
    Route::post('/', [\App\Modules\FixedAsset\Controllers\FixedAssetController::class, 'store'])->name('store');
    Route::get('{id}', [\App\Modules\FixedAsset\Controllers\FixedAssetController::class, 'show'])->whereNumber('id')->name('show');
    Route::get('{id}/edit', [\App\Modules\FixedAsset\Controllers\FixedAssetController::class, 'edit'])->whereNumber('id')->name('edit');
    Route::put('{id}', [\App\Modules\FixedAsset\Controllers\FixedAssetController::class, 'update'])->whereNumber('id')->name('update');
    Route::delete('{id}', [\App\Modules\FixedAsset\Controllers\FixedAssetController::class, 'destroy'])->whereNumber('id')->name('destroy');
    Route::post('{id}/post', [\App\Modules\FixedAsset\Controllers\FixedAssetController::class, 'post'])->whereNumber('id')->name('post');
    Route::post('{id}/void', [\App\Modules\FixedAsset\Controllers\FixedAssetController::class, 'void'])->whereNumber('id')->name('void');

    // Categories
    Route::get('categories', [\App\Modules\FixedAsset\Controllers\AssetCategoryController::class, 'index'])->name('categories.index');
    Route::get('categories/create', [\App\Modules\FixedAsset\Controllers\AssetCategoryController::class, 'create'])->name('categories.create');
    Route::post('categories', [\App\Modules\FixedAsset\Controllers\AssetCategoryController::class, 'store'])->name('categories.store');
    Route::get('categories/{id}/edit', [\App\Modules\FixedAsset\Controllers\AssetCategoryController::class, 'edit'])->whereNumber('id')->name('categories.edit');
    Route::put('categories/{id}', [\App\Modules\FixedAsset\Controllers\AssetCategoryController::class, 'update'])->whereNumber('id')->name('categories.update');
    Route::delete('categories/{id}', [\App\Modules\FixedAsset\Controllers\AssetCategoryController::class, 'destroy'])->whereNumber('id')->name('categories.destroy');

    // Transfers
    Route::get('transfers', [\App\Modules\FixedAsset\Controllers\FixedAssetTransferController::class, 'index'])->name('transfers.index');
    Route::get('transfers/create', [\App\Modules\FixedAsset\Controllers\FixedAssetTransferController::class, 'create'])->name('transfers.create');
    Route::post('transfers', [\App\Modules\FixedAsset\Controllers\FixedAssetTransferController::class, 'store'])->name('transfers.store');
    Route::get('transfers/{id}', [\App\Modules\FixedAsset\Controllers\FixedAssetTransferController::class, 'show'])->whereNumber('id')->name('transfers.show');
    Route::get('transfers/{id}/edit', [\App\Modules\FixedAsset\Controllers\FixedAssetTransferController::class, 'edit'])->whereNumber('id')->name('transfers.edit');
    Route::put('transfers/{id}', [\App\Modules\FixedAsset\Controllers\FixedAssetTransferController::class, 'update'])->whereNumber('id')->name('transfers.update');
    Route::delete('transfers/{id}', [\App\Modules\FixedAsset\Controllers\FixedAssetTransferController::class, 'destroy'])->whereNumber('id')->name('transfers.destroy');
    Route::post('transfers/{id}/post', [\App\Modules\FixedAsset\Controllers\FixedAssetTransferController::class, 'post'])->whereNumber('id')->name('transfers.post');
    Route::post('transfers/{id}/void', [\App\Modules\FixedAsset\Controllers\FixedAssetTransferController::class, 'void'])->whereNumber('id')->name('transfers.void');

    // Disposals
    Route::get('disposals', [\App\Modules\FixedAsset\Controllers\FixedAssetDisposalController::class, 'index'])->name('disposals.index');
    Route::get('disposals/create', [\App\Modules\FixedAsset\Controllers\FixedAssetDisposalController::class, 'create'])->name('disposals.create');
    Route::post('disposals', [\App\Modules\FixedAsset\Controllers\FixedAssetDisposalController::class, 'store'])->name('disposals.store');
    Route::get('disposals/{id}', [\App\Modules\FixedAsset\Controllers\FixedAssetDisposalController::class, 'show'])->whereNumber('id')->name('disposals.show');
    Route::get('disposals/{id}/edit', [\App\Modules\FixedAsset\Controllers\FixedAssetDisposalController::class, 'edit'])->whereNumber('id')->name('disposals.edit');
    Route::put('disposals/{id}', [\App\Modules\FixedAsset\Controllers\FixedAssetDisposalController::class, 'update'])->whereNumber('id')->name('disposals.update');
    Route::delete('disposals/{id}', [\App\Modules\FixedAsset\Controllers\FixedAssetDisposalController::class, 'destroy'])->whereNumber('id')->name('disposals.destroy');
    Route::post('disposals/{id}/post', [\App\Modules\FixedAsset\Controllers\FixedAssetDisposalController::class, 'post'])->whereNumber('id')->name('disposals.post');
    Route::post('disposals/{id}/void', [\App\Modules\FixedAsset\Controllers\FixedAssetDisposalController::class, 'void'])->whereNumber('id')->name('disposals.void');
    Route::get('disposals/{id}/print', [\App\Modules\FixedAsset\Controllers\FixedAssetDisposalController::class, 'print'])->whereNumber('id')->name('disposals.print');

    // Settings
    Route::get('settings', [\App\Modules\FixedAsset\Controllers\SettingsController::class, 'edit'])->name('settings.edit');
    Route::put('settings', [\App\Modules\FixedAsset\Controllers\SettingsController::class, 'update'])->name('settings.update');

    // AJAX
    Route::get('api/assets/active', [\App\Modules\FixedAsset\Controllers\FixedAssetController::class, 'searchActive'])->name('api.assets.active');
    Route::get('api/categories/{id}/defaults', [\App\Modules\FixedAsset\Controllers\AssetCategoryController::class, 'getDefaults'])->whereNumber('id')->name('api.categories.defaults');
});

// ═══════════════════════════════════════════════════════════════
// PRODUCTION MODULE
// ═══════════════════════════════════════════════════════════════
Route::prefix('erp/production')->name('production.')->group(function () {
    // Departemen
    Route::get('departments', [\App\Modules\Production\Controllers\DepartmentController::class, 'index'])->name('departments.index');
    Route::post('departments', [\App\Modules\Production\Controllers\DepartmentController::class, 'store'])->name('departments.store');
    Route::put('departments/{id}', [\App\Modules\Production\Controllers\DepartmentController::class, 'update'])->name('departments.update');
    Route::delete('departments/{id}', [\App\Modules\Production\Controllers\DepartmentController::class, 'destroy'])->name('departments.destroy');
    Route::post('departments/{id}/activate', [\App\Modules\Production\Controllers\DepartmentController::class, 'activate'])->name('departments.activate');
    Route::post('departments/{id}/executors', [\App\Modules\Production\Controllers\DepartmentController::class, 'storeExecutor'])->name('departments.executors.store');
    Route::delete('departments/{id}/executors/{execId}', [\App\Modules\Production\Controllers\DepartmentController::class, 'destroyExecutor'])->name('departments.executors.destroy');
    Route::post('departments/{id}/members', [\App\Modules\Production\Controllers\DepartmentController::class, 'addMember'])->name('departments.members.add');
    Route::delete('departments/{id}/members/{karyawanId}', [\App\Modules\Production\Controllers\DepartmentController::class, 'removeMember'])->name('departments.members.remove');

    // Eksekutor (menu tersendiri, lintas divisi)
    Route::get   ('executors',         [\App\Modules\Production\Controllers\ExecutorController::class, 'index'])  ->name('executors.index');
    Route::post  ('executors',         [\App\Modules\Production\Controllers\ExecutorController::class, 'store'])  ->name('executors.store');
    Route::put   ('executors/{id}',    [\App\Modules\Production\Controllers\ExecutorController::class, 'update']) ->name('executors.update');
    Route::delete('executors/{id}',    [\App\Modules\Production\Controllers\ExecutorController::class, 'destroy'])->name('executors.destroy');

    // BOM
    Route::get('boms', [\App\Modules\Production\Controllers\BomController::class, 'index'])->name('boms.index');
    Route::get('boms/create', [\App\Modules\Production\Controllers\BomController::class, 'create'])->name('boms.create');
    Route::post('boms', [\App\Modules\Production\Controllers\BomController::class, 'store'])->name('boms.store');
    Route::get('boms/{id}/edit', [\App\Modules\Production\Controllers\BomController::class, 'edit'])->name('boms.edit');
    Route::get('boms/{id}', fn(int $id) => redirect()->route('production.boms.edit', $id));
    Route::put('boms/{id}', [\App\Modules\Production\Controllers\BomController::class, 'update'])->name('boms.update');
    Route::delete('boms/{id}', [\App\Modules\Production\Controllers\BomController::class, 'destroy'])->name('boms.destroy');
    Route::post('boms/{id}/clone', [\App\Modules\Production\Controllers\BomController::class, 'clone'])->name('boms.clone');
    Route::post('boms/{id}/toggle-auto', [\App\Modules\Production\Controllers\BomController::class, 'toggleAuto'])->name('boms.toggle-auto');
    Route::post('boms/{id}/update-cycles', [\App\Modules\Production\Controllers\BomController::class, 'updateCycles'])->name('boms.update-cycles');
    Route::post('boms/run-auto', [\App\Modules\Production\Controllers\BomController::class, 'runAuto'])->name('boms.run-auto');
    Route::post('boms/recalculate', [\App\Modules\Production\Controllers\BomController::class, 'recalculate'])->name('boms.recalculate');
    Route::get('ajax/bom-calculate', [\App\Modules\Production\Controllers\BomController::class, 'calculate'])->name('ajax.bom.calculate');
    Route::post('boms/preview-score', [\App\Modules\Production\Controllers\BomController::class, 'previewScore'])->name('boms.preview-score');
    Route::get('settings', [\App\Modules\Production\Controllers\BomController::class, 'settings'])->name('settings');
    Route::post('settings', [\App\Modules\Production\Controllers\BomController::class, 'updateSettings'])->name('settings.update');
    Route::post('settings/byproducts', [\App\Modules\Production\Controllers\BomController::class, 'updateByproductSettings'])->name('settings.byproducts.update');
    Route::post('settings/raw-materials', [\App\Modules\Production\Controllers\BomController::class, 'updateRawMaterialSettings'])->name('settings.raw-materials.update');
    Route::post('settings/testing-mode', [\App\Modules\Production\Controllers\BomController::class, 'updateTestingMode'])->name('settings.testing.update');
    Route::post('settings/alasan-pending', [\App\Modules\Production\Controllers\BomController::class, 'updateAlasanPending'])->name('settings.alasan-pending.update');
    Route::post('settings/merk-akrilik', [\App\Modules\Production\Controllers\BomController::class, 'updateMerkAkrilik'])->name('settings.merk-akrilik.update');

    // Production Orders
    Route::get('ajax/repair-sources', [\App\Modules\Production\Controllers\ProductionOrderController::class, 'getRepairSources'])->name('ajax.repair-sources');
    Route::get('ajax/repair-stock',   [\App\Modules\Production\Controllers\ProductionOrderController::class, 'getRepairStock'])->name('ajax.repair-stock');
    // Barang Perbaikan: antrean Gudang Perbaikan + OP perbaikan yang berjalan
    Route::get('perbaikan', [\App\Modules\Production\Controllers\RepairQueueController::class, 'index'])->name('perbaikan.index');
    Route::post('perbaikan/kelompok', [\App\Modules\Production\Controllers\RepairQueueController::class, 'storeGroup'])->name('perbaikan.kelompok.store');
    Route::get('perbaikan/kelompok/{id}/edit', [\App\Modules\Production\Controllers\RepairQueueController::class, 'editGroup'])->name('perbaikan.kelompok.edit');
    Route::put('perbaikan/kelompok/{id}', [\App\Modules\Production\Controllers\RepairQueueController::class, 'updateGroup'])->name('perbaikan.kelompok.update');
    Route::post('perbaikan/kelompok/{id}/batal', [\App\Modules\Production\Controllers\RepairQueueController::class, 'cancelGroup'])->name('perbaikan.kelompok.cancel');
    Route::get('ajax/sales-orders',   [\App\Modules\Production\Controllers\ProductionOrderController::class, 'searchSalesOrders'])->name('ajax.sales-orders');

    // Ukuran produk custom (CS) di OP — dasar target waktu Assembling.
    Route::get   ('orders/{id}/ukuran-custom/form',    [\App\Modules\Production\Controllers\UkuranCustomController::class, 'form'])->whereNumber('id')->name('orders.ukuran-custom.form');
    Route::post  ('orders/{id}/ukuran-custom',         [\App\Modules\Production\Controllers\UkuranCustomController::class, 'store'])->whereNumber('id')->name('orders.ukuran-custom.store');
    Route::post  ('orders/{id}/ukuran-custom/ambil',   [\App\Modules\Production\Controllers\UkuranCustomController::class, 'ambil'])->whereNumber('id')->name('orders.ukuran-custom.ambil');
    Route::delete('orders/{id}/ukuran-custom/{baris}', [\App\Modules\Production\Controllers\UkuranCustomController::class, 'destroy'])->whereNumber(['id', 'baris'])->name('orders.ukuran-custom.destroy');

    // Waktu Standar — menit/pcs per SKU, dasar penilaian kinerja (owner saja, role_gate di menu).
    Route::get ('waktu-standar', [\App\Modules\Production\Controllers\WaktuStandarController::class, 'index'])->name('waktu-standar.index');
    Route::post('waktu-standar', [\App\Modules\Production\Controllers\WaktuStandarController::class, 'simpan'])->name('waktu-standar.simpan');
    Route::get ('waktu-standar/custom', [\App\Modules\Production\Controllers\WaktuStandarController::class, 'custom'])->name('waktu-standar.custom');
    Route::post('waktu-standar/custom/{kategoriId}/target', [\App\Modules\Production\Controllers\WaktuStandarController::class, 'targetCustom'])->whereNumber('kategoriId')->name('waktu-standar.custom.target');
    // Penilaian dipindah ke SDM → Penilaian Karyawan (29 Nov 2026); alamat lama dialihkan.
    Route::get ('waktu-standar/rapor', [\App\Modules\Production\Controllers\WaktuStandarController::class, 'pindahPenilaian'])->defaults('ke', 'sdm.penilaian.assembling')->name('waktu-standar.rapor');
    Route::get ('waktu-standar/cnc', [\App\Modules\Production\Controllers\WaktuStandarController::class, 'pindahPenilaian'])->defaults('ke', 'sdm.penilaian.cnc')->name('waktu-standar.cnc');
    Route::get ('waktu-standar/penilaian',[\App\Modules\Production\Controllers\WaktuStandarController::class, 'pindahPenilaian'])->defaults('ke', 'sdm.penilaian.pengaturan')->name('waktu-standar.penilaian');
    Route::post('waktu-standar/penilaian/pengaturan', [\App\Modules\Production\Controllers\WaktuStandarController::class, 'simpanParam'])->name('waktu-standar.penilaian.simpan');
    Route::post('waktu-standar/sampel/{stepId}/coret', [\App\Modules\Production\Controllers\WaktuStandarController::class, 'coretSampel'])->whereNumber('stepId')->name('waktu-standar.sampel.coret');
    // Koreksi timer langkah (owner) — keluarkan rentang jam lupa Pending, bisa dibatalkan.
    Route::post  ('waktu-standar/timer/{stepId}/koreksi',        [\App\Modules\Production\Controllers\KoreksiTimerController::class, 'keluarkan'])->whereNumber('stepId')->name('waktu-standar.timer.koreksi');
    Route::delete('waktu-standar/timer/{stepId}/koreksi/{grup}', [\App\Modules\Production\Controllers\KoreksiTimerController::class, 'batalkan'])->whereNumber('stepId')->name('waktu-standar.timer.batal');

    // QC Timbang — layar timbang (petugas QC) & acuan/toleransi (admin, role_gate di menu).
    Route::get ('qc',                    [\App\Modules\Production\Controllers\QcController::class, 'index'])->name('qc.index');
    Route::post('qc/timbang',            [\App\Modules\Production\Controllers\QcController::class, 'timbang'])->name('qc.timbang');
    Route::post('qc/lepas',              [\App\Modules\Production\Controllers\QcController::class, 'lepas'])->name('qc.lepas');
    Route::get ('qc/acuan',              [\App\Modules\Production\Controllers\QcAcuanController::class, 'index'])->name('qc-acuan.index');
    Route::get ('qc/acuan/baru',         [\App\Modules\Production\Controllers\QcAcuanController::class, 'create'])->name('qc-acuan.create');
    Route::get ('qc/acuan/produk',       [\App\Modules\Production\Controllers\QcAcuanController::class, 'produk'])->name('qc-acuan.produk');
    Route::post('qc/acuan',              [\App\Modules\Production\Controllers\QcAcuanController::class, 'store'])->name('qc-acuan.store');
    Route::get ('qc/acuan/{id}/edit',    [\App\Modules\Production\Controllers\QcAcuanController::class, 'edit'])->whereNumber('id')->name('qc-acuan.edit');
    Route::put ('qc/acuan/{id}',         [\App\Modules\Production\Controllers\QcAcuanController::class, 'update'])->whereNumber('id')->name('qc-acuan.update');
    Route::get ('qc/toleransi',          [\App\Modules\Production\Controllers\QcAcuanController::class, 'toleransi'])->name('qc-acuan.toleransi');
    Route::post('qc/toleransi',          [\App\Modules\Production\Controllers\QcAcuanController::class, 'simpanToleransi'])->name('qc-acuan.toleransi.save');
    Route::get('orders', [\App\Modules\Production\Controllers\ProductionOrderController::class, 'index'])->name('orders.index');
    Route::get('orders/create', [\App\Modules\Production\Controllers\ProductionOrderController::class, 'create'])->name('orders.create');
    Route::post('orders', [\App\Modules\Production\Controllers\ProductionOrderController::class, 'store'])->name('orders.store');
    Route::get('orders/{id}', [\App\Modules\Production\Controllers\ProductionOrderController::class, 'show'])->name('orders.show');
    Route::get('orders/{id}/edit', [\App\Modules\Production\Controllers\ProductionOrderController::class, 'edit'])->name('orders.edit');
    Route::put('orders/{id}', [\App\Modules\Production\Controllers\ProductionOrderController::class, 'update'])->name('orders.update');
    Route::post('orders/{id}/confirm', [\App\Modules\Production\Controllers\ProductionOrderController::class, 'confirm'])->name('orders.confirm');
    Route::post('orders/{id}/cancel', [\App\Modules\Production\Controllers\ProductionOrderController::class, 'cancel'])->name('orders.cancel');
    Route::get('orders/{id}/finalize-confirm', [\App\Modules\Production\Controllers\ProductionOrderController::class, 'finalizeConfirm'])->name('orders.finalize-confirm');
    Route::post('orders/{id}/finalize', [\App\Modules\Production\Controllers\ProductionOrderController::class, 'finalize'])->name('orders.finalize');
    // Ambil hasil sebagian: dinamai `process.*` (bukan `orders.*`) DENGAN SENGAJA. Aksinya
    // dijalankan operator dari papan Proses Produksi dan kembali ke sana, jadi izinnya harus
    // ikut menu Proses Produksi — kalau ikut `orders.*` ia terkunci di balik menu Order
    // Produksi yang tidak dipegang user divisi. URL-nya tidak berubah.
    Route::get('orders/{id}/partial-confirm', [\App\Modules\Production\Controllers\ProductionOrderController::class, 'partialConfirm'])->name('process.partial-confirm');
    Route::post('orders/{id}/partial', [\App\Modules\Production\Controllers\ProductionOrderController::class, 'partial'])->name('process.partial');
    Route::post('orders/{id}/finalizations/{batchId}/void', [\App\Modules\Production\Controllers\ProductionOrderController::class, 'voidBatch'])->name('orders.finalizations.void');
    Route::post('orders/{id}/revise-target', [\App\Modules\Production\Controllers\ProductionOrderController::class, 'reviseTarget'])->name('orders.revise-target');
    Route::post('orders/{id}/ganti-so', [\App\Modules\Production\Controllers\ProductionOrderController::class, 'gantiSo'])->name('orders.ganti-so');
    Route::post('orders/{id}/biaya-tertahan', [\App\Modules\Production\Controllers\ProductionOrderController::class, 'masukkanBiayaTertahan'])->whereNumber('id')->name('orders.biaya-tertahan.store');
    Route::delete('orders/{id}/biaya-tertahan/{lineId}', [\App\Modules\Production\Controllers\ProductionOrderController::class, 'keluarkanBiayaTertahan'])->whereNumber(['id', 'lineId'])->name('orders.biaya-tertahan.destroy');
    Route::post('orders/{id}/void', [\App\Modules\Production\Controllers\ProductionOrderController::class, 'void'])->name('orders.void');
    Route::post('orders/{id}/edit-finalize', [\App\Modules\Production\Controllers\ProductionOrderController::class, 'editFinalize'])->name('orders.edit-finalize');
    Route::post('orders/{id}/steps', [\App\Modules\Production\Controllers\ProductionOrderController::class, 'storeStep'])->name('orders.steps.store');
    Route::post('orders/{id}/steps/add', [\App\Modules\Production\Controllers\ProductionOrderController::class, 'addStep'])->name('orders.steps.add');
    Route::delete('orders/{id}/steps/{stepId}', [\App\Modules\Production\Controllers\ProductionOrderController::class, 'deleteStep'])->name('orders.steps.delete');
    Route::post('orders/{id}/images', [\App\Modules\Production\Controllers\ProductionOrderController::class, 'updateImages'])->name('orders.images.update');
    Route::post('orders/{id}/priority', [\App\Modules\Production\Controllers\ProductionOrderController::class, 'updatePriority'])->name('orders.priority.update');

    // Penambahan bahan di tengah produksi
    Route::get('material-additions', [\App\Modules\Production\Controllers\ProductionMaterialAdditionController::class, 'index'])->name('material-additions.index');
    Route::get('material-additions/create', [\App\Modules\Production\Controllers\ProductionMaterialAdditionController::class, 'create'])->name('material-additions.create');
    Route::post('material-additions', [\App\Modules\Production\Controllers\ProductionMaterialAdditionController::class, 'store'])->name('material-additions.store');
    Route::post('material-additions/{id}/void', [\App\Modules\Production\Controllers\ProductionMaterialAdditionController::class, 'void'])->name('material-additions.void');

    // Proses produksi (eksekusi per divisi)
    Route::get('process',[\App\Modules\Production\Controllers\ProductionProcessController::class, 'index'])->name('process.index');
    Route::get('process/queue-scores', [\App\Modules\Production\Controllers\ProductionProcessController::class, 'queueScores'])->name('process.queue-scores');
    // Potong susulan: komponen kurang/rusak dari Pending Assembling (akses ikut ?department_id CNC).
    Route::get('process/susulan', [\App\Modules\Production\Controllers\PotongSusulanController::class, 'index'])->name('process.susulan');
    Route::post('process/susulan/{id}/selesai', [\App\Modules\Production\Controllers\PotongSusulanController::class, 'selesai'])->whereNumber('id')->name('process.susulan.selesai');
    Route::get('process/step-timers',  [\App\Modules\Production\Controllers\ProductionProcessController::class, 'stepTimers'])->name('process.step-timers');
    Route::post('process/steps/{id}/start',    [\App\Modules\Production\Controllers\ProductionProcessController::class, 'startStep'])->name('process.steps.start');
    Route::post('process/steps/{id}/revert',   [\App\Modules\Production\Controllers\ProductionProcessController::class, 'revertStep'])->name('process.steps.revert');
    Route::post('process/steps/{id}/minta-qc', [\App\Modules\Production\Controllers\ProductionProcessController::class, 'mintaQc'])->name('process.steps.minta-qc');
    Route::post('process/steps/{id}/merk',     [\App\Modules\Production\Controllers\ProductionProcessController::class, 'ubahMerk'])->name('process.steps.merk');
    Route::post('process/steps/{id}/pause',    [\App\Modules\Production\Controllers\ProductionProcessController::class, 'pauseStep'])->name('process.steps.pause');
    Route::post('process/steps/{id}/resume',   [\App\Modules\Production\Controllers\ProductionProcessController::class, 'resumeStep'])->name('process.steps.resume');
    Route::post('process/steps/{id}/complete', [\App\Modules\Production\Controllers\ProductionProcessController::class, 'completeStep'])->name('process.steps.complete');
    Route::post('process/steps/{id}/lanjutkan', [\App\Modules\Production\Controllers\ProductionProcessController::class, 'lanjutkanStep'])->name('process.steps.lanjutkan');
    Route::post('process/steps/{id}/ganti',     [\App\Modules\Production\Controllers\ProductionProcessController::class, 'ajukanPergantian'])->name('process.steps.ganti');
    Route::post('process/orders/{id}/notes',   [\App\Modules\Production\Controllers\ProductionProcessController::class, 'updateNotes'])->name('process.orders.notes');
    Route::post('process/orders/merge',        [\App\Modules\Production\Controllers\ProductionProcessController::class, 'mergeOrders'])->name('process.orders.merge');

    // Produksi selesai
    Route::get('completed', [\App\Modules\Production\Controllers\ProductionOrderController::class, 'completed'])->name('completed.index');
});

Route::get('/erp/journal/test', function () {

    $service = app(JournalPostingService::class);

    $dto = new JournalEntryDTO(
        date: '2026-02-15',
        reference_type: 'manual_test',
        reference_id: 1,
        description: 'Test Journal',
        lines: [
            new JournalLineDTO(account_id: 1, debit: 1000, credit: 0),
            new JournalLineDTO(account_id: 4, debit: 0, credit: 1000),
        ]
    );

    $service->post($dto);

    return "Journal posted.";
});

Route::get('/debug/inventory', function () {

    $engine = app(\App\Core\Inventory\InventoryEngine::class);

    $engine->purchase(
        product: 1,
        warehouse: 1,
        qty: 50,
        cost: 2000,
        reference: 'TEST'
    );

    return "Purchase transaction posted to Ledger, Stock, and FIFO.";
});

Route::get('/debug/stocks', function () {
    return \App\Core\Inventory\ProductStock::all();
});

Route::get('/debug/layers', function () {
    return \App\Core\Inventory\StockLayer::all();
});

Route::get('/debug/ledger', function () {
    return \App\Core\Inventory\StockLedger::all();
});

Route::get('/debug/customer-credit', function () {
    $service = app(\App\Modules\Sales\Services\CustomerCreditPaymentService::class);
    $customers = \App\Models\Customer::all();
    
    $results = $customers->map(function($c) use ($service) {
        return [
            'id' => $c->id,
            'name' => $c->name,
            'credit_balance' => $service->getCustomerCreditBalance($c->id)
        ];
    });

    return response()->json($results);
});

Route::get('/debug/journal', function () {
    $refId = request('sales_return_id');
    $query = \App\Core\Journal\Journal::with('lines.account');
    
    if ($refId) {
        $query->where('reference_type', 'sales_return')->where('reference_id', $refId);
    }

    return response()->json($query->get());
});



// =============== FINANCE / KAS & BANK ===============
require __DIR__ . '/finance.php';

// =============== SHOPEE OPEN PLATFORM ===============
require __DIR__ . '/shopee.php';

// =============== MEJA KERJA ADMIN (sebelum grup erp/tasks — hindari {task}) ===============
require __DIR__ . '/meja-kerja.php';

// =============== TASK MANAGER ===============
Route::prefix('erp/tasks')->name('tasks.')->group(function () {
    // Kategori (lebih dulu — supaya tidak ke-shadow oleh {task} param)
    Route::patch('categories/reorder', [\App\Modules\Tasks\Controllers\TaskCategoryController::class, 'reorder'])->name('categories.reorder');
    Route::resource('categories', \App\Modules\Tasks\Controllers\TaskCategoryController::class)->except(['show'])->parameters(['categories' => 'category']);

    // Jadwal tugas (dibuka dari papan Tugas saya)
    Route::post('schedules/{schedule}/run-now', [\App\Modules\Tasks\Controllers\TaskScheduleController::class, 'runNow'])->name('schedules.run');
    Route::resource('schedules', \App\Modules\Tasks\Controllers\TaskScheduleController::class)->parameters(['schedules' => 'schedule']);

    // Daftar (table view)
    Route::get('list', [\App\Modules\Tasks\Controllers\TaskController::class, 'list'])->name('list');

    // Subtasks
    Route::post('{task}/subtasks', [\App\Modules\Tasks\Controllers\TaskSubtaskController::class, 'store'])->name('subtasks.store');
    Route::patch('subtasks/{subtask}/toggle', [\App\Modules\Tasks\Controllers\TaskSubtaskController::class, 'toggle'])->name('subtasks.toggle');
    Route::delete('subtasks/{subtask}', [\App\Modules\Tasks\Controllers\TaskSubtaskController::class, 'destroy'])->name('subtasks.destroy');

    // Preferensi kategori per-user (Board)
    Route::post('visible-categories', [\App\Modules\Tasks\Controllers\TaskController::class, 'saveVisibleCategories'])->name('visible_categories.save');

    // Task actions
    Route::patch('{task}/move', [\App\Modules\Tasks\Controllers\TaskController::class, 'move'])->name('move');
    Route::patch('{task}/status', [\App\Modules\Tasks\Controllers\TaskController::class, 'toggleStatus'])->name('status');
    Route::patch('{task}/priority', [\App\Modules\Tasks\Controllers\TaskController::class, 'updatePriority'])->name('priority');
    Route::patch('{task}/description', [\App\Modules\Tasks\Controllers\TaskController::class, 'updateDescription'])->name('description');
    Route::post('{task}/hide', [\App\Modules\Tasks\Controllers\TaskController::class, 'hide'])->name('hide');
    Route::post('{task}/unhide', [\App\Modules\Tasks\Controllers\TaskController::class, 'unhide'])->name('unhide');
    Route::get('{task}/json', [\App\Modules\Tasks\Controllers\TaskController::class, 'showJson'])->name('json');

    // Task links (dokumen terkait, multi)
    Route::post('{task}/links', [\App\Modules\Tasks\Controllers\TaskLinkController::class, 'store'])->name('links.store');
    Route::delete('links/{link}', [\App\Modules\Tasks\Controllers\TaskLinkController::class, 'destroy'])->name('links.destroy');

    // CRUD Task (resource paling akhir)
    Route::get('/', [\App\Modules\Tasks\Controllers\TaskController::class, 'index'])->name('index');
    Route::get('create', [\App\Modules\Tasks\Controllers\TaskController::class, 'create'])->name('create');
    Route::post('/', [\App\Modules\Tasks\Controllers\TaskController::class, 'store'])->name('store');
    Route::get('{task}', [\App\Modules\Tasks\Controllers\TaskController::class, 'show'])->name('show');
    Route::get('{task}/edit', [\App\Modules\Tasks\Controllers\TaskController::class, 'edit'])->name('edit');
    Route::match(['patch', 'put'], '{task}', [\App\Modules\Tasks\Controllers\TaskController::class, 'update'])->name('update');
    Route::delete('{task}', [\App\Modules\Tasks\Controllers\TaskController::class, 'destroy'])->name('destroy');
});

// ═══════════════════════════════════════════════════════════════
// ANALISA MODULE
// ═══════════════════════════════════════════════════════════════
Route::prefix('erp/analisa')->name('analisa.')->group(function () {
    // Paksa hitung ulang seluruh angka Analisa (tombol di tiap halaman). Sengaja POST +
    // back(): ini aksi di halaman index, filternya harus tetap terpasang setelahnya.
    Route::post('hitung-ulang', [\App\Modules\Analysis\Controllers\AnalysisCacheController::class, 'refresh'])
        ->name('hitung-ulang');

    // `export` didaftarkan lebih dulu supaya tidak ke-shadow route {productId}.
    // Segmen terakhir `export` juga dikenali submenu_url_is_action() sehingga
    // unduhan tidak meracuni landing menu Analisa.
    Route::get('waktu-produksi/export', [\App\Modules\Analysis\Controllers\ProductionTimeController::class, 'export'])
        ->name('waktu-produksi.export');
    Route::get('waktu-produksi', [\App\Modules\Analysis\Controllers\ProductionTimeController::class, 'index'])
        ->name('waktu-produksi.index');
    Route::get('waktu-produksi/{productId}', [\App\Modules\Analysis\Controllers\ProductionTimeController::class, 'show'])
        ->whereNumber('productId')->name('waktu-produksi.show');
    Route::post('waktu-produksi/asumsi', [\App\Modules\Analysis\Controllers\ProductionTimeController::class, 'saveAssumptions'])
        ->name('waktu-produksi.assumptions.save');
    Route::post('waktu-produksi/{productId}/pengecualian', [\App\Modules\Analysis\Controllers\ProductionTimeController::class, 'saveExclusions'])
        ->whereNumber('productId')->name('waktu-produksi.exclusions.save');

    // Biaya & Tarif Divisi — penyusun HPP (pool biaya tetap → tarif per detik)
    Route::get ('biaya-divisi',              [\App\Modules\Analysis\Controllers\ProductionCostController::class, 'index'])->name('biaya-divisi.index');
    Route::post('biaya-divisi/komponen',       [\App\Modules\Analysis\Controllers\ProductionCostController::class, 'storeComponent'])->name('biaya-divisi.component.store');
    Route::put('biaya-divisi/komponen/{id}',   [\App\Modules\Analysis\Controllers\ProductionCostController::class, 'updateComponent'])->whereNumber('id')->name('biaya-divisi.component.update');
    Route::delete('biaya-divisi/komponen/{id}',[\App\Modules\Analysis\Controllers\ProductionCostController::class, 'destroyComponent'])->whereNumber('id')->name('biaya-divisi.component.destroy');

    // HPP Produk — dua sub-tab: Ready (diukur dari OP) & Bundle (dirakit dari HPP komponen).
    // `bundle` didaftarkan lebih dulu supaya tidak ke-shadow route {productId}.
    Route::get('hpp/bundle',              [\App\Modules\Analysis\Controllers\ProductHppController::class, 'bundleIndex'])->name('hpp.bundle.index');
    Route::get('hpp/bundle/{productId}',  [\App\Modules\Analysis\Controllers\ProductHppController::class, 'bundleShow'])->whereNumber('productId')->name('hpp.bundle.show');
    // Asumsi Bahan — harga bahan andaian ("kalau akrilik naik jadi sekian"). Didaftarkan
    // sebelum `hpp/{productId}` supaya tidak ke-shadow.
    Route::get('hpp/asumsi',           [\App\Modules\Analysis\Controllers\ProductHppController::class, 'assumptions'])->name('hpp.asumsi.index');
    Route::post('hpp/asumsi',          [\App\Modules\Analysis\Controllers\ProductHppController::class, 'saveAssumption'])->name('hpp.asumsi.save');
    Route::post('hpp/asumsi/massal',   [\App\Modules\Analysis\Controllers\ProductHppController::class, 'bulkAssumption'])->name('hpp.asumsi.bulk');
    Route::delete('hpp/asumsi',        [\App\Modules\Analysis\Controllers\ProductHppController::class, 'clearAssumptions'])->name('hpp.asumsi.clear');
    Route::get('hpp',              [\App\Modules\Analysis\Controllers\ProductHppController::class, 'index'])->name('hpp.index');
    Route::post('hpp/{productId}/biaya-packing', [\App\Modules\Analysis\Controllers\ProductHppController::class, 'savePackingCost'])->whereNumber('productId')->name('hpp.packing-cost.save');
    Route::get('hpp/{productId}',  [\App\Modules\Analysis\Controllers\ProductHppController::class, 'show'])->whereNumber('productId')->name('hpp.show');

    // Kuota Produksi — berapa unit/hari kalau seluruh kapasitas diarahkan ke satu produk
    Route::get ('kuota',                   [\App\Modules\Analysis\Controllers\ProductionQuotaController::class, 'index'])->name('kuota.index');
    Route::post('kuota/slot',              [\App\Modules\Analysis\Controllers\ProductionQuotaController::class, 'saveSlots'])->name('kuota.slots.save');
    Route::post('kuota/dasar-tarif',       [\App\Modules\Analysis\Controllers\ProductionQuotaController::class, 'saveBasis'])->name('kuota.basis.save');
    Route::post('kuota/harga-bahan',       [\App\Modules\Analysis\Controllers\ProductionQuotaController::class, 'saveMaterialBasis'])->name('kuota.bahan.save');
    Route::post('kuota/slot-asumsi',       [\App\Modules\Analysis\Controllers\ProductionQuotaController::class, 'storeVirtualSlot'])->name('kuota.virtual.store');
    Route::delete('kuota/slot-asumsi/{id}',[\App\Modules\Analysis\Controllers\ProductionQuotaController::class, 'destroyVirtualSlot'])->whereNumber('id')->name('kuota.virtual.destroy');
    Route::post('kuota/kecualikan',        [\App\Modules\Analysis\Controllers\ProductionQuotaController::class, 'storeExcludedDate'])->name('kuota.excluded.store');
    Route::delete('kuota/kecualikan/{id}', [\App\Modules\Analysis\Controllers\ProductionQuotaController::class, 'destroyExcludedDate'])->whereNumber('id')->name('kuota.excluded.destroy');

    // Harga Produk — tiga sub-tab (Harga / Afiliasi / Grosir), masing-masing berisi
    // deretan kanal. `afiliasi` & `grosir` didaftarkan lebih dulu supaya tidak ke-shadow
    // route `harga` beserta aksi-aksinya.
    Route::get('harga/afiliasi', [\App\Modules\Analysis\Controllers\ProductPriceController::class, 'afiliasi'])->name('harga.afiliasi');
    Route::get('harga/grosir',   [\App\Modules\Analysis\Controllers\ProductPriceController::class, 'grosir'])->name('harga.grosir');
    Route::get('harga/dropship', [\App\Modules\Analysis\Controllers\ProductPriceController::class, 'dropship'])->name('harga.dropship');
    Route::get('harga/promo',        [\App\Modules\Analysis\Controllers\ProductPriceController::class, 'promo'])->name('harga.promo');
    Route::get('harga/promo/produk', [\App\Modules\Analysis\Controllers\ProductPriceController::class, 'promoProduk'])->name('harga.promo.produk');
    Route::post('harga/promo/aktif', [\App\Modules\Analysis\Controllers\ProductPriceController::class, 'promoAktif'])->name('harga.promo.aktif');
    Route::get('harga',          [\App\Modules\Analysis\Controllers\ProductPriceController::class, 'harga'])->name('harga.index');
    // Tarik harga yang sedang dipegang Jubelio untuk toko kanal ini. Sengaja tombol, bukan
    // otomatis saat halaman dibuka: satu panggilan API per produk.
    Route::post('harga/tarik-marketplace', [\App\Modules\Analysis\Controllers\ProductPriceController::class, 'pullMarketPrices'])->name('harga.tarik');
    Route::post('harga/potongan',         [\App\Modules\Analysis\Controllers\ProductPriceController::class, 'saveComponent'])->name('harga.component.save');
    Route::delete('harga/potongan/{id}',  [\App\Modules\Analysis\Controllers\ProductPriceController::class, 'destroyComponent'])->whereNumber('id')->name('harga.component.destroy');
    Route::post('harga/{productId}',          [\App\Modules\Analysis\Controllers\ProductPriceController::class, 'savePrice'])->whereNumber('productId')->name('harga.save');
    Route::post('harga/dropship/daftar', [\App\Modules\Analysis\Controllers\ProductPriceController::class, 'tambahDaftarDropship'])->name('harga.dropship.daftar');
    Route::delete('harga/{productId}/dropship', [\App\Modules\Analysis\Controllers\ProductPriceController::class, 'keluarkanDaftarDropship'])->whereNumber('productId')->name('harga.dropship.keluar');
    Route::post('harga/{productId}/dropship', [\App\Modules\Analysis\Controllers\ProductPriceController::class, 'saveDropship'])->whereNumber('productId')->name('harga.dropship.save');
    Route::post('harga/{productId}/grosir',   [\App\Modules\Analysis\Controllers\ProductPriceController::class, 'saveGrosir'])->whereNumber('productId')->name('harga.grosir.save');
    Route::post('harga/{productId}/afiliasi', [\App\Modules\Analysis\Controllers\ProductPriceController::class, 'saveAfiliasi'])->whereNumber('productId')->name('harga.afiliasi.save');
    Route::post('harga/{productId}/kirim',    [\App\Modules\Analysis\Controllers\ProductPriceController::class, 'push'])->whereNumber('productId')->name('harga.push');
    // Dari kanal Website: samakan seluruh marketplace dengan harga dasar lalu kirim ke Jubelio.
    Route::post('harga/{productId}/terapkan-marketplace', [\App\Modules\Analysis\Controllers\ProductPriceController::class, 'applyToMarketplaces'])->whereNumber('productId')->name('harga.terapkan');

    // Harga Custom — harga produk yang belum pernah dibuat, dihitung dari ukurannya.
    // Hitung lewat GET supaya hasilnya bisa dibuka ulang dan dibagikan apa adanya.
    Route::get ('harga-custom',                                 [\App\Modules\Analysis\Controllers\CustomPriceController::class, 'index'])->name('harga-custom.index');
    Route::get ('harga-custom/pesanan',                         [\App\Modules\Analysis\Controllers\CustomPriceController::class, 'pesanan'])->name('harga-custom.pesanan');
    Route::post('harga-custom/pesanan',                         [\App\Modules\Analysis\Controllers\CustomPriceController::class, 'simpanPesanan'])->name('harga-custom.pesanan.simpan');
    Route::get ('harga-custom/faktor-waktu',                    [\App\Modules\Analysis\Controllers\CustomPriceController::class, 'factors'])->name('harga-custom.faktor');
    Route::post('harga-custom/faktor-waktu',                    [\App\Modules\Analysis\Controllers\CustomPriceController::class, 'saveFactors'])->name('harga-custom.faktor.save');
    Route::post('harga-custom/faktor-waktu/sampel',             [\App\Modules\Analysis\Controllers\CustomPriceController::class, 'storeSample'])->name('harga-custom.sampel.store');
    Route::post('harga-custom/faktor-waktu/sampel/{id}/coret',  [\App\Modules\Analysis\Controllers\CustomPriceController::class, 'toggleSample'])->whereNumber('id')->name('harga-custom.sampel.toggle');
    Route::delete('harga-custom/faktor-waktu/sampel/{id}',      [\App\Modules\Analysis\Controllers\CustomPriceController::class, 'destroySample'])->whereNumber('id')->name('harga-custom.sampel.destroy');
    Route::get ('harga-custom/pengaturan',                      [\App\Modules\Analysis\Controllers\CustomPriceController::class, 'settings'])->name('harga-custom.pengaturan');
    Route::post('harga-custom/pengaturan',                      [\App\Modules\Analysis\Controllers\CustomPriceController::class, 'saveSettings'])->name('harga-custom.pengaturan.save');
    Route::post('harga-custom/pengaturan/harga',                [\App\Modules\Analysis\Controllers\CustomPriceController::class, 'saveDefaults'])->name('harga-custom.pengaturan.harga');
    Route::post('harga-custom/pengaturan/isian',                [\App\Modules\Analysis\Controllers\CustomPriceController::class, 'saveFormDefault'])->name('harga-custom.pengaturan.isian');
    Route::post('harga-custom/pengaturan/bahan',               [\App\Modules\Analysis\Controllers\CustomPriceController::class, 'saveMaterials'])->name('harga-custom.pengaturan.bahan');

    // Kalender Produksi — sebaran waktu satu hari per mesin & operator
    Route::get('kalender', [\App\Modules\Analysis\Controllers\ProductionCalendarController::class, 'index'])->name('kalender.index');
    Route::post('kalender/henti-mesin',        [\App\Modules\Analysis\Controllers\ProductionCalendarController::class, 'storeDowntime'])->name('kalender.downtime.store');
    Route::delete('kalender/henti-mesin/{id}', [\App\Modules\Analysis\Controllers\ProductionCalendarController::class, 'destroyDowntime'])->whereNumber('id')->name('kalender.downtime.destroy');
});

// ── PWA Karyawan (`/me/*`) — aplikasi mobile karyawan ────────────────
// Tidak lewat EnsureMenuAccess (hanya cek path erp/*). Auth + karyawan via middleware 'karyawan'.
// Alamat pendek layar HP kamera packing (erp.noudakrilik.com/packing). Login & izin tetap dicek di tujuan.
Route::redirect('/packing', '/erp/pos/fulfillment/meja-packing/kamera')->name('packing.pendek');
// Service worker PWA Kamera Packing (publik, scope halaman meja-packing). Lihat resources/pwa/packing-sw.js.
Route::get('/packing-sw.js', fn () => response(file_get_contents(resource_path('pwa/packing-sw.js')), 200, [
    'Content-Type'           => 'application/javascript; charset=utf-8',
    'Service-Worker-Allowed' => '/erp/pos/fulfillment/meja-packing/',
    'Cache-Control'          => 'no-cache, must-revalidate',
]))->name('packing.sw');

/*
 | PWA CRM (`/cs`) — aplikasi chat CS di HP.
 |
 | Prefix SENGAJA di luar `/erp`: scope service worker mengikuti prefix URL, dan
 | mendaftarkannya di bawah `/erp` akan membuat satu service worker menguasai
 | seluruh ERP desktop. Data chatnya sendiri tetap dipanggil dari `erp/crm/*`
 | yang sama dengan Inbox desktop — lihat EnsureMenuAccess untuk jalan lewat
 | pemegang flag `pwa_crm`.
 */
Route::prefix('cs')->name('cs.')->group(function () {
    // Publik: halaman offline (fallback service worker saat jaringan mati).
    Route::view('/offline', 'cs.offline')->name('offline');

    // Service worker dilayani via route (bukan file fisik) agar scope = /cs/
    // tanpa direktori public/cs yang akan membayangi route di bawah ini.
    Route::get('/sw.js', function () {
        return response(file_get_contents(resource_path('pwa/cs-sw.js')), 200, [
            'Content-Type'           => 'application/javascript; charset=utf-8',
            'Service-Worker-Allowed' => '/cs/',
            'Cache-Control'          => 'no-cache, must-revalidate',
        ]);
    })->name('sw');

    Route::middleware('crm.pwa')->group(function () {
        Route::get('/notifikasi', [\App\Http\Controllers\Cs\ShellController::class, 'notifikasi'])->name('notifikasi');
        Route::get('/profil',     [\App\Http\Controllers\Cs\ShellController::class, 'profil'])->name('profil');

        // Foto nota → Kotak Nota di ERP (hanya akun ber-akses Pembelian/Pengeluaran).
        Route::get('/nota',                [\App\Http\Controllers\KotakNotaController::class, 'pwaIndex'])->name('nota');
        Route::post('/nota',               [\App\Http\Controllers\KotakNotaController::class, 'pwaStore'])->name('nota.store');
        Route::get('/nota/{lampiran}',     [\App\Http\Controllers\KotakNotaController::class, 'pwaGambar'])->whereNumber('lampiran')->name('nota.gambar');
        Route::delete('/nota/{lampiran}',  [\App\Http\Controllers\KotakNotaController::class, 'pwaDestroy'])->whereNumber('lampiran')->name('nota.destroy');

        // Galeri: foto & video produk langsung ke shared folder Synology (izin crm.galeri).
        Route::prefix('galeri')->name('galeri')->controller(\App\Modules\Galeri\Controllers\GaleriController::class)->group(function () {
            Route::get ('/',           'index');
            Route::get ('/folder',     'folder')->name('.folder');
            Route::get ('/thumb',      'thumb')->name('.thumb');
            Route::get ('/berkas',     'berkas')->name('.berkas');
            Route::post('/folder',     'buatFolder')->name('.folder.store');
            Route::post('/ganti-nama', 'gantiNama')->name('.ganti-nama');
            Route::post('/pindah',     'pindah')->name('.pindah');
            Route::post('/hapus',      'hapus')->name('.hapus');
            Route::post('/tautkan',    'tautkan')->name('.tautkan');
            Route::post('/foto-utama', 'fotoUtama')->name('.foto-utama');
            Route::post('/unggah',     'unggah')->name('.unggah');
        });

        // Kotak Porto: foto/video dari galeri HP (utuh) menunggu dilampirkan ke kartu Meja di laptop.
        Route::prefix('porto')->name('porto')->controller(\App\Modules\Galeri\Controllers\PortoController::class)->group(function () {
            Route::get ('/',               'index');
            Route::post('/unggah',         'unggah')->name('.unggah');
            Route::delete('/{kotak}',      'hapus')->whereNumber('kotak')->name('.hapus');
            Route::get ('/{kotak}/thumb',  'thumb')->whereNumber('kotak')->name('.thumb');
            Route::get ('/{kotak}/berkas', 'berkas')->whereNumber('kotak')->name('.berkas');
        });

        // Penampil PDF lampiran chat; berkasnya disimpan service worker di HP.
        Route::get('/lampiran/{attachment}',        [\App\Modules\CRM\Controllers\CrmInboxController::class, 'pwaLampiran'])->whereNumber('attachment')->name('lampiran');
        Route::get('/lampiran/{attachment}/berkas', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'pwaLampiranBerkas'])->whereNumber('attachment')->name('lampiran.berkas');

        // Daftar chat & satu percakapan: datanya dari CrmInboxController yang
        // sama dengan Inbox desktop, hanya viewnya yang berbeda.
        Route::get('/', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'pwaDaftar'])->name('chat');
        // Berdiri PALING BAWAH: '{conversation}' akan menangkap 'notifikasi' &
        // 'profil' sebagai id percakapan kalau didaftarkan lebih dulu.
        Route::get('/{conversation}', [\App\Modules\CRM\Controllers\CrmInboxController::class, 'pwaThread'])
            ->whereNumber('conversation')->name('thread');
    });
});

// ─── Aplikasi Mitra (PWA partner dropship) ───
// Di luar /erp supaya scope service worker-nya tak menguasai ERP, dan akun role 'mitra'
// memang tak punya pintu ERP (EnsureMenuAccess menolaknya).
Route::prefix('mitra')->name('mitra.')->group(function () {
    Route::view('/offline', 'mitra.offline')->name('offline');
    Route::get('/sw.js', function () {
        return response(file_get_contents(resource_path('pwa/mitra-sw.js')), 200, [
            'Content-Type'           => 'application/javascript; charset=utf-8',
            'Service-Worker-Allowed' => '/mitra/',
            'Cache-Control'          => 'no-cache, must-revalidate',
        ]);
    })->name('sw');

    Route::middleware('mitra')->group(function () {
        Route::get('/',        [\App\Http\Controllers\Mitra\MitraAppController::class, 'beranda'])->name('beranda');
        Route::get('/katalog', [\App\Http\Controllers\Mitra\MitraAppController::class, 'katalog'])->name('katalog');
        Route::get('/pesanan', [\App\Http\Controllers\Mitra\MitraAppController::class, 'pesanan'])->name('pesanan');
        Route::get('/laporan', [\App\Http\Controllers\Mitra\MitraAppController::class, 'laporan'])->name('laporan');
        Route::get('/tagihan', [\App\Http\Controllers\Mitra\MitraAppController::class, 'tagihan'])->name('tagihan');
        Route::post('/setoran', [\App\Http\Controllers\Mitra\MitraAppController::class, 'setor'])->name('setoran');
        Route::get('/setoran/{id}/bukti', [\App\Http\Controllers\Mitra\MitraAppController::class, 'buktiSetoran'])->whereNumber('id')->name('setoran.bukti');
    });
});

Route::prefix('me')->name('me.')->group(function () {
    // Publik (belum login): self-register + halaman offline (fallback service worker)
    Route::get ('/register',       [\App\Http\Controllers\Me\RegisterController::class, 'show'])->name('register');
    Route::post('/register/check', [\App\Http\Controllers\Me\RegisterController::class, 'check'])->name('register.check');
    Route::post('/register',       [\App\Http\Controllers\Me\RegisterController::class, 'register'])->name('register.submit');
    Route::view('/offline', 'me.offline')->name('offline');

    // Service worker dilayani via route (bukan file fisik) agar scope = /me/ tanpa
    // direktori public/me yang akan membayangi route ini.
    Route::get('/sw.js', function () {
        return response(file_get_contents(resource_path('pwa/sw.js')), 200, [
            'Content-Type'           => 'application/javascript; charset=utf-8',
            'Service-Worker-Allowed' => '/me/',
            'Cache-Control'          => 'no-cache, must-revalidate',
        ]);
    })->name('sw');

    // Area karyawan (login + role user + karyawan_id)
    Route::middleware('karyawan')->group(function () {
        Route::get('/',        [\App\Http\Controllers\Me\HomeController::class, 'index'])->name('home');
        Route::get('/absensi', [\App\Http\Controllers\Me\AbsensiController::class, 'index'])->name('absensi');
        Route::get('/cuti-sp', [\App\Http\Controllers\Me\CutiSpController::class, 'index'])->name('cuti');

        // Pengajuan izin (karyawan)
        Route::get ('/izin',        [\App\Http\Controllers\Me\IzinController::class, 'index'])->name('izin');
        Route::get ('/izin/create', [\App\Http\Controllers\Me\IzinController::class, 'create'])->name('izin.create');
        Route::post('/izin',        [\App\Http\Controllers\Me\IzinController::class, 'store'])->name('izin.store');

        // Profil (hub: Data Pribadi, Cuti & SP, Slip)
        Route::get ('/profil',      [\App\Http\Controllers\Me\ProfileController::class, 'index'])->name('profil');
        Route::get ('/profil/edit', [\App\Http\Controllers\Me\ProfileController::class, 'edit'])->name('profil.edit');
        Route::post('/profil',      [\App\Http\Controllers\Me\ProfileController::class, 'update'])->name('profil.update');
        Route::view('/peraturan',   'me.peraturan')->name('peraturan');

        // Web Push (notifikasi PWA)
        Route::post('/push/subscribe',   [\App\Http\Controllers\Me\PushSubscriptionController::class, 'store'])->name('push.subscribe');
        Route::post('/push/unsubscribe', [\App\Http\Controllers\Me\PushSubscriptionController::class, 'destroy'])->name('push.unsubscribe');
        Route::post('/push/test',        [\App\Http\Controllers\Me\PushSubscriptionController::class, 'test'])->name('push.test');

        // Slip gaji (karyawan) — hanya periode finalized
        Route::get('/slip',      [\App\Http\Controllers\Me\SlipController::class, 'index'])->name('slip');
        Route::get('/slip/{id}', [\App\Http\Controllers\Me\SlipController::class, 'show'])->name('slip.show');
    });
});
