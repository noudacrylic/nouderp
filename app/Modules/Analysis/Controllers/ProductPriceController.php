<?php

namespace App\Modules\Analysis\Controllers;

use App\Core\Inventory\Product;
use App\Http\Controllers\Controller;
use App\Modules\Analysis\Models\PriceChannelFeeComponent;
use App\Modules\Analysis\Models\ProductChannelPrice;
use App\Modules\Analysis\Services\BasePriceRolloutService;
use App\Modules\Analysis\Services\ChannelPricingService;
use App\Modules\Analysis\Support\HargaKanal;
use App\Modules\Analysis\Support\PricingMath;
use App\Modules\Marketplace\Jubelio\Models\JubelioStorePrice;
use App\Modules\Marketplace\Jubelio\Services\JubelioProductSyncService;
use App\Modules\Marketplace\Shopee\Models\ShopeeItem;
use App\Modules\Marketplace\Shopee\Models\ShopeeShop;
use App\Modules\Marketplace\Shopee\Services\ShopeeHargaService;
use App\Modules\Marketplace\Shopee\Services\ShopeeKatalogService;
use App\Modules\Sales\Services\PromotionService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Analisa ▸ Harga Produk — empat sub-tab, tiap sub-tab punya deretan kanal.
 *
 *   Harga    berapa untungnya kalau dijual sekian di kanal ini (dan tombol untuk
 *            benar-benar memberlakukan harganya)
 *   Afiliasi berapa untungnya kalau ikut program afiliasi, dan harus naik ke berapa
 *            supaya untungnya kembali seperti semula
 *   Grosir   berapa untungnya kalau minimum beli sekian diberi harga sekian
 *   Promo    berapa untungnya kalau didiskon — sebagai satu transaksi utuh (keranjang)
 *            maupun per produk, lengkap dengan batas diskon sebelum rugi
 *
 * Dipisah per skenario dulu baru per kanal — bukan sebaliknya — karena yang dibandingkan
 * saat menetapkan harga adalah kanalnya: "kalau di Shopee sekian, di Tokopedia jadi berapa".
 *
 * Halaman ini TIDAK PERNAH menjurnal apa pun. Satu-satunya hal yang keluar dari sini adalah
 * harga: ke master produk (kanal Website) atau ke toko marketplace lewat Jubelio.
 */
class ProductPriceController extends Controller
{
    public function __construct(protected ChannelPricingService $pricing) {}

    public function harga(Request $request)
    {
        return $this->render($request, 'harga');
    }

    public function afiliasi(Request $request)
    {
        return $this->render($request, 'afiliasi');
    }

    public function grosir(Request $request)
    {
        return $this->render($request, 'grosir');
    }

    /**
     * Harga dropship STANDAR — harga beli partner dropship (Sales ▸ Mitra Dropship) untuk
     * semua partner, kecuali partner yang diberi harga khusus di halaman mitranya.
     *
     * Dibaca dari dua sisi: untung Noud (harga dropship − HPP, tanpa potongan kanal karena
     * partner yang menanggung potongan marketplace) dan untung partner bila ia menjual di
     * harga saran setelah potongan Shopee. Saran bisa diisi sendiri (harga Noud sengaja dibuat
     * lebih mahal dari partner); kosong = ikut harga Shopee Noud. Potongan memakai potongan
     * NYATA toko Shopee Noud bila datanya cukup, kecuali sedang memakai andaian.
     *
     * Yang tampil bawaan hanya DAFTAR DROPSHIP: produk yang punya baris kanal `dropship`,
     * walau harganya masih kosong. Partner tetap hanya melihat yang sudah berharga.
     */
    public function dropship(Request $request)
    {
        $shopee = $this->pricing->channel('shopee');
        abort_if(!$shopee, 404, 'Kanal Shopee belum dikonfigurasi.');
        $shopee = $this->withFeeAssumption($request, $shopee);
        if ($shopee['fee_mode'] === 'dasar' && ($real = $shopee['fee_real'])) {
            $shopee['fee'] = ['percent' => $real['percent'], 'fixed' => $real['fixed'], 'preorder' => (float) ($real['preorder'] ?? 0)];
            $shopee['fee_mode'] = 'real';
        }
        $persen = (float) $shopee['fee']['percent'];
        $tetap  = (float) $shopee['fee']['fixed'];

        $daftar = ProductChannelPrice::where('channel', \App\Modules\Sales\Services\MitraDropshipService::KANAL_STANDAR)
            ->pluck('price', 'product_id');
        $standar = $daftar->filter(fn ($v) => (float) $v > 0);
        $saran = ProductChannelPrice::where('channel', \App\Modules\Sales\Services\MitraDropshipService::KANAL_STANDAR)
            ->where('saran_jual', '>', 0)->pluck('saran_jual', 'product_id');
        $sisih = ProductChannelPrice::where('channel', \App\Modules\Sales\Services\MitraDropshipService::KANAL_STANDAR)
            ->where('disisihkan', '>', 0)->pluck('disisihkan', 'product_id');

        $rows = $this->pricing->rows('shopee', $this->hppFilters(), null, $shopee['fee'])
            ->map(function ($r) use ($daftar, $standar, $saran, $sisih, $persen, $tetap) {
                $harga = isset($standar[$r['product']['id']]) ? (float) $standar[$r['product']['id']] : null;

                $saranIsi = isset($saran[$r['product']['id']]) ? (float) $saran[$r['product']['id']] : null;
                // Produk tanpa harga kanal Shopee: harga dasar kini harga pembeli langsung
                // (lebih murah), jadi harga jual partner diambil dari rumus harga Shopee.
                $hargaShopee = $r['price_source'] === 'dasar' ? ($r['price_rumus'] ?? $r['price']) : $r['price'];

                return $r + [
                    'dropship' => $harga,
                    'saran'    => $saranIsi,
                    'disisihkan' => isset($sisih[$r['product']['id']]) ? (float) $sisih[$r['product']['id']] : null,
                    'terdaftar' => $daftar->has($r['product']['id']),
                    'noud'     => PricingMath::scenario($r['hpp'], $harga, 0, 0),
                    'partner'  => PricingMath::scenario($harga, $harga === null ? null : ($saranIsi ?? $hargaShopee), $r['fee_percent'] ?? $persen, $tetap),
                ];
            });

        if ($search = trim((string) $request->input('search', ''))) {
            $rows = $rows->filter(fn ($r) => stripos((string) $r['product']['name'], $search) !== false
                || stripos((string) $r['product']['sku'], $search) !== false);
        }
        $tampil = in_array($request->input('tampil'), ['daftar', 'ada', 'kosong', 'luar'], true)
            ? $request->input('tampil') : 'daftar';
        $rows = $rows->filter(fn ($r) => match ($tampil) {
            'ada'    => $r['dropship'] !== null,
            'kosong' => $r['terdaftar'] && $r['dropship'] === null,
            'luar'   => !$r['terdaftar'],
            default  => $r['terdaftar'],
        });
        // Hasil pencarian di luar daftar bisa dimasukkan sekaligus (lintas halaman).
        $idHasilCari = $tampil === 'luar' && $search !== '' ? $rows->pluck('product.id')->all() : [];

        $sort = $request->input('sort', 'nama');
        $rows = match ($sort) {
            'noud'    => $rows->sortBy(fn ($r) => $r['noud']['markup_percent'] ?? PHP_INT_MAX),
            'partner' => $rows->sortBy(fn ($r) => $r['partner']['margin_percent'] ?? PHP_INT_MAX),
            default   => $rows->sortBy(fn ($r) => $r['product']['name']),
        };

        $perPage = per_page_size();
        $page    = LengthAwarePaginator::resolveCurrentPage();
        $rows    = new LengthAwarePaginator($rows->forPage($page, $perPage)->values(), $rows->count(), $perPage, $page,
            ['path' => $request->url(), 'query' => $request->query()]);

        return view('erp.analisa.harga.dropship', [
            'rows'   => $rows,
            'shopee' => $shopee,
            'sort'   => $sort,
            'tampil' => $tampil,
            'jumlahStandar' => $standar->count(),
            'jumlahDaftar'  => $daftar->count(),
            'idHasilCari'   => $idHasilCari,
        ]);
    }

    /** Masukkan produk ke daftar dropship, harganya menyusul. Harga yang sudah ada tak disentuh. */
    public function tambahDaftarDropship(Request $request)
    {
        $data = $request->validate(['product_ids' => 'required|array|max:500', 'product_ids.*' => 'integer|exists:products,id']);

        $baru = 0;
        foreach (array_unique($data['product_ids']) as $pid) {
            $baru += ProductChannelPrice::firstOrCreate(
                ['product_id' => $pid, 'channel' => \App\Modules\Sales\Services\MitraDropshipService::KANAL_STANDAR],
            )->wasRecentlyCreated ? 1 : 0;
        }

        return back()->with('success', "{$baru} produk masuk daftar dropship. Isi harganya supaya tampil ke partner.");
    }

    public function keluarkanDaftarDropship(int $productId)
    {
        $product = Product::findOrFail($productId);
        ProductChannelPrice::where('product_id', $productId)
            ->where('channel', \App\Modules\Sales\Services\MitraDropshipService::KANAL_STANDAR)->delete();

        return back()->with('success', "{$product->name} dikeluarkan dari daftar dropship.");
    }

    public function saveDropship(Request $request, int $productId)
    {
        $request->validate(['price' => 'nullable|string', 'saran_jual' => 'nullable|string', 'disisihkan' => 'nullable|string']);
        $product = Product::findOrFail($productId);
        $price   = $this->rupiah($request->input('price'));
        if ($price !== null && $price <= 0) {
            $price = null;
        }
        $isiSaran = [];
        if ($request->has('saran_jual')) {
            $nilai = $this->rupiah($request->input('saran_jual'));
            $isiSaran = ['saran_jual' => $nilai > 0 ? $nilai : null];
        }
        // Rupiah per barang yang disisihkan partner (Lampiran C perjanjian) — ditagih di luar faktur.
        if ($request->has('disisihkan')) {
            $nilai = $this->rupiah($request->input('disisihkan'));
            $isiSaran['disisihkan'] = $nilai > 0 ? $nilai : null;
        }

        ProductChannelPrice::updateOrCreate(
            ['product_id' => $productId, 'channel' => \App\Modules\Sales\Services\MitraDropshipService::KANAL_STANDAR],
            ['price' => $price] + $isiSaran,
        );

        return back()->with('success', $price === null
            ? "Harga dropship {$product->name} dihapus — produk ini tidak lagi ditawarkan ke partner (kecuali yang punya harga khusus)."
            : "Harga dropship {$product->name} disimpan: " . $this->format($price) . '. Berlaku untuk pesanan partner berikutnya.');
    }

    /**
     * Simulasi promo — keranjang belanja andaian: tambah produk, beri diskon, lihat untungnya.
     *
     * Berhitung di sisi peramban supaya angkanya berubah sambil diketik; rumusnya kembar
     * dengan PricingMath di server (lihat _promo-hitung.blade.php).
     *
     * Overhead packing SENGAJA tidak dikurangi walau keranjang berisi banyak barang. Itu
     * keputusan pemilik: ongkos membungkus dianggap sudah selesai dihitung di HPP. Efeknya
     * simulasi sedikit lebih pesimistis untuk pesanan banyak barang — arah yang aman.
     */
    public function promo(Request $request)
    {
        $channels = $this->pricing->channels();
        $key      = $channels->has($request->input('kanal')) ? $request->input('kanal') : $channels->keys()->first();
        $channel  = $this->withFeeAssumption($request, $channels->get($key));

        return view('erp.analisa.harga.promo', [
            'tab'      => 'promo',
            'channels' => $channels,
            'channel'  => $channel,
            'katalog'  => $this->pricing->rows($key, $this->hppFilters(), null, $channel['fee'])
                ->filter(fn ($r) => $r['hpp'] !== null || $r['price'] !== null)
                ->map(fn ($r) => [
                    'id'    => $r['product']['id'],
                    'sku'   => $r['product']['sku'],
                    'nama'  => $r['product']['name'],
                    'hpp'   => $r['hpp'],
                    'harga' => $r['price'],
                    // Biaya pre-order hanya untuk produk preorder — keranjang menghitungnya per baris.
                    'po'    => $r['product']['sale_type'] === 'preorder' ? (float) ($channel['fee']['preorder'] ?? 0) : 0.0,
                ])->values(),
        ]);
    }

    /** Sisi kedua simulasi: satu baris per produk, "kalau didiskon sekian, untungnya tinggal berapa". */
    public function promoProduk(Request $request)
    {
        $channels = $this->pricing->channels();
        $key      = $channels->has($request->input('kanal')) ? $request->input('kanal') : $channels->keys()->first();
        $channel  = $this->withFeeAssumption($request, $channels->get($key));

        $diskon  = (float) str_replace(',', '.', (string) $request->input('diskon', 0));
        $percent = (float) $channel['fee']['percent'];
        $fixed   = (float) $channel['fee']['fixed'];

        $rows = $this->arrange($request, $this->pricing->rows($key, $this->hppFilters(), null, $channel['fee']));

        $rows->getCollection()->transform(function ($row) use ($diskon, $percent, $fixed) {
            $harga = $row['price'];
            $net   = $harga === null ? null : $harga * (1 - $diskon / 100);
            // Produk preorder membawa persen potongannya sendiri (+ biaya pre-order andaian).
            $pct   = $row['fee_percent'] ?? $percent;

            $row['harga_diskon'] = $net;
            $row['setelah']      = PricingMath::scenario($row['hpp'], $net, $pct, $fixed);
            // Batas amannya: didiskon lebih dari ini, transaksinya rugi.
            $row['diskon_maks']  = PricingMath::maxDiscountPercent($row['hpp'], $harga, $pct, $fixed);

            return $row;
        });

        return view('erp.analisa.harga.promo-produk', [
            // Kunci tab-nya sendiri supaya pill kanal tetap mendarat di tampilan per-produk,
            // bukan melompat balik ke keranjang.
            'tab'      => 'promo-produk',
            'channels' => $channels,
            'channel'  => $channel,
            'rows'     => $rows,
            'diskon'   => $diskon,
            'sort'     => $request->input('sort', 'markup'),
        ]);
    }

    /**
     * Diskon dari promo yang BENAR-BENAR aktif, untuk isi keranjang simulasi.
     *
     * Memakai PromotionService yang sama dengan penjualan sungguhan — supaya yang diuji di
     * sini promo yang beneran jalan, bukan angka karangan yang kebetulan mirip.
     */
    public function promoAktif(Request $request, PromotionService $promotions)
    {
        $data = $request->validate([
            'items'            => 'array',
            'items.*.product_id' => 'required|integer',
            'items.*.qty'        => 'required|numeric|min:0',
            'items.*.unit_price' => 'required|numeric|min:0',
            'shipping'         => 'nullable|numeric|min:0',
            'voucher'          => 'nullable|string|max:64',
        ]);

        $items    = $data['items'] ?? [];
        $subtotal = collect($items)->sum(fn ($i) => $i['qty'] * $i['unit_price']);

        $hasil = $promotions->resolve([
            'items'          => $items,
            'subtotal'       => $subtotal,
            'shipping_gross' => (float) ($data['shipping'] ?? 0),
            'voucher_code'   => $data['voucher'] ?? null,
        ]);

        return response()->json([
            // `item_discounts` dikunci product_id; diskonnya nilai TOTAL untuk baris itu.
            'items'    => collect($hasil['item_discounts'] ?? [])->map(fn ($d, $pid) => [
                'product_id' => (int) $pid,
                'nama'       => $d['promotion_name'] ?? null,
                'amount'     => (float) ($d['discount_amount'] ?? 0),
            ])->values(),
            'shipping' => (float) ($hasil['shipping']['discount_amount'] ?? 0),
            'cart'     => (float) ($hasil['cart_total']['discount_amount'] ?? 0),
            'names'    => array_values(array_filter([
                collect($hasil['item_discounts'] ?? [])->first()['promotion_name'] ?? null,
                $hasil['shipping']['promotion_name'] ?? null,
                $hasil['cart_total']['promotion_name'] ?? null,
            ])),
        ]);
    }

    protected function render(Request $request, string $tab)
    {
        $channels = $this->pricing->channelsFor($tab);

        if ($channels->isEmpty()) {
            return redirect(route('analisa.hpp.index'))
                ->with('error', 'Belum ada kanal penjualan yang dikonfigurasi.');
        }

        $key     = $channels->has($request->input('kanal')) ? $request->input('kanal') : $channels->keys()->first();
        $channel = $this->withFeeAssumption($request, $channels->get($key));

        $markup = $request->filled('markup') ? (float) str_replace(',', '.', $request->input('markup')) : null;
        $rows   = $this->arrange($request, $this->pricing->rows($key, $this->hppFilters(), $markup, $channel['fee']));

        return view("erp.analisa.harga.{$tab}", [
            'tab'      => $tab,
            'channels' => $channels,
            'channel'  => $channel,
            'rows'     => $rows,
            'markup'   => $markup,
            'sort'     => $request->input('sort', 'markup'),
            // Kanal marketplace yang harganya sudah menyimpang dari harga dasar — hanya
            // relevan (dan hanya dihitung) saat yang dibuka kanal Website.
            'beda'     => $channel['kind'] === 'internal' ? $this->bedaDariDasar($rows) : collect(),
            // Dibaca DI SINI, sesudah rows(), bukan di dalamnya — supaya rekaman harga
            // marketplace tidak ikut masuk simpanan Analisa dan tidak pernah tampil basi.
            // Kanal Shopee dibaca langsung dari katalog API Shopee (tahap 3), bukan Jubelio.
            'pasar'    => ($toko = $this->tokoShopee($channel))
                ? ShopeeItem::ringkasHarga($toko)
                : JubelioStorePrice::ringkasUntuk($channel['store_ids'] ?? []),
            'sumberPasar' => $toko ? 'shopee' : 'jubelio',
        ]);
    }

    private function kirimKeShopee(Product $product, ProductChannelPrice $row, array $channel, JubelioProductSyncService $sync)
    {
        $harga  = (float) $row->price;
        $shopee = app(ShopeeHargaService::class)->kirim($product, $harga);

        $jubelio = !empty($channel['store_ids'])
            ? $sync->pushStorePrice($product, $channel['store_ids'], $harga)
            : ['ok' => false, 'message' => 'kanal belum punya toko Jubelio'];

        if ($shopee['ok']) {
            $row->forceFill(['pushed_price' => $harga, 'pushed_at' => now()])->save();
        }

        $pesan = "{$product->name} — {$shopee['pesan']}"
            . ($jubelio['ok'] ? ' Jubelio ikut disamakan.' : ' Jubelio belum ikut: ' . $jubelio['message']);

        return back()->with($shopee['ok'] ? 'success' : ($shopee['tanpa_listing'] ? 'error' : 'warning'), $pesan);
    }

    /** Toko Shopee yang terhubung, bila kanal ini kanal Shopee — sumber harga langsung. */
    private function tokoShopee(array $channel): ?ShopeeShop
    {
        return $channel['key'] === 'shopee' ? ShopeeShop::aktif() : null;
    }

    /**
     * Simpan harga satuan sebuah produk di sebuah kanal.
     *
     * Kanal Website menulis ke master harga produk — satu angka yang dipakai storefront,
     * ERP, dan jadi harga dasar Jubelio. Kanal marketplace menulis ke harga kanalnya sendiri
     * dan baru berlaku di tokonya setelah tombol kirim ditekan.
     */
    public function savePrice(Request $request, int $productId, BasePriceRolloutService $rollout)
    {
        $request->validate(['kanal' => 'required|string', 'price' => 'nullable|string']);

        $channel = $this->channelOrFail($request->input('kanal'));
        $product = Product::findOrFail($productId);
        $price   = $this->rupiah($request->input('price'));

        if ($channel['kind'] === 'internal') {
            if ($price === null || $price <= 0) {
                return back()->with('error', 'Harga website tidak boleh kosong — harga ini dipakai web dan ERP.');
            }

            $rollout->saveBasePrice($product, $price);

            return back()->with('success', "Harga {$product->name} disimpan: " . $this->format($price) . ' — berlaku di web, ERP, dan jadi harga dasar Jubelio.');
        }

        ProductChannelPrice::updateOrCreate(
            ['product_id' => $productId, 'channel' => $channel['key']],
            ['price' => $price],
        );

        return back()->with('success', $price === null
            ? "Harga khusus {$channel['label']} dihapus — produk ini kembali ikut harga dasar."
            : "Harga {$channel['label']} disimpan: " . $this->format($price) . '. Tekan Kirim supaya berlaku di tokonya.');
    }

    public function saveGrosir(Request $request, int $productId)
    {
        $request->validate([
            'kanal'             => 'required|string',
            'wholesale_price'   => 'nullable|string',
            'wholesale_min_qty' => 'nullable|integer|min:1',
        ]);

        $channel = $this->channelOrFail($request->input('kanal'));
        abort_unless(DB::table('products')->where('id', $productId)->exists(), 404);

        ProductChannelPrice::updateOrCreate(
            ['product_id' => $productId, 'channel' => $channel['key']],
            [
                'wholesale_price'   => $this->rupiah($request->input('wholesale_price')),
                'wholesale_min_qty' => $request->input('wholesale_min_qty') ?: null,
            ],
        );

        return back()->with('success', 'Harga grosir disimpan. Harga grosir tidak dikirim ke marketplace — atur sendiri di seller center.');
    }

    public function saveAfiliasi(Request $request, int $productId)
    {
        $request->validate([
            'kanal'             => 'required|string',
            'affiliate_percent' => 'nullable|numeric|min:0|max:100',
        ]);

        $channel = $this->channelOrFail($request->input('kanal'));
        abort_unless(DB::table('products')->where('id', $productId)->exists(), 404);

        ProductChannelPrice::updateOrCreate(
            ['product_id' => $productId, 'channel' => $channel['key']],
            ['affiliate_percent' => $request->input('affiliate_percent')],
        );

        return back()->with('success', 'Persentase afiliasi disimpan.');
    }

    /** Berlakukan harga kanal di tokonya lewat Jubelio (harga khusus toko, bukan harga dasar). */
    public function push(Request $request, int $productId, JubelioProductSyncService $sync)
    {
        $request->validate(['kanal' => 'required|string']);

        $channel = $this->channelOrFail($request->input('kanal'));
        $product = Product::findOrFail($productId);

        if ($channel['kind'] === 'internal') {
            return back()->with('error', 'Kanal Website tidak lewat Jubelio — pakai tombol Simpan Harga.');
        }

        $row = ProductChannelPrice::where('product_id', $productId)->where('channel', $channel['key'])->first();

        if (!$row || $row->price === null) {
            return back()->with('error', 'Isi lalu simpan harga khusus kanal ini dulu. Tanpa itu produk memang dijual di harga dasar.');
        }

        // Shopee (tahap 3b): langsung lewat API Shopee + dicek balik ke Shopee. Jubelio
        // tetap ikut dikirimi harga yang sama supaya tak menimpa balik dengan harga lama
        // selama pesanan Shopee masih lewat Jubelio.
        if ($this->tokoShopee($channel)) {
            return $this->kirimKeShopee($product, $row, $channel, $sync);
        }

        $result = $sync->pushStorePrice($product, $channel['store_ids'], (float) $row->price);

        if (!$result['ok']) {
            return back()->with('error', $result['message']);
        }

        $row->forceFill(['pushed_price' => $row->price, 'pushed_at' => now()])->save();

        // Dicek balik saat itu juga. "ok" dari Jubelio cuma berarti permintaannya diterima;
        // satu panggilan tambahan menjadikannya "harganya memang sudah berganti" — dan
        // hasilnya sekalian mengisi kolom "Di marketplace" untuk produk ini, jadi kolom itu
        // hidup tanpa perlu menyapu seluruh katalog.
        $cek = $sync->verifyStorePrice($product, $channel['store_ids'], (float) $row->price);

        if (!$cek['ok']) {
            return back()->with('success', "{$product->name} — {$result['message']}"
                . " Belum bisa dicek balik: {$cek['message']}");
        }
        if ($cek['sesuai']) {
            return back()->with('success', "{$product->name} — {$result['message']}"
                . ' Dicek balik: Jubelio memang sudah memegang harga itu.');
        }

        // Beda bukan berarti pengirimannya gagal — paling sering Jubelio belum sempat
        // memproses. Yang membedakannya dari harga yang diubah orang lain cuma waktu, jadi
        // dua-duanya disebut dan orangnya yang memutuskan.
        $dipegang = $cek['harga'] !== null
            ? 'Rp' . number_format($cek['harga'], 0, ',', '.')
            : 'harga yang berbeda antar-toko';

        return back()->with('warning', "{$product->name} — {$result['message']}"
            . " Tapi saat dicek balik Jubelio masih memegang {$dipegang}."
            . ' Biasanya ia belum sempat memproses — tekan Tarik harga marketplace sebentar lagi;'
            . ' kalau tetap beda, harganya diubah dari luar ERP.');
    }

    /**
     * Satu tombol dari kanal Website: samakan SEMUA marketplace dengan harga dasar ini,
     * sekaligus kirimkan ke tokonya masing-masing lewat Jubelio.
     *
     * Harga yang dipakai diambil dari kolom yang sedang diketik (dikirim ikut formnya),
     * bukan dari yang tersimpan — kalau tidak, orang mengetik harga baru, menekan tombol
     * ini, lalu seluruh marketplace disamakan dengan harga LAMA tanpa ada yang sadar.
     * Karena itu harga dasarnya ikut disimpan lebih dulu, persis seperti menekan ✓.
     */
    public function applyToMarketplaces(Request $request, int $productId, BasePriceRolloutService $rollout)
    {
        $request->validate(['price' => 'nullable|string']);

        $product = Product::findOrFail($productId);
        $price   = $this->rupiah($request->input('price')) ?? $rollout->currentBasePrice($product);

        if ($price === null || $price <= 0) {
            return back()->with('error', 'Isi harga dasarnya dulu — angka inilah yang akan disalin ke semua marketplace.');
        }

        $hasil = $rollout->applyToMarketplaces($product, $price);

        // Sebagian berhasil sebagian tidak bukan "sukses", tapi juga bukan kegagalan yang
        // membuat orang mengulang semuanya dari nol — pesannya menyebut kanal mana saja.
        return back()->with($hasil['ok'] ? 'success' : 'warning', $hasil['pesan']);
    }

    /**
     * Tarik harga yang SEDANG dipegang Jubelio untuk toko-toko kanal ini.
     *
     * `pushed_at` hanya mencatat bahwa kita pernah mengirim; ia buta terhadap apa yang
     * terjadi sesudahnya — harga bisa diubah orang lain langsung di Jubelio atau di seller
     * center. Kolom ini yang menutup lubang itu: kita membandingkan harga hasil hitungan
     * dengan harga yang benar-benar dipegang tokonya.
     *
     * Satu panggilan API per produk, jadi ini pekerjaan tombol — bukan sesuatu yang boleh
     * ikut terjadi setiap halaman dibuka.
     */
    public function pullMarketPrices(Request $request, JubelioProductSyncService $sync)
    {
        $request->validate(['kanal' => 'required|string']);
        $channel = $this->channelOrFail($request->input('kanal'));

        if ($channel['kind'] === 'internal') {
            return back()->with('error', 'Kanal Website tidak lewat Jubelio — harganya memang harga master.');
        }

        // Shopee: tarik katalog langsung dari API Shopee (harga per varian, sekali sapu).
        if ($toko = $this->tokoShopee($channel)) {
            @set_time_limit(300);
            try {
                $k = app(ShopeeKatalogService::class)->tarik($toko);
            } catch (\Throwable $e) {
                return back()->with('error', 'Katalog Shopee gagal ditarik: ' . $e->getMessage());
            }

            return back()->with('success', sprintf('Harga Shopee ditarik langsung dari Shopee: %d listing, %d varian (%d terpeta ke produk ERP).',
                $k['item'], $k['varian'], $k['terpeta']));
        }

        if (empty($channel['store_ids'])) {
            return back()->with('error', 'Kanal ini belum punya toko Jubelio yang dipetakan.');
        }

        $stats = $sync->pullStorePrices($channel['store_ids']);

        if (array_sum($stats) === 0) {
            return back()->with('error', 'Jubelio belum tersambung — cek Pengaturan ▸ Integrasi.');
        }

        $pesan = sprintf('Harga %s ditarik dari Jubelio: %d terisi, %d kosong, %d gagal.',
            $channel['label'], $stats['terisi'], $stats['kosong'], $stats['gagal']);

        // Sisanya bukan kegagalan — hanya belum giliran. Menyebutnya mencegah orang mengira
        // seluruh katalog sudah diperbarui padahal baru sebagian.
        if ($stats['sisa'] > 0) {
            $pesan .= sprintf(' %d produk belum giliran — tekan lagi untuk melanjutkan,'
                . ' atau jalankan `php artisan jubelio:tarik-harga %s` untuk sekali sapu.',
                $stats['sisa'], $channel['key']);
        }

        return back()->with('success', $pesan);
    }

    /** Master penyusun potongan sebuah kanal (baris baru atau ubah baris yang ada). */
    public function saveComponent(Request $request)
    {
        $data = $request->validate([
            'id'                 => 'nullable|integer|exists:price_channel_fee_components,id',
            'channel'            => 'required|string',
            'label'              => 'required|string|max:255',
            'percent'            => 'nullable|numeric|min:0|max:100',
            'fixed'              => 'nullable|string',
            'include_accounting' => 'nullable|boolean',
        ]);

        $channel = $this->channelOrFail($data['channel']);

        $values = [
            'channel'            => $channel['key'],
            'label'              => $data['label'],
            'percent'            => (float) ($data['percent'] ?? 0),
            'fixed'              => (float) ($this->rupiah($data['fixed'] ?? null) ?? 0),
            'include_accounting' => $request->boolean('include_accounting'),
        ];

        if (!empty($data['id'])) {
            PriceChannelFeeComponent::findOrFail($data['id'])->update($values);
        } else {
            PriceChannelFeeComponent::create($values + [
                'sort_order' => (int) PriceChannelFeeComponent::where('channel', $channel['key'])->max('sort_order') + 1,
            ]);
        }

        return back()->with('success', "Potongan {$channel['label']} diperbarui.");
    }

    public function destroyComponent(int $id)
    {
        PriceChannelFeeComponent::findOrFail($id)->delete();

        return back()->with('success', 'Penyusun potongan dihapus.');
    }

    /** Potongan andaian yang sedang terpasang, per kanal, milik satu orang. */
    protected const SESI_ANDAIAN = 'analisa.potongan_andaian';

    /** Sumber potongan yang dipilih per kanal: dasar | real | andaian. */
    protected const SESI_SUMBER = 'analisa.sumber_potongan';

    /**
     * Potongan andaian sebuah kanal — "kalau potongan Shopee naik jadi 16%, masih untung?".
     *
     * Dulu andaian ini hanya menempel di query string, dan itu bocor di tempat yang tidak
     * kelihatan: form cari/urut/tipe tidak ikut membawa `fee_pct`. Sekali seseorang mengetik
     * nama produk, andaiannya lenyap tanpa pemberitahuan dan tabelnya diam-diam kembali ke
     * potongan asli — persis saat orangnya sedang membandingkan. Menambalnya dengan menyalin
     * hidden input ke tiap form berarti harus INGAT setiap form yang ada dan yang dibuat
     * nanti; satu yang terlupa mengembalikan bug ini utuh-utuh.
     *
     * Karena itu andaiannya disimpan di SESI, per kanal — Shopee dan Tokopedia tidak saling
     * meminjam. URL tetap menang bila diisi (supaya tautan yang dibagikan membawa angka yang
     * sama) dan sekaligus memperbarui sesi.
     *
     * SESI, bukan tabel: ini pengandaian SATU orang yang sedang menimbang. Menyimpannya ke
     * basis data membuat rekan yang membuka halaman yang sama melihat angka rekaan sebagai
     * kenyataan, tanpa pernah memintanya.
     *
     * Tiga sumber potongan, dipilih per kanal (13 Okt 2026):
     *   - dasar   : setingan potongan / integrasi Jubelio (potongan asli halaman ini);
     *   - real    : dari pesanan yang SUDAH SELESAI (ChannelPricingService::realFee);
     *   - andaian : angka ketikan sendiri.
     *
     * Andaian tetap TERSIMPAN walau sumbernya dipindah ke dasar/real — supaya bisa
     * dibandingkan bolak-balik tanpa mengetik ulang — dan baru hilang lewat tombol "Lepas".
     */
    protected function withFeeAssumption(Request $request, array $channel): array
    {
        // `preorder` = persen TAMBAHAN yang hanya dikenakan pada produk berjenis preorder
        // (mis. Layanan Produk Pre-Order Shopee 3%). Di sumber dasar 0: belum ada penyusun
        // potongan yang bisa dibatasi per jenis produk.
        $channel['fee']['preorder'] = 0.0;
        $channel['fee_actual']  = $channel['fee'];
        $channel['fee_assumed'] = false;

        $kunci     = $channel['key'];
        $tersimpan = (array) $request->session()->get(self::SESI_ANDAIAN, []);
        $sumber    = (array) $request->session()->get(self::SESI_SUMBER, []);

        $real = $channel['kind'] === 'marketplace' ? $this->pricing->realFee($channel) : null;
        $channel['fee_real'] = $real;

        if (in_array($request->input('fee_mode'), ['dasar', 'real', 'andaian'], true)) {
            $sumber[$kunci] = $request->input('fee_mode');
        }

        // Lepas = andaiannya dibuang; kalau ia yang sedang dipakai, kembali ke dasar.
        // Mengosongkan semua kolom lalu menerapkan berarti hal yang sama — `fee_form` penandanya,
        // tanpa itu permintaannya tak bisa dibedakan dari kunjungan biasa.
        $dikosongkan = $request->has('fee_form')
            && !$request->filled('fee_pct') && !$request->filled('fee_rp') && !$request->filled('fee_po');

        if ($request->boolean('fee_reset') || $dikosongkan) {
            unset($tersimpan[$kunci]);
            if (($sumber[$kunci] ?? null) === 'andaian') {
                $sumber[$kunci] = 'dasar';
            }
        }

        if ($request->filled('fee_pct') || $request->filled('fee_rp') || $request->filled('fee_po')) {
            $percent = $request->filled('fee_pct')
                ? (float) str_replace(',', '.', (string) $request->input('fee_pct'))
                : (float) $channel['fee']['percent'];
            $fixed = $request->filled('fee_rp')
                ? (float) clean_number((string) $request->input('fee_rp'))
                : (float) $channel['fee']['fixed'];
            $preorder = $request->filled('fee_po')
                ? (float) str_replace(',', '.', (string) $request->input('fee_po'))
                : 0.0;

            $diketik = ['percent' => max(0, $percent), 'fixed' => max(0, $fixed), 'preorder' => max(0, $preorder)];

            // Mengetik angka yang sama persis dengan potongan dasar = bukan andaian. Kalau tetap
            // disimpan, ia tidur diam-diam lalu bangun jadi "andaian" pada hari potongan dasarnya
            // diubah — kejutan yang tidak pernah diminta siapa pun.
            if ($this->samaDenganDasar($diketik, $channel['fee_actual'])) {
                unset($tersimpan[$kunci]);
                $sumber[$kunci] = 'dasar';
            } else {
                // Menerapkan andaian sekaligus memilihnya sebagai sumber.
                $tersimpan[$kunci] = $diketik;
                $sumber[$kunci]    = 'andaian';
            }
        }

        $request->session()->put(self::SESI_ANDAIAN, $tersimpan);
        $request->session()->put(self::SESI_SUMBER, $sumber);

        $andaian = isset($tersimpan[$kunci]) ? [
            'percent'  => (float) $tersimpan[$kunci]['percent'],
            'fixed'    => (float) $tersimpan[$kunci]['fixed'],
            'preorder' => (float) ($tersimpan[$kunci]['preorder'] ?? 0),
        ] : null;
        $channel['fee_andaian'] = $andaian;

        // Sumber yang diminta tapi datanya tak ada (real belum cukup sampel, andaian sudah
        // dilepas) jatuh ke dasar — dan halaman menyebut sumber yang BENAR-BENAR dipakai.
        $mode = $sumber[$kunci] ?? 'dasar';
        if ($mode === 'real' && $real) {
            $channel['fee'] = ['percent' => $real['percent'], 'fixed' => $real['fixed'], 'preorder' => (float) ($real['preorder'] ?? 0)];
        } elseif ($mode === 'andaian' && $andaian) {
            $channel['fee'] = $andaian;
            $channel['fee_assumed'] = true;
        } else {
            $mode = 'dasar';
        }
        $channel['fee_mode'] = $mode;

        return $channel;
    }

    /** Dua potongan dianggap sama bila selisihnya di bawah yang bisa dilihat mata di layar. */
    protected function samaDenganDasar(array $a, array $b): bool
    {
        return abs($a['percent'] - $b['percent']) <= 0.001
            && abs($a['fixed'] - $b['fixed']) <= 0.5
            && abs(($a['preorder'] ?? 0) - ($b['preorder'] ?? 0)) <= 0.001;
    }

    /**
     * Kanal marketplace yang harganya berbeda dari hasil RUMUS (harga dasar → harga kanal,
     * config/harga_kanal.php), per produk.
     *
     * Tanpa ini tombol "Terapkan ke marketplace" ditekan buta: tidak ada yang tahu produk
     * mana yang sudah sesuai rumus dan mana yang sedang dijual dengan harga khusus yang
     * akan tertimpa. Dihitung hanya untuk baris yang sedang tampil — satu query, bukan
     * satu per produk.
     *
     * @return Collection<int,array<int,string>> dikunci product_id
     */
    protected function bedaDariDasar(LengthAwarePaginator $rows): Collection
    {
        $labels = $this->pricing->channels()->reject(fn ($c) => $c['kind'] === 'internal')->pluck('label', 'key');
        $dasar  = collect($rows->items())->mapWithKeys(fn ($r) => [$r['product']['id'] => $r['price']]);

        if ($labels->isEmpty() || $dasar->isEmpty()) {
            return collect();
        }

        return ProductChannelPrice::whereIn('channel', $labels->keys())
            ->whereIn('product_id', $dasar->keys())
            ->whereNotNull('price')
            ->get()
            ->filter(fn ($r) => $dasar[$r->product_id] === null
                || round((float) $r->price) !== round((float) HargaKanal::dariDasar((float) $dasar[$r->product_id], $r->channel)))
            ->groupBy('product_id')
            ->map(fn ($baris) => $baris
                ->map(fn ($r) => $labels[$r->channel] . ' ' . $this->format((float) $r->price))
                ->values()->all());
    }

    /** Cari + urutkan + paginasi — sama untuk keempat sub-tab. */
    protected function arrange(Request $request, Collection $rows): LengthAwarePaginator
    {
        if ($search = trim((string) $request->input('search', ''))) {
            $rows = $rows->filter(fn ($r) => stripos((string) $r['product']['name'], $search) !== false
                || stripos((string) $r['product']['sku'], $search) !== false);
        }

        if ($type = $request->input('tipe')) {
            $rows = $rows->filter(fn ($r) => $type === 'bundle'
                ? $r['product']['sale_type'] === 'bundle'
                : $r['product']['sale_type'] !== 'bundle');
        }

        $rows = match ($request->input('sort', 'markup')) {
            'hpp'   => $rows->sortByDesc('hpp'),
            'harga' => $rows->sortByDesc('price'),
            'nama'  => $rows->sortBy(fn ($r) => $r['product']['name']),
            // Yang paling tipis untungnya lebih dulu: itu yang perlu diputuskan hari ini.
            default => $rows->sortBy(fn ($r) => $r['satuan']['markup_percent'] ?? PHP_INT_MAX),
        };

        $perPage = per_page_size();
        $page    = LengthAwarePaginator::resolveCurrentPage();

        return new LengthAwarePaginator(
            $rows->forPage($page, $perPage)->values(),
            $rows->count(),
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()],
        );
    }

    protected function channelOrFail(?string $key): array
    {
        $channel = $key ? $this->pricing->channel($key) : null;
        abort_if(!$channel, 404, 'Kanal tidak dikenal.');

        return $channel;
    }

    /**
     * HPP dibaca dengan filter bawaan halaman HPP — filter samplenya diatur di sana, bukan
     * di sini. Yang diteruskan hanya mode asumsi harga bahan, supaya pertanyaan "kalau
     * akrilik naik, produk mana yang markup-nya jatuh" bisa dijawab di halaman ini juga.
     */
    protected function hppFilters(): array
    {
        return array_replace(ChannelPricingService::defaultHppFilters(), ['assumption' => request()->boolean('asumsi')]);
    }

    /** Input rupiah diketik dengan titik ribuan — `(float)` akan membaca 199.900 sebagai 199. */
    protected function rupiah($raw): ?float
    {
        $raw = trim((string) $raw);

        return $raw === '' ? null : (float) clean_number($raw);
    }

    protected function format(float $value): string
    {
        return 'Rp' . number_format($value, 0, ',', '.');
    }
}
