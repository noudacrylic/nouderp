<?php

namespace App\Modules\Marketplace\Jubelio\Services;

use App\Core\Inventory\Product;
use App\Modules\Marketplace\Jubelio\Models\JubelioStorePrice;
use App\Modules\Marketplace\Jubelio\Models\JubelioSyncLog;
use Illuminate\Support\Facades\Log;

/**
 * Fase 3 — pencocokan produk (SKU → item Jubelio) & push harga (ERP sumber kebenaran).
 * Promo TIDAK didorong (tetap diatur di Jubelio). Webhook price/product inbound
 * diabaikan untuk produk tersinkron.
 */
class JubelioProductSyncService
{
    /** Ingatan sesaat hasil uji banding endpoint by-sku; lihat apiSedangSehat(). */
    private ?bool $apiSehat = null;

    public function __construct(protected JubelioClient $client) {}

    /**
     * Cocokkan produk tersinkron ke item Jubelio via SKU; cache item_id & item_group_id.
     *
     * Kegagalan dipisah dua: SKU yang benar-benar tidak ada di Jubelio (datanya perlu
     * dibetulkan) dan panggilan yang error (Jubelio sedang bermasalah — cukup diulang).
     * Dulu keduanya dilaporkan sama, jadi gangguan API terbaca sebagai "SKU salah" dan
     * orang mencari-cari kesalahan yang sebenarnya tidak ada.
     *
     * @return array{matched:int, unmatched:int, unmatched_skus:array<int,string>, errors:array<int,string>}
     */
    public function matchAll(bool $onlyMissing = true, int $limit = 1000): array
    {
        $matched = 0; $unmatched = 0; $unmatchedSkus = []; $errors = [];
        if (!$this->client->isReady()) {
            return ['matched' => 0, 'unmatched' => 0, 'unmatched_skus' => [], 'errors' => []];
        }

        Product::where('sync_to_jubelio', true)
            // "Belum ter-match" = salah satu dari sepasang id itu kosong. Harga butuh
            // KEDUANYA (item_id + item_group_id), jadi menyaring item_id saja membuat
            // produk yang setengah ter-match tak pernah ikut antrean pencocokan ulang.
            ->when($onlyMissing, fn ($q) => $q->where(fn ($w) => $w
                ->whereNull('jubelio_item_id')->orWhereNull('jubelio_item_group_id')))
            ->whereNotNull('sku')->where('sku', '!=', '')
            ->limit($limit)->get()
            ->each(function (Product $p) use (&$matched, &$unmatched, &$unmatchedSkus, &$errors) {
                $hasil = $this->cocokkan($p);
                if ($hasil['ok']) {
                    $matched++;
                } elseif ($hasil['gangguan']) {
                    $errors[] = $p->sku . ' — ' . $hasil['alasan'];
                } else {
                    $unmatched++;
                    $unmatchedSkus[] = $p->sku;
                }
            });

        return [
            'matched'        => $matched,
            'unmatched'      => $unmatched,
            'unmatched_skus' => $unmatchedSkus,
            'errors'         => $errors,
        ];
    }

    /** Cocokkan 1 produk; simpan item_id & item_group_id. Return true bila ketemu. */
    public function matchProduct(Product $product): bool
    {
        return $this->cocokkan($product)['ok'];
    }

    /**
     * Cocokkan 1 produk, DENGAN alasan bila gagal.
     *
     * `gangguan` membedakan dua kegagalan yang selama ini disamakan: true berarti Jubelio
     * yang bermasalah (timeout, HTTP 500, sesi putus) sehingga SKU-nya belum tentu salah
     * dan mencoba lagi masuk akal; false berarti SKU itu memang tidak ada di Jubelio.
     * Menyamakan keduanya menyesatkan ke dua arah: gangguan sesaat terbaca sebagai data
     * salah, atau SKU yang benar-benar belum dibuat terbaca sebagai gangguan yang cukup
     * "dicoba lagi nanti" selamanya.
     *
     * Membedakannya tidak bisa dari respons: Jubelio menjawab SKU yang tidak ada dengan
     * HTTP 500 berisi badan pesan yang sama persis dengan error sungguhan (E000001,
     * "An internal server error occurred"), bukan 404. Jadi pembedanya adalah uji banding
     * ke SKU yang sudah pasti ada — lihat apiSedangSehat().
     *
     * @return array{ok:bool, gangguan:bool, alasan:?string}
     */
    public function cocokkan(Product $product): array
    {
        if (empty($product->sku)) {
            return ['ok' => false, 'gangguan' => false, 'alasan' => 'Produk ini belum punya SKU.'];
        }

        $resp = $this->client->getItemBySku($product->sku);
        if (!$resp['success']) {
            $status = (int) ($resp['status'] ?? 0);
            if ($status === 404 || $this->apiSedangSehat($product->sku)) {
                return [
                    'ok' => false, 'gangguan' => false,
                    'alasan' => 'SKU "' . $product->sku . '" tidak ada di Jubelio'
                        . ($status === 404 ? '.' : ' (Jubelio menjawabnya dengan HTTP ' . $status
                            . ', tapi SKU pembanding di saat yang sama dijawab normal, jadi ini bukan gangguan).')
                        . ' Buat dulu produknya di Jubelio, atau betulkan SKU-nya di sini.',
                ];
            }

            return [
                'ok' => false, 'gangguan' => true,
                'alasan' => 'Jubelio tidak menjawab dengan benar saat mencari SKU "' . $product->sku . '"'
                    . ($status ? ' (HTTP ' . $status . ')' : '')
                    . ': ' . ($resp['error'] ?: 'penyebab tidak disebutkan')
                    . '. SKU pembanding ikut gagal, jadi ini gangguan sisi Jubelio dan bukan bukti '
                    . 'SKU-nya salah — coba lagi beberapa saat.',
            ];
        }

        [$itemId, $groupId] = $this->extractIds($resp['data'], $product->sku);
        if (!$itemId) {
            return [
                'ok' => false, 'gangguan' => false,
                'alasan' => 'Jubelio menemukan grup produknya'
                    . ($groupId ? ' (item_group_id ' . $groupId . ')' : '')
                    . ', tapi tidak ada variasi yang kode SKU-nya persis "' . $product->sku . '".',
            ];
        }

        $product->forceFill([
            'jubelio_item_id'       => $itemId,
            'jubelio_item_group_id' => $groupId ?: $product->jubelio_item_group_id,
        ])->save();

        return ['ok' => true, 'gangguan' => false, 'alasan' => null];
    }

    /**
     * Apakah /inventory/items/by-sku sedang melayani dengan benar?
     *
     * Dipakai sebagai uji banding ketika sebuah SKU gagal dicari. Jubelio menjawab SKU
     * yang tidak ada dan Jubelio yang sedang bermasalah dengan respons yang identik, jadi
     * satu-satunya cara jujur membedakannya adalah menanyakan SKU lain yang sudah terbukti
     * ada: kalau yang itu dijawab 200, endpoint-nya sehat dan kegagalan tadi berarti SKU
     * tersebut memang tidak ada.
     *
     * Hasilnya diingat selama satu proses supaya pencocokan borongan tidak menambah satu
     * panggilan untuk setiap produk yang gagal. Bila tak ada SKU pembanding sama sekali,
     * jawabannya null dan pemanggil memilih tafsir yang lebih aman (dianggap gangguan).
     */
    private function apiSedangSehat(string $kecuali): bool
    {
        if ($this->apiSehat !== null) {
            return $this->apiSehat;
        }

        $pembanding = Product::whereNotNull('jubelio_item_id')
            ->whereNotNull('sku')->where('sku', '!=', '')
            ->where('sku', '!=', $kecuali)
            ->value('sku');

        if (!$pembanding) {
            return $this->apiSehat = false;
        }

        return $this->apiSehat = (bool) ($this->client->getItemBySku($pembanding)['success'] ?? false);
    }

    /** Proses produk yang harganya berubah (ditandai observer). */
    public function pushPendingPrices(int $limit = 200): array
    {
        $stats = ['pushed' => 0, 'skipped' => 0, 'failed' => 0];
        if (!$this->client->isReady()) {
            return $stats;
        }

        Product::where('sync_to_jubelio', true)
            ->where('jubelio_price_pending', true)
            ->limit($limit)->get()
            ->each(function (Product $p) use (&$stats) {
                $r = $this->pushPrice($p);
                $stats[$r]++;
                if ($r !== 'failed') {
                    $p->forceFill(['jubelio_price_pending' => false])->save();
                }
            });

        return $stats;
    }

    /**
     * Dorong harga 1 produk ke Jubelio (harga dasar, store_id -1).
     * @return 'pushed'|'skipped'|'failed'
     */
    public function pushPrice(Product $product): string
    {
        // Pastikan item_id & item_group_id tersedia.
        if (!$product->jubelio_item_id || !$product->jubelio_item_group_id) {
            $cocok = $this->cocokkan($product);
            if (!$cocok['ok']) {
                JubelioSyncLog::record(
                    JubelioSyncLog::TYPE_PRICE,
                    $cocok['gangguan'] ? JubelioSyncLog::FAIL : JubelioSyncLog::SKIP,
                    $product->name,
                    [
                        'reference'  => $product->sku,
                        'product_id' => $product->id,
                        'message'    => 'Belum ter-match ke item Jubelio. ' . $cocok['alasan'],
                    ]
                );
                return $cocok['gangguan'] ? 'failed' : 'skipped';
            }
            $product->refresh();
        }
        if (!$product->jubelio_item_id || !$product->jubelio_item_group_id) {
            // Pencocokan mengaku berhasil tapi salah satu id tetap kosong. Tak boleh diam:
            // dilewati tanpa jejak persis inilah yang bikin push harga "tidak terjadi
            // apa-apa" dan tak ada yang bisa ditelusuri di Riwayat Sinkron.
            JubelioSyncLog::record(JubelioSyncLog::TYPE_PRICE, JubelioSyncLog::SKIP, $product->name, [
                'reference'  => $product->sku,
                'product_id' => $product->id,
                'message'    => 'Pencocokan tidak menghasilkan pasangan id lengkap (item_id '
                    . ($product->jubelio_item_id ?: 'kosong') . ', item_group_id '
                    . ($product->jubelio_item_group_id ?: 'kosong') . ').',
            ]);
            return 'skipped';
        }

        $price = (float) $product->display_price;
        if ($price <= 0) {
            JubelioSyncLog::record(JubelioSyncLog::TYPE_PRICE, JubelioSyncLog::SKIP, $product->name, [
                'reference'  => $product->sku,
                'product_id' => $product->id,
                'message'    => 'Harga utama produk belum diatur (0).',
            ]);
            return 'skipped';
        }

        $resp = $this->client->updatePrices([[
            'item_group_id' => (int) $product->jubelio_item_group_id,
            'item_id'       => (int) $product->jubelio_item_id,
            'price'         => $price,
        ]]);

        if (!$resp['success']) {
            Log::warning('Jubelio harga: push gagal', ['product' => $product->id, 'error' => $resp['error']]);
            JubelioSyncLog::record(JubelioSyncLog::TYPE_PRICE, JubelioSyncLog::FAIL, $product->name, [
                'reference'  => $product->sku,
                'product_id' => $product->id,
                'message'    => $resp['error'] ?: 'Gagal mengirim harga ke Jubelio.',
                'meta'       => ['price' => $price],
            ]);
            return 'failed';
        }
        JubelioSyncLog::record(JubelioSyncLog::TYPE_PRICE, JubelioSyncLog::OK, $product->name, [
            'reference'  => $product->sku,
            'product_id' => $product->id,
            'message'    => 'Harga utama dikirim: ' . number_format($price, 0, ',', '.'),
            'meta'       => ['price' => $price],
        ]);
        $this->teruskanKeMarketplace($product);

        return 'pushed';
    }

    /**
     * Minta Jubelio meneruskan harga produk ini ke marketplace ("Sync Harga ke Online").
     *
     * Menulis daftar harga Jubelio saja TIDAK mengubah harga di lapak — harganya
     * berhenti di Jubelio. Kegagalan di sini dicatat tapi tidak membatalkan
     * pengiriman harganya: harga di Jubelio sudah benar, dan tombol Sync di
     * Jubelio tetap bisa ditekan manual.
     *
     * @return string catatan singkat untuk ditempel ke pesan hasil
     */
    private function teruskanKeMarketplace(Product $product, ?array $storeIds = null): string
    {
        // Per toko, bukan "semua toko": toko mitra dropship tersambung ke Jubelio yang sama
        // dan harganya urusan partner. Yang dituju hanya toko Noud yang terpetakan (daftar
        // putih) — toko baru yang belum dipetakan juga tidak ikut tersentuh.
        $toko = $this->tokoSinkronHarga($storeIds);
        if (empty($toko)) {
            JubelioSyncLog::record(JubelioSyncLog::TYPE_PRICE, JubelioSyncLog::SKIP, $product->name, [
                'reference'  => $product->sku,
                'product_id' => $product->id,
                'message'    => 'Sinkron harga ke marketplace dilewati: belum ada toko Noud yang dipetakan (Settings ▸ Jubelio).',
            ]);

            return 'Belum diteruskan ke marketplace — belum ada toko Noud yang dipetakan.';
        }

        $gagal = [];
        foreach ($toko as $storeId) {
            $resp = $this->client->syncPricesToChannels([(int) $product->jubelio_item_group_id], $storeId);
            if (!$resp['success']) {
                $gagal[$storeId] = $resp['error'] ?: 'tanpa keterangan';
            }
        }

        if (empty($gagal)) {
            JubelioSyncLog::record(JubelioSyncLog::TYPE_PRICE, JubelioSyncLog::OK, $product->name, [
                'reference'  => $product->sku,
                'product_id' => $product->id,
                'message'    => 'Sinkron harga ke marketplace diminta untuk toko ' . implode(', ', $toko)
                    . '. Penolakan per toko (mis. sedang promo) muncul di Jubelio ▸ Harga ▸ Gagal Sinkron.',
                'meta'       => ['store_ids' => $toko],
            ]);

            return 'Diteruskan ke marketplace.';
        }

        Log::warning('Jubelio harga: sinkron ke marketplace gagal', ['product' => $product->id, 'error' => $gagal]);
        JubelioSyncLog::record(JubelioSyncLog::TYPE_PRICE, JubelioSyncLog::FAIL, $product->name, [
            'reference'  => $product->sku,
            'product_id' => $product->id,
            'message'    => 'Harga sudah di Jubelio, tapi permintaan sinkron ke marketplace gagal untuk toko '
                . implode(', ', array_keys($gagal)) . ': ' . implode('; ', array_unique($gagal))
                . '. Tekan "Sync Harga ke Online" di Jubelio (pilih toko Noud saja).',
            'meta'       => ['store_ids' => $toko, 'gagal' => $gagal],
        ]);

        return 'Belum diteruskan ke marketplace untuk toko ' . implode(', ', array_keys($gagal))
            . ' — tekan "Sync Harga ke Online" di Jubelio.';
    }

    /**
     * store_id Jubelio milik mitra dropship — harga jualnya urusan partner, ERP tak boleh
     * menulis maupun memicu sinkron harga ke toko ini.
     *
     * @return array<int,int>
     */
    private function tokoMitra(): array
    {
        return \App\Modules\Marketplace\Jubelio\Models\JubelioChannelMap::query()
            ->whereIn('customer_id', \App\Modules\Sales\Models\MitraDropship::query()->select('customer_id'))
            ->pluck('store')
            ->filter(fn ($s) => ctype_digit((string) $s))
            ->map(fn ($s) => (int) $s)
            ->all();
    }

    /**
     * Toko tujuan sinkron harga: yang diminta, atau (harga dasar) semua toko aktif yang
     * terpetakan dengan store_id — dikurangi toko mitra.
     *
     * @param array<int,int>|null $storeIds
     * @return array<int,int>
     */
    private function tokoSinkronHarga(?array $storeIds): array
    {
        $toko = $storeIds ?? \App\Modules\Marketplace\Jubelio\Models\JubelioChannelMap::query()
            ->where('is_active', true)
            ->pluck('store')
            ->filter(fn ($s) => ctype_digit((string) $s))
            ->all();

        $toko = array_values(array_unique(array_filter(array_map('intval', $toko))));
        sort($toko);

        return array_values(array_diff($toko, $this->tokoMitra()));
    }

    /**
     * Dorong BERAT satu produk ke Jubelio (gram).
     *
     * Berat dipisah dari harga, bukan dititipkan ke pushPrice(), karena
     * endpoint-nya memang lain: harga lewat price-list, berat lewat objek
     * produk yang harus dibaca-ubah-kirim. Menggabungkannya berarti satu
     * kegagalan berat ikut membatalkan harga yang sebenarnya sudah masuk.
     *
     * @return array{ok:bool, message:string}
     */
    public function pushWeight(Product $product, ?int $grams = null): array
    {
        $grams = (int) ($grams ?? $product->weight_gram ?? 0);

        if ($grams <= 0) {
            return ['ok' => false, 'message' => 'Berat produk belum diisi.'];
        }

        if (!$product->jubelio_item_id || !$product->jubelio_item_group_id) {
            $cocok = $this->cocokkan($product);
            if (!$cocok['ok']) {
                JubelioSyncLog::record(JubelioSyncLog::TYPE_PRODUCT, JubelioSyncLog::SKIP, $product->name, [
                    'reference'  => $product->sku,
                    'product_id' => $product->id,
                    'message'    => 'Belum ter-match ke item Jubelio. ' . $cocok['alasan'],
                ]);
                return ['ok' => false, 'message' => 'Belum ter-match ke item Jubelio. ' . $cocok['alasan']];
            }
            $product->refresh();
        }

        $resp = $this->client->updateItemWeight(
            (int) $product->jubelio_item_id,
            (int) $product->jubelio_item_group_id,
            $grams
        );

        if (!$resp['success']) {
            JubelioSyncLog::record(JubelioSyncLog::TYPE_PRODUCT, JubelioSyncLog::FAIL, $product->name, [
                'reference'  => $product->sku,
                'product_id' => $product->id,
                'message'    => $resp['error'] ?: 'Gagal mengirim berat ke Jubelio.',
                'meta'       => ['weight_gram' => $grams],
            ]);
            return ['ok' => false, 'message' => $resp['error'] ?: 'Gagal mengirim berat ke Jubelio.'];
        }

        JubelioSyncLog::record(JubelioSyncLog::TYPE_PRODUCT, JubelioSyncLog::OK, $product->name, [
            'reference'  => $product->sku,
            'product_id' => $product->id,
            'message'    => 'Berat dikirim: ' . number_format($grams, 0, ',', '.') . ' gram',
            'meta'       => ['weight_gram' => $grams],
        ]);

        return ['ok' => true, 'message' => 'Berat ' . number_format($grams, 0, ',', '.') . ' gram terkirim.'];
    }

    /**
     * Dorong harga KHUSUS TOKO (bukan harga dasar) — dipakai Analisa ▸ Harga Produk supaya
     * tiap marketplace boleh berharga beda sesuai potongannya masing-masing.
     *
     * Harga per toko menimpa harga dasar di Jubelio; harga dasar sendiri tidak disentuh,
     * jadi toko yang tidak dikirimi harga khusus tetap ikut harga web. Satu kanal bisa
     * punya lebih dari satu toko (TikTok & Tokopedia) — semuanya dikirimi harga yang sama
     * dalam satu panggilan, supaya tidak ada toko yang tertinggal separuh jalan.
     *
     * @param array<int,int> $storeIds store_id Jubelio tujuan
     * @return array{ok:bool, message:string}
     */
    public function pushStorePrice(Product $product, array $storeIds, float $price): array
    {
        $storeIds = array_values(array_unique(array_filter(array_map('intval', $storeIds))));

        // Toko mitra dropship milik partner: harga jualnya urusan partner, ERP tak boleh
        // menimpanya. Harga DASAR (store_id -1) tetap ditulis, tapi sinkron ke marketplace
        // hanya diminta per toko Noud (teruskanKeMarketplace), jadi tak sampai ke toko mitra.
        $storeIds = array_values(array_diff($storeIds, $this->tokoMitra()));

        if (empty($storeIds)) {
            return ['ok' => false, 'message' => 'Kanal ini belum punya toko Jubelio yang dipetakan.'];
        }
        if ($price <= 0) {
            return ['ok' => false, 'message' => 'Harga belum diisi.'];
        }

        if (!$product->jubelio_item_id || !$product->jubelio_item_group_id) {
            $cocok = $this->cocokkan($product);
            if (!$cocok['ok']) {
                $message = 'Belum ter-match ke item Jubelio. ' . $cocok['alasan'];
                JubelioSyncLog::record(
                    JubelioSyncLog::TYPE_PRICE,
                    $cocok['gangguan'] ? JubelioSyncLog::FAIL : JubelioSyncLog::SKIP,
                    $product->name,
                    [
                        'reference'  => $product->sku,
                        'product_id' => $product->id,
                        'message'    => $message,
                    ]
                );

                return ['ok' => false, 'message' => $message];
            }
            $product->refresh();
        }

        $resp = $this->client->updatePrices(array_map(fn ($storeId) => [
            'item_group_id' => (int) $product->jubelio_item_group_id,
            'item_id'       => (int) $product->jubelio_item_id,
            'price'         => $price,
            'store_id'      => (string) $storeId,
        ], $storeIds));

        $stores = implode(', ', $storeIds);

        if (!$resp['success']) {
            // Tidak ada jawaban BUKAN berarti tidak terjadi. Timeout dan 502 datang dari
            // perjalanan pulangnya; Jubelio sering sudah menulis harganya sebelum koneksi
            // putus. Dibiarkan sebagai "gagal", akibatnya dua-duanya buruk: orangnya
            // membaca kabar gagal yang tidak benar lalu mengirim ulang, dan `pushed_price`
            // tetap kosong sehingga halaman Website menandai kanal ini seolah belum pernah
            // dikirimi — padahal tokonya sudah menjual di harga yang benar.
            //
            // Karena itu ditanyakan balik satu kali: harga berapa yang sekarang dipegang
            // Jubelio. Kalau ternyata sudah angka yang barusan dikirim, pengirimannya
            // memang berhasil dan dilaporkan begitu — dengan sebabnya disebut apa adanya.
            // Penolakan sungguhan (harga ditolak, SKU salah) tidak ikut lolos: harganya
            // akan terbaca angka lama, dan jalur gagal tetap berlaku.
            $cek = $this->verifyStorePrice($product, $storeIds, $price);

            if ($cek['ok'] && $cek['sesuai']) {
                $catatan = 'Jubelio tidak menjawab (' . ($resp['error'] ?: 'tanpa keterangan')
                    . '), tapi dicek balik harganya sudah benar.';

                JubelioSyncLog::record(JubelioSyncLog::TYPE_PRICE, JubelioSyncLog::OK, $product->name, [
                    'reference'  => $product->sku,
                    'product_id' => $product->id,
                    'message'    => 'Harga toko (' . implode(', ', $storeIds) . ') dikirim: '
                        . number_format($price, 0, ',', '.') . ' — ' . $catatan,
                    'meta'       => ['price' => $price, 'store_ids' => $storeIds, 'dipastikan_lewat' => 'cek balik'],
                ]);

                return [
                    'ok'      => true,
                    'message' => 'Harga ' . number_format($price, 0, ',', '.') . ' terkirim ke toko '
                        . implode(', ', $storeIds) . '. ' . $catatan . ' ' . $this->teruskanKeMarketplace($product, $storeIds),
                ];
            }

            Log::warning('Jubelio harga toko: push gagal', ['product' => $product->id, 'stores' => $storeIds, 'error' => $resp['error']]);
            JubelioSyncLog::record(JubelioSyncLog::TYPE_PRICE, JubelioSyncLog::FAIL, $product->name, [
                'reference'  => $product->sku,
                'product_id' => $product->id,
                'message'    => $resp['error'] ?: 'Gagal mengirim harga toko ke Jubelio.',
                'meta'       => ['price' => $price, 'store_ids' => $storeIds],
            ]);

            return ['ok' => false, 'message' => $resp['error'] ?: 'Gagal mengirim harga ke Jubelio.'];
        }

        JubelioSyncLog::record(JubelioSyncLog::TYPE_PRICE, JubelioSyncLog::OK, $product->name, [
            'reference'  => $product->sku,
            'product_id' => $product->id,
            'message'    => 'Harga toko (' . $stores . ') dikirim: ' . number_format($price, 0, ',', '.'),
            'meta'       => ['price' => $price, 'store_ids' => $storeIds],
        ]);

        return ['ok' => true, 'message' => 'Harga ' . number_format($price, 0, ',', '.') . ' terkirim ke toko ' . $stores . '. '
            . $this->teruskanKeMarketplace($product, $storeIds)];
    }

    /**
     * Tarik harga yang SEDANG dipegang Jubelio untuk sederet toko, simpan sebagai rekaman.
     *
     * Satu panggilan API per produk — karena itu ini pekerjaan tombol/perintah, bukan
     * sesuatu yang boleh terjadi saat halaman dibuka. Halaman Harga memuat ratusan produk;
     * menariknya sambil merender berarti ratusan panggilan ke Jubelio setiap kali seseorang
     * menekan F5.
     *
     * Produk yang belum ter-match ke item Jubelio TIDAK dipaksa dicocokkan di sini: itu
     * pekerjaan matchAll(), dan mencampurnya membuat satu SKU salah ketik menghabiskan
     * kuota panggilan untuk seluruh katalog. Ia dicatat sebagai baris tanpa harga beserta
     * alasannya, supaya kolomnya kosong DENGAN keterangan.
     *
     * Dibatasi $limit per panggilan, dan yang PALING LAMA tidak diperbarui dikerjakan lebih
     * dulu. Tanpa batas, satu klik pada katalog ratusan produk berarti ratusan panggilan
     * berurutan dalam satu permintaan web — yang berakhir sebagai timeout, dengan sebagian
     * harga sudah tersimpan dan sebagian belum, tanpa ada yang tahu sampai mana. Dengan
     * urutan tertua-dulu, menekan tombolnya berkali-kali selalu maju, tidak pernah berputar
     * di produk yang itu-itu saja. Untuk menyapu seluruh katalog sekaligus, pakai perintah
     * `jubelio:tarik-harga` yang tidak terikat batas waktu permintaan web.
     *
     * @param  array<int,int> $storeIds
     * @return array{terisi:int, kosong:int, gagal:int, sisa:int}
     */
    public function pullStorePrices(array $storeIds, ?iterable $products = null, int $limit = 60): array
    {
        $stats    = ['terisi' => 0, 'kosong' => 0, 'gagal' => 0, 'sisa' => 0];
        $storeIds = array_values(array_filter(array_map('intval', $storeIds)));

        if (empty($storeIds) || !$this->client->isReady()) {
            return $stats;
        }

        if ($products === null) {
            $semua = Product::where('sync_to_jubelio', true)
                ->whereNotNull('sku')->where('sku', '!=', '')->get();

            // Rekaman paling basi (dan yang belum pernah ada) naik ke depan antrean.
            $tertua = JubelioStorePrice::whereIn('store_id', $storeIds)
                ->selectRaw('product_id, MIN(fetched_at) as tertua')
                ->groupBy('product_id')->pluck('tertua', 'product_id');

            $urut     = $semua->sortBy(fn ($p) => $tertua[$p->id] ?? '')->values();
            $products = $urut->take($limit);
            $stats['sisa'] = max(0, $urut->count() - $products->count());
        }

        foreach ($products as $product) {
            $stats[$this->tarikHargaSatuProduk($product, $storeIds)['status']]++;
        }

        JubelioSyncLog::record(JubelioSyncLog::TYPE_PRICE, JubelioSyncLog::OK, 'Tarik harga marketplace', [
            'message' => sprintf('Toko %s — %d terisi, %d kosong, %d gagal, %d belum giliran.',
                implode(', ', $storeIds), $stats['terisi'], $stats['kosong'], $stats['gagal'], $stats['sisa']),
            'meta'    => $stats + ['store_ids' => $storeIds],
        ]);

        return $stats;
    }

    /**
     * Tanya Jubelio harga satu produk lalu rekam apa adanya — inti dari pullStorePrices,
     * berdiri sendiri supaya verifikasi sesudah kirim tidak perlu menyeret antrean,
     * batas, dan catatan ringkasan yang hanya masuk akal untuk penarikan borongan.
     *
     * @param  array<int,int> $storeIds
     * @return array{status:'terisi'|'kosong'|'gagal', per_toko:array<int,?float>, note:?string}
     */
    private function tarikHargaSatuProduk(Product $product, array $storeIds): array
    {
        if (!$product->jubelio_item_id) {
            $note = 'Produk belum ter-match ke item Jubelio.';
            $this->rekamHarga($product, $storeIds, [], $note);

            return ['status' => 'kosong', 'per_toko' => [], 'note' => $note];
        }

        $hasil = $this->client->getStorePrices(
            (int) $product->jubelio_item_id,
            (int) ($product->jubelio_item_group_id ?: 0)
        );

        if (!$hasil['ok']) {
            $this->rekamHarga($product, $storeIds, [], $hasil['reason']);

            return ['status' => 'gagal', 'per_toko' => [], 'note' => $hasil['reason']];
        }

        // Toko yang tidak punya harga khusus memang dijual di harga dasar — itu jawaban
        // yang sah, bukan kegagalan, dan harus terbaca begitu di layar.
        $perToko = [];
        foreach ($storeIds as $storeId) {
            $perToko[$storeId] = $hasil['prices'][$storeId] ?? $hasil['base'];
        }

        $adaHarga = (bool) array_filter($perToko, fn ($v) => $v !== null);
        $note     = $adaHarga ? null : 'Jubelio tidak memberi harga untuk toko ini.';
        $this->rekamHarga($product, $storeIds, $perToko, $note);

        return [
            'status'   => $adaHarga ? 'terisi' : 'kosong',
            'per_toko' => $perToko,
            'note'     => $note,
            // Toko yang benar-benar punya baris harga di Jubelio. Di Jubelio baris itu ada
            // untuk toko tempat produknya tayang; toko tanpa baris biasanya tidak memajang
            // produk ini sama sekali (terbukti 18 Des 2026: AM-30x30x6 tak punya baris
            // TikTok, dan memang tidak dijual di TikTok).
            'listing'  => array_values(array_intersect($storeIds, array_map('intval', array_keys($hasil['prices'])))),
        ];
    }

    /**
     * Tanya balik sesudah mengirim: harga yang SEKARANG dipegang Jubelio berapa?
     *
     * `pushStorePrice` yang menjawab "ok" cuma berarti API-nya menerima permintaan kita.
     * Satu panggilan tambahan di detik yang sama menjadikannya "harganya memang sudah
     * berganti" — dan hasilnya sekalian mengisi kolom "Di marketplace", jadi kolom itu
     * hidup tanpa perlu menyapu seluruh katalog.
     *
     * Yang dilaporkan sengaja bukan cuma cocok/tidak: Jubelio kadang belum sempat
     * memproses, dan itu beda maknanya dengan harga yang diubah orang lain dari luar ERP.
     * Membedakannya bukan tugas fungsi ini — tugasnya menyajikan angkanya apa adanya.
     *
     * @param  array<int,int> $storeIds
     * @return array{ok:bool, sesuai:bool, per_toko:array<int,?float>, harga:?float, message:?string}
     */
    public function verifyStorePrice(Product $product, array $storeIds, float $expected): array
    {
        $storeIds = array_values(array_unique(array_filter(array_map('intval', $storeIds))));
        $kosong   = ['ok' => false, 'sesuai' => false, 'per_toko' => [], 'harga' => null];

        if (empty($storeIds) || !$this->client->isReady()) {
            return $kosong + ['message' => 'Jubelio belum tersambung.'];
        }

        $hasil = $this->tarikHargaSatuProduk($product, $storeIds);

        if ($hasil['status'] !== 'terisi') {
            return $kosong + ['message' => $hasil['note'] ?: 'Jubelio tidak memberi harga untuk toko ini.'];
        }

        // Bila sebagian toko punya baris harga, hanya toko itu yang dinilai. Toko tanpa
        // baris tidak memajang produknya, jadi "harga dasar" yang terbaca untuknya bukan
        // harga jual siapa pun — menilainya hanya melahirkan alarm palsu "beda" (18 Des 2026:
        // seluruh kenaikan Tempat Brosur tertandai PERIKSA karena toko Lazada tanpa listing).
        // Tanpa baris sama sekali → perilaku lama: semua toko dinilai terhadap harga dasar.
        $listing  = $hasil['listing'] ?? [];
        $dinilai  = $listing ?: $storeIds;
        $perNilai = array_intersect_key($hasil['per_toko'], array_flip($dinilai));

        $terbaca = array_filter($perNilai, fn ($v) => $v !== null);
        $beda    = array_filter($terbaca, fn ($v) => abs((float) $v - $expected) >= 1);
        $seragam = collect($terbaca)->map(fn ($v) => round((float) $v))->unique();

        return [
            'ok'       => true,
            // Toko yang tidak menjawab TIDAK ikut dihitung "cocok": separuh terverifikasi
            // dibaca sebagai terverifikasi persis di saat yang paling perlu diperiksa.
            'sesuai'   => empty($beda) && count($terbaca) === count($dinilai),
            'per_toko' => $hasil['per_toko'],
            'tanpa_listing' => $listing ? array_values(array_diff($storeIds, $listing)) : [],
            // Satu angka hanya bila semua toko sepakat — sama seperti di tabel harga.
            'harga'    => $seragam->count() === 1 ? (float) reset($terbaca) : null,
            'message'  => null,
        ];
    }

    /** @param array<int,?float> $perToko */
    private function rekamHarga(Product $product, array $storeIds, array $perToko, ?string $note): void
    {
        foreach ($storeIds as $storeId) {
            JubelioStorePrice::updateOrCreate(
                ['product_id' => $product->id, 'store_id' => $storeId],
                [
                    'price'      => $perToko[$storeId] ?? null,
                    'note'       => $note,
                    'fetched_at' => now(),
                ]
            );
        }
    }

    /**
     * Ekstrak [item_id, item_group_id] dari respons item Jubelio.
     *
     * Bentuk respons /inventory/items/by-sku adalah objek ITEM-GROUP: `item_group_id` ada
     * di tingkat atas, tapi `item_id` TIDAK — ia hidup di dalam `product_skus[]`, satu baris
     * per variasi. Membaca `item_id` dari tingkat atas selalu menghasilkan null, dan produk
     * yang sebenarnya ada di Jubelio dilaporkan "SKU tidak ditemukan".
     *
     * Barisnya dipilih lewat `item_code` yang sama persis dengan SKU yang diminta — satu
     * grup bisa berisi banyak variasi, jadi mengambil baris pertama begitu saja berarti
     * harga varian A bisa terkirim ke varian B.
     */
    private function extractIds($data, ?string $sku = null): array
    {
        if (!is_array($data)) {
            return [null, null];
        }
        $node = $data;
        if (isset($data['items'][0]) && is_array($data['items'][0])) {
            $node = $data['items'][0];
        } elseif (isset($data['data'][0]) && is_array($data['data'][0])) {
            $node = $data['data'][0];
        }

        $groupId = $node['item_group_id'] ?? $data['item_group_id'] ?? null;
        $itemId  = $node['item_id'] ?? $data['item_id'] ?? null;

        if (!$itemId) {
            $rows = $node['product_skus'] ?? $data['product_skus'] ?? [];
            if (is_array($rows) && $rows) {
                $pilihan = null;
                if ($sku !== null && $sku !== '') {
                    foreach ($rows as $row) {
                        if (is_array($row) && isset($row['item_code'])
                            && strcasecmp(trim((string) $row['item_code']), trim($sku)) === 0) {
                            $pilihan = $row;
                            break;
                        }
                    }
                }
                // Tanpa SKU pembanding, baris tunggal masih tak ambigu; lebih dari satu
                // variasi tanpa kecocokan item_code sengaja dibiarkan null.
                if ($pilihan === null && count($rows) === 1 && is_array($rows[0] ?? null)) {
                    $pilihan = $rows[0];
                }
                if (is_array($pilihan)) {
                    $itemId  = $pilihan['item_id'] ?? null;
                    $groupId = $pilihan['item_group_id'] ?? $groupId;
                }
            }
        }

        return [$itemId ? (int) $itemId : null, $groupId ? (int) $groupId : null];
    }
}
