<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use App\Modules\CRM\Support\BelumDibaca;
use Illuminate\Support\Facades\View;
use App\Modules\Production\Models\Department;
use App\Modules\SDM\Models\FingerprintLog;
use App\Modules\SDM\Observers\FingerprintLogObserver;
use App\Models\InventoryLedger;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Models\SalesAdvance;
use App\Modules\Production\Observers\SalesAdvanceObserver;
use App\Models\ProductPrice;
use App\Models\SalesInvoice;
use App\Modules\Payment\Observers\PaymentLinkDocumentObserver;
use App\Modules\Marketplace\Jubelio\Observers\InventoryLedgerObserver as JubelioInventoryLedgerObserver;
use App\Modules\Marketplace\Jubelio\Observers\ProductPriceObserver as JubelioProductPriceObserver;
use App\Modules\Marketplace\Jubelio\Observers\StockReservationObserver as JubelioStockReservationObserver;
use App\Core\Inventory\StockReservation;
use App\Modules\CRM\Observers\CrmSalesDeliveryObserver;
use App\Modules\CRM\Observers\CrmSalesOrderObserver;
use App\Modules\CRM\Support\CrmRuntimeConfig;
use App\Modules\Sales\Models\SalesDelivery;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Memoized per-request (soRows/warrantyRows). Singleton agar controller & partial
        // tab (badge jumlah) berbagi instance → tidak query dobel.
        $this->app->singleton(\App\Modules\POS\Services\FulfillmentReadinessService::class);
        // Cache paparan kredit mitra per request (penanda kartu Pemrosesan) — lihat MitraDropshipService.
        $this->app->singleton(\App\Modules\Sales\Services\MitraDropshipService::class);

        // Peta gambar produk web untuk kartu packing — dimuat sekali per permintaan.
        $this->app->scoped(\App\Modules\POS\Services\GambarProdukService::class);

        // Pemakai alat tempel stiker (Desain/Assembling) — dicek banyak kartu Proses Produksi sekali buka.
        $this->app->scoped(\App\Modules\Production\Services\AlatTempelService::class);

        // Resep bahan berjenjang di-memo per-request. Singleton karena satu halaman bisa
        // memakainya lewat beberapa jalan sekaligus (HPP Ready, HPP Bundle, Harga Produk),
        // dan menyusun resepnya jauh lebih mahal daripada membacanya.
        $this->app->singleton(\App\Modules\Analysis\Services\MaterialRecipeService::class);

        // Sidik jari data Analisa dihitung sekali per permintaan. Tanpa ini tiap service
        // memegang salinannya sendiri dan cap-nya diambil berulang — terukur 31 query
        // dikali jumlah service, untuk jawaban yang sama persis.
        $this->app->scoped(\App\Modules\Analysis\Support\AnalysisCache::class);
    }

    public function boot(): void
    {
        \Carbon\Carbon::setLocale('id');

        /*
         * Rem per IP endpoint PIN toko online. Etalase memanggil ERP dari server Cloudflare,
         * jadi $request->ip() = IP server etalase untuk SEMUA pembeli — `throttle:5,1` biasa
         * menjadi jatah bersama dan satu pembeli mengunci yang lain ("Too Many Attempts",
         * 9 Nov 2026). Etalase meneruskan IP pembeli di X-Client-IP; tanpa header itu
         * (pemanggil lain) kembali ke IP biasa. Memalsukan header tak memberi apa-apa:
         * endpoint-nya tetap butuh kunci rahasia etalase.
         */
        $ipPembeli = function (\Illuminate\Http\Request $r): string {
            $ip = trim((string) $r->header('X-Client-IP'));
            return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : (string) $r->ip();
        };
        foreach (['toko-pin-minta' => 5, 'toko-pin-simpan' => 10, 'toko-lookup' => 8, 'toko-profile' => 8, 'toko-pin-status' => 30] as $nama => $perMenit) {
            \Illuminate\Support\Facades\RateLimiter::for($nama, fn (\Illuminate\Http\Request $r) =>
                \Illuminate\Cache\RateLimiting\Limit::perMinute($perMenit)->by($nama . '|' . $ipPembeli($r)));
        }

        // Pengaturan CRM yang bisa diubah lewat layar (saklar jangan-kirim, daftar
        // putih penerima, jam toko, masa simpan lampiran) disiram ke atas
        // config('crm.*') — supaya seluruh modul tetap punya SATU sumber bacaan.
        CrmRuntimeConfig::apply();

        View::composer('layouts.erp', function ($view) {
            $view->with('sidebarDepartments',
                Department::where('is_active', true)
                    ->where('type', 'produksi')
                    ->orderBy('name')
                    ->get()
            );

            /*
             * Lencana chat belum dibaca di menu CRM. Satu COUNT beriindeks per
             * halaman — dan hanya dihitung kalau menunya memang tampil, supaya
             * akun yang tak punya akses CRM tidak membayar kueri untuk sesuatu
             * yang tak pernah ia lihat.
             */
            $view->with('crmBelumDibaca', should_show_menu_group('crm')
                ? BelumDibaca::untuk(auth()->user())
                : 0);

            $view->with('jumlahDaftarPekerjaan', should_show_menu_group('tasks')
                ? app(\App\Modules\Tasks\MejaKerja\MejaKerjaService::class)->jumlahDaftarPekerjaan(auth()->user())
                : 0);
        });

        FingerprintLog::observe(FingerprintLogObserver::class);
        // DP/uang muka di-post (channel apa pun) → auto-buat OP preorder.
        SalesAdvance::observe(SalesAdvanceObserver::class);
        // Perubahan stok (pembelian, SJ, penyesuaian, transfer, produksi) → tandai produk
        // untuk didorong ke Jubelio (push via cron, bukan HTTP di sini).
        InventoryLedger::observe(JubelioInventoryLedgerObserver::class);
        // Reservasi SO non-marketplace (dibuat saat SO dikonfirmasi, tak menggerakkan ledger)
        // → tandai produk agar "stok Jubelio" (= fisik − dipesan non-MP) didorong ulang.
        StockReservation::observe(JubelioStockReservationObserver::class);
        // Perubahan harga produk → tandai untuk push harga ke Jubelio (Fase 3).
        ProductPrice::observe(JubelioProductPriceObserver::class);
        // SO/Invoice di-void atau dihapus → tautan bayar Midtrans-nya dimatikan
        // (di ERP maupun di Midtrans, supaya VA/QRIS yang terbit tak bisa dibayar lagi).
        SalesOrder::observe(PaymentLinkDocumentObserver::class);
        SalesInvoice::observe(PaymentLinkDocumentObserver::class);

        // Notifikasi WhatsApp ke pelanggan. Yang diamati kolomnya, bukan controller-nya:
        // pembayaran bisa masuk lewat kasir, faktur, link Midtrans, atau checkout web,
        // dan resi bisa datang dari booking Jubelio maupun diketik tangan.
        SalesOrder::observe(CrmSalesOrderObserver::class);
        SalesDelivery::observe(CrmSalesDeliveryObserver::class);

        // CRM Tahap 3: label chat mengikuti tahapan pesanan yang tertaut.
        foreach ([
            SalesOrder::class,
            SalesAdvance::class,
            SalesDelivery::class,
            \App\Modules\Production\Models\ProductionOrder::class,
            \App\Modules\Marketplace\Jubelio\Models\JubelioOrderLink::class,
        ] as $model) {
            $model::observe(\App\Modules\CRM\Observers\CrmLabelPesananObserver::class);
        }

        // Tautan pesanan dari sisi chat: chat baru dikenali / pesan menyebut nomor pesanan.
        \App\Modules\CRM\Models\CrmConversation::observe(\App\Modules\CRM\Observers\CrmTautanPesananObserver::class);
        \App\Modules\CRM\Models\CrmMessage::observe(\App\Modules\CRM\Observers\CrmTautanPesananObserver::class);

        // Chat Lead langsung tertaut begitu nomornya disimpan di master pelanggan.
        \App\Models\Customer::observe(\App\Modules\CRM\Observers\CrmCustomerObserver::class);
        // Nomor + nama sama dengan pelanggan lama → langsung digabung (CustomerMergeService).
        \App\Models\Customer::observe(\App\Observers\CustomerMergeObserver::class);

        /*
         * Titipan "kabari kalau stoknya ada". Dua model, karena stok yang bisa
         * DIJANJIKAN berubah oleh keduanya: ledger (barang masuk/keluar) dan
         * reservasi (SO batal → barang bebas lagi).
         */
        InventoryLedger::observe(\App\Modules\CRM\Observers\StokTitipanObserver::class);
        StockReservation::observe(\App\Modules\CRM\Observers\StokTitipanObserver::class);
    }
}
