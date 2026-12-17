<?php

namespace App\Modules\Analysis\Services;

use App\Core\Inventory\Product;
use App\Modules\Analysis\Models\ProductChannelPrice;
use App\Modules\Analysis\Support\HargaKanal;
use App\Modules\Marketplace\Jubelio\Services\JubelioProductSyncService;
use Illuminate\Support\Collection;

/**
 * Peralihan ke model harga 17 Des 2026 ("Pilihan B"), dikerjakan per produk secara massal:
 *
 *   Tahap 2 — rencanaKanal()/jalankanKanal(): setiap toko marketplace diberi harga KHUSUS
 *             tokonya sendiri (Shopee = harga sekarang, kanal lain dihitung darinya) dan
 *             dikirim ke Jubelio.
 *   Tahap 3 — rencanaDasar()/turunkanDasar(): harga dasar diturunkan ±15% menjadi harga
 *             pembeli langsung.
 *
 * URUTANNYA TIDAK BOLEH TERBALIK. Harga dasar = harga master Jubelio, dan cron
 * jubelio:push-prices meneruskannya ke setiap toko yang tidak memegang harga khusus.
 * Menurunkan harga dasar sebelum tahap 2 selesai = semua marketplace ikut turun 15% dalam
 * 15 menit. Karena itu rencanaDasar() menolak produk yang harga kanalnya belum terkirim.
 */
class HargaMassalService
{
    /** SKU berawalan ini tidak ikut: custom (harga per pesanan), Akrilik Sign (produk Burj), lembaran. */
    public const KECUALI_BAWAAN = ['CS', 'AS-', 'LBR-'];

    public function __construct(
        protected ChannelPricingService $pricing,
        protected BasePriceRolloutService $rollout,
        protected JubelioProductSyncService $sync,
    ) {
    }

    /**
     * Produk yang diproses: dijual, aktif, bukan jasa, punya harga dasar, bukan SKU kecualian.
     *
     * @param array<int,string>      $kecuali awalan SKU
     * @param array<int,string>|null $sku     batasi ke SKU ini saja (uji satu-dua produk dulu)
     * @return Collection<int,Product>
     */
    public function produk(array $kecuali = self::KECUALI_BAWAAN, ?array $sku = null): Collection
    {
        return Product::query()
            ->where('is_sellable', true)->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('sale_type')->orWhere('sale_type', '!=', 'service'))
            ->when($sku, fn ($q) => $q->whereIn('sku', $sku))
            ->orderBy('name')->get()
            ->reject(fn (Product $p) => collect($kecuali)->contains(fn ($awal) => $awal !== '' && str_starts_with((string) $p->sku, $awal)))
            ->filter(fn (Product $p) => ($this->rollout->currentBasePrice($p) ?? 0) > 0)
            ->values();
    }

    private ?Collection $kanal = null;

    /** Kanal marketplace yang punya rumus, beserta tokonya (dibaca sekali per proses). */
    public function kanal(): Collection
    {
        return $this->kanal ??= $this->pricing->channels()
            ->reject(fn ($c) => $c['kind'] === 'internal')
            ->filter(fn ($c) => in_array($c['key'], HargaKanal::kanal(), true));
    }

    /**
     * Harga tiap kanal untuk satu produk — tahap 2.
     *
     * Shopee = harga kanal Shopee yang tersimpan, atau harga dasar SEKARANG (yang memang harga
     * Shopee sebelum peralihan). Kanal lain dihitung dari harga Shopee itu; harga kanal lama
     * yang sudah lebih tinggi dari rumus dipertahankan kecuali $timpa.
     *
     * @return array<string,array{lama:?float, baru:float, terkirim:bool, perlu_kirim:bool, catatan:?string}>
     */
    public function rencanaKanal(Product $product, bool $timpa = false): array
    {
        $dasar = (float) $this->rollout->currentBasePrice($product);
        $rows  = ProductChannelPrice::where('product_id', $product->id)->get()->keyBy('channel');
        $shopee = (float) ($rows->get('shopee')?->price ?: $dasar);

        $rencana = [];
        foreach ($this->kanal() as $key => $channel) {
            $row     = $rows->get($key);
            $lama    = $row?->price !== null ? (float) $row->price : null;
            $baru    = $key === 'shopee' ? $shopee : (float) HargaKanal::dariShopee($shopee, $key);
            $catatan = null;

            if ($key !== 'shopee' && !$timpa && $lama !== null && $lama > $baru) {
                $baru    = $lama;
                $catatan = 'harga lama lebih tinggi dari rumus, dipertahankan';
            }

            $terkirim = $row && $row->pushed_at && $row->pushed_price !== null
                && round((float) $row->pushed_price) === round($baru);

            $rencana[$key] = [
                'label'       => $channel['label'],
                'lama'        => $lama,
                'baru'        => $baru,
                'terkirim'    => (bool) $terkirim,
                'perlu_kirim' => !$terkirim && $product->sync_to_jubelio && !empty($channel['store_ids']),
                'catatan'     => $catatan,
            ];
        }

        return $rencana;
    }

    /**
     * Simpan + kirim harga kanal satu produk. Shopee TIDAK dikirim lewat API Shopee: angkanya
     * sama dengan yang sudah tayang; yang dibutuhkan hanya harga khusus toko di Jubelio supaya
     * toko itu tidak lagi ikut harga dasar.
     *
     * @return array<string,string> hasil per kanal: 'ok' | 'sudah' | 'lewat' | pesan gagal
     */
    public function jalankanKanal(Product $product, array $rencana): array
    {
        $hasil = [];
        foreach ($rencana as $key => $r) {
            $row = ProductChannelPrice::firstOrNew(['product_id' => $product->id, 'channel' => $key]);
            if ($row->price === null || round((float) $row->price) !== round($r['baru'])) {
                $row->price = $r['baru'];
                $row->save();
            }

            if ($r['terkirim']) {
                $hasil[$key] = 'sudah';
                continue;
            }
            if (!$r['perlu_kirim']) {
                $hasil[$key] = 'lewat';
                continue;
            }

            $kirim = $this->sync->pushStorePrice($product, $this->kanal()[$key]['store_ids'], $r['baru']);
            if ($kirim['ok']) {
                $row->forceFill(['pushed_price' => $r['baru'], 'pushed_at' => now()])->save();
                $hasil[$key] = 'ok';
            } else {
                $hasil[$key] = $kirim['message'];
            }
        }

        return $hasil;
    }

    /**
     * Harga dasar baru satu produk — tahap 3. 'aman' = false beserta alasannya kalau
     * produk ini belum boleh diturunkan.
     *
     * @return array{lama:float, baru:float, aman:bool, alasan:?string}
     */
    public function rencanaDasar(Product $product, ?float $persen = null): array
    {
        $lama = (float) $this->rollout->currentBasePrice($product);
        $baru = HargaKanal::dasarTurun($lama, $persen);
        $rows = ProductChannelPrice::where('product_id', $product->id)->get()->keyBy('channel');
        $shopee = (float) ($rows->get('shopee')?->price ?? 0);

        $tolak = fn (string $alasan) => ['lama' => $lama, 'baru' => $baru, 'aman' => false, 'alasan' => $alasan];

        if ($shopee <= 0) {
            return $tolak('belum punya harga kanal Shopee (jalankan harga:kanal-massal dulu)');
        }
        // Dijalankan dua kali = turun dua kali. Harga dasar yang sudah jauh di bawah Shopee
        // berarti produk ini sudah beralih.
        if ($lama < $shopee * 0.95) {
            return $tolak('harga dasar sudah di bawah harga Shopee — tampaknya sudah diturunkan');
        }

        if ($product->sync_to_jubelio) {
            foreach ($this->kanal() as $key => $channel) {
                if (empty($channel['store_ids'])) {
                    continue;
                }
                $row = $rows->get($key);
                if (!$row || !$row->pushed_at || $row->pushed_price === null
                    || round((float) $row->pushed_price) !== round((float) $row->price)) {
                    return $tolak("harga kanal {$channel['label']} belum terkirim ke tokonya");
                }
            }
        }

        return ['lama' => $lama, 'baru' => $baru, 'aman' => true, 'alasan' => null];
    }

    /** Tulis harga dasar (memicu observer → cron mengirim harga master ke Jubelio). */
    public function pasangDasar(Product $product, float $harga): void
    {
        $this->rollout->saveBasePrice($product, $harga);
    }
}
