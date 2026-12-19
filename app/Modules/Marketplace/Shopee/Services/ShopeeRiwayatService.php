<?php

namespace App\Modules\Marketplace\Shopee\Services;

use App\Modules\Marketplace\Shopee\Models\ShopeeShop;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Riwayat penjualan Shopee sejak toko berdiri → shopee_riwayat_penjualan (BAHAN ANALISA SAJA).
 *
 * Tidak menyentuh shopee_orders, SO, stok, maupun jurnal — pembukuan ERP baru mulai Juni 2026
 * (owner 19 Des 2026). Data pembeli tidak diminta dan tidak disimpan.
 *
 * Shopee membatasi get_order_list 15 hari per panggilan, jadi bertahun-tahun = ratusan jendela.
 * Tiap jendela dicatat di shopee_riwayat_jendela; jendela yang ditarik ≥ 30 hari setelah ia
 * berakhir dianggap final (status pesanan sudah tak berubah) dan dilewati pada jalan berikutnya,
 * sehingga penarikan yang terputus cukup diulang.
 */
class ShopeeRiwayatService
{
    public const JENDELA_HARI = 15;
    public const FINAL_SETELAH_HARI = 30;

    /** Jeda antar panggilan API (mikrodetik) supaya tidak menabrak batas laju Shopee. */
    public int $jedaUs = 200_000;

    /** @var array<string,int>|null sku → product_id */
    private ?array $petaSku = null;

    public function __construct(private ShopeeClient $client) {}

    /**
     * @param  callable(string):void|null  $lapor
     * @return array{jendela:int, dilewati:int, pesanan:int, baris:int}
     */
    public function tarik(ShopeeShop $shop, Carbon $dari, Carbon $sampai, ?callable $lapor = null): array
    {
        $hasil = ['jendela' => 0, 'dilewati' => 0, 'pesanan' => 0, 'baris' => 0];

        for ($awal = $dari->copy(); $awal->lt($sampai); $awal->addDays(self::JENDELA_HARI)) {
            $akhir = $awal->copy()->addDays(self::JENDELA_HARI)->subSecond()->min($sampai);

            $catatan = DB::table('shopee_riwayat_jendela')
                ->where('shop_id', $shop->shop_id)->where('dari', $awal->toDateTimeString())->first();
            if ($catatan && $catatan->selesai_at
                && Carbon::parse($catatan->sampai)->lte(Carbon::parse($catatan->selesai_at)->subDays(self::FINAL_SETELAH_HARI))) {
                $hasil['dilewati']++;
                continue;
            }

            [$pesanan, $baris] = $this->tarikJendela($shop, $awal, $akhir);

            DB::table('shopee_riwayat_jendela')->updateOrInsert(
                ['shop_id' => $shop->shop_id, 'dari' => $awal->toDateTimeString()],
                ['sampai' => $akhir->toDateTimeString(), 'pesanan' => $pesanan, 'baris' => $baris,
                 'selesai_at' => now(), 'updated_at' => now(), 'created_at' => $catatan->created_at ?? now()],
            );

            $hasil['jendela']++;
            $hasil['pesanan'] += $pesanan;
            $hasil['baris']   += $baris;
            if ($lapor) $lapor($awal->format('Y-m-d') . ' s/d ' . $akhir->format('Y-m-d') . ": $pesanan pesanan");
        }

        return $hasil;
    }

    /** @return array{0:int,1:int} [jumlah pesanan, jumlah baris] */
    private function tarikJendela(ShopeeShop $shop, Carbon $awal, Carbon $akhir): array
    {
        $sns = [];
        $cursor = '';
        do {
            $r = $this->panggil($shop, '/api/v2/order/get_order_list', [
                'time_range_field' => 'create_time',
                'time_from'        => $awal->timestamp,
                'time_to'          => $akhir->timestamp,
                'page_size'        => 100,
                'cursor'           => $cursor,
            ]);
            foreach ($r['order_list'] ?? [] as $o) $sns[] = (string) $o['order_sn'];
            $cursor = (string) ($r['next_cursor'] ?? '');
        } while (!empty($r['more']) && $cursor !== '');

        $sns = array_values(array_unique($sns));
        $baris = 0;
        foreach (array_chunk($sns, 50) as $kelompok) {
            $r = $this->panggil($shop, '/api/v2/order/get_order_detail', [
                'order_sn_list'            => implode(',', $kelompok),
                'response_optional_fields' => 'item_list,total_amount',
            ]);
            foreach ($r['order_list'] ?? [] as $d) {
                $baris += $this->simpan($shop, $d);
            }
        }

        return [count($sns), $baris];
    }

    /** Ganti seluruh baris satu pesanan (status bisa berubah, mis. jadi CANCELLED). */
    private function simpan(ShopeeShop $shop, array $d): int
    {
        $sn = (string) $d['order_sn'];
        $dibuat = isset($d['create_time'])
            ? Carbon::createFromTimestamp($d['create_time'], config('app.timezone'))->toDateTimeString() : null;

        // Satu barang bisa muncul dua kali (paket diskon / hadiah): dijumlahkan per item+model.
        $rows = [];
        foreach ($d['item_list'] ?? [] as $it) {
            $kunci = ($it['item_id'] ?? 0) . ':' . ($it['model_id'] ?? 0);
            $sku = trim((string) (($it['model_sku'] ?? '') !== '' ? $it['model_sku'] : ($it['item_sku'] ?? ''))) ?: null;
            $qty = (int) ($it['model_quantity_purchased'] ?? 0);
            if (isset($rows[$kunci])) {
                $rows[$kunci]['qty'] += $qty;
                continue;
            }
            $rows[$kunci] = [
                'shop_id'      => $shop->shop_id,
                'order_sn'     => $sn,
                'dibuat_at'    => $dibuat,
                'status'       => isset($d['order_status']) ? mb_substr((string) $d['order_status'], 0, 30) : null,
                'item_id'      => (int) ($it['item_id'] ?? 0),
                'model_id'     => (int) ($it['model_id'] ?? 0),
                'sku'          => $sku ? mb_substr($sku, 0, 100) : null,
                'nama'         => isset($it['item_name']) ? mb_substr((string) $it['item_name'], 0, 255) : null,
                'nama_model'   => ($it['model_name'] ?? '') !== '' ? mb_substr((string) $it['model_name'], 0, 255) : null,
                'qty'          => $qty,
                'harga_asli'   => $it['model_original_price'] ?? null,
                'harga_diskon' => $it['model_discounted_price'] ?? null,
                'product_id'   => $sku ? ($this->petaSku()[$sku] ?? null) : null,
                'created_at'   => now(),
                'updated_at'   => now(),
            ];
        }

        DB::transaction(function () use ($shop, $sn, $rows) {
            DB::table('shopee_riwayat_penjualan')->where('shop_id', $shop->shop_id)->where('order_sn', $sn)->delete();
            if ($rows) DB::table('shopee_riwayat_penjualan')->insert(array_values($rows));
        });

        return count($rows);
    }

    private function panggil(ShopeeShop $shop, string $path, array $params): array
    {
        if ($this->jedaUs > 0) usleep($this->jedaUs);
        return $this->client->panggil($shop, 'GET', $path, $params);
    }

    /** @return array<string,int> */
    private function petaSku(): array
    {
        return $this->petaSku ??= DB::table('products')->whereNotNull('sku')->pluck('id', 'sku')->all();
    }
}
