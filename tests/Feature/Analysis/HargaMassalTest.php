<?php

namespace Tests\Feature\Analysis;

use App\Models\MarketplaceConfig;
use App\Modules\Analysis\Models\ProductChannelPrice;
use App\Modules\Marketplace\Jubelio\Models\JubelioChannelMap;
use App\Modules\Marketplace\Jubelio\Services\JubelioClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Peralihan harga 17 Des 2026: harga:kanal-massal (tahap 2) lalu harga:turunkan-dasar (tahap 3).
 *
 * Yang paling dijaga: harga dasar TIDAK boleh turun sebelum setiap toko memegang harga
 * khususnya sendiri — harga dasar = harga master Jubelio yang diteruskan cron ke toko.
 */
class HargaMassalTest extends TestCase
{
    use RefreshDatabase;

    public static array $kiriman = [];

    protected function setUp(): void
    {
        parent::setUp();
        static::$kiriman = [];
        $this->petakanToko('Shopee', 127331);
        $this->petakanToko('Tiktok Shop', 200001);
        $this->petakanToko('Lazada', 300001);
        $this->klienPalsu();
    }

    public function test_tanpa_jalankan_tidak_menulis_apa_pun(): void
    {
        $this->produk('KS-K1-M3', 69_950);

        $this->artisan('harga:kanal-massal')->assertSuccessful();

        $this->assertDatabaseCount('product_channel_prices', 0);
        $this->assertSame([], static::$kiriman);
    }

    public function test_shopee_tetap_kanal_lain_dari_rumus_lalu_dikirim_ke_tokonya(): void
    {
        $id = $this->produk('KS-K1-M3', 69_950);

        $this->artisan('harga:kanal-massal', ['--jalankan' => true, '--jeda' => 0])->assertSuccessful();

        $harga = ProductChannelPrice::where('product_id', $id)->pluck('price', 'channel');
        $this->assertEquals(69_950, $harga['shopee']);          // tidak berubah
        $this->assertEquals(73_900, $harga['tiktok_tokopedia']); // naik sesuai potongan
        $this->assertEquals(69_950, $harga['lazada']);

        // Setiap toko dikirimi harga khususnya sendiri.
        $perToko = collect(static::$kiriman)->flatten(1)->pluck('price', 'store_id');
        $this->assertEquals(69_950, $perToko['127331']);
        $this->assertEquals(73_900, $perToko['200001']);
        $this->assertEquals(69_950, $perToko['300001']);
        $this->assertSame(3, ProductChannelPrice::where('product_id', $id)->whereNotNull('pushed_at')->count());
        // Harga dasar belum disentuh.
        $this->assertEquals(69_950, DB::table('products')->where('id', $id)->value('base_price'));
    }

    public function test_harga_tiktok_lama_yang_lebih_tinggi_dipertahankan(): void
    {
        $id = $this->produk('TBKD-13-T1-M3', 18_999);
        ProductChannelPrice::create(['product_id' => $id, 'channel' => 'tiktok_tokopedia', 'price' => 19_999]);

        $this->artisan('harga:kanal-massal', ['--jalankan' => true, '--jeda' => 0])->assertSuccessful();

        $this->assertEquals(19_999, ProductChannelPrice::where('product_id', $id)->where('channel', 'tiktok_tokopedia')->value('price'));
    }

    public function test_sku_kecualian_dan_jasa_dilewati(): void
    {
        $this->produk('CS1', 30_000);
        $this->produk('AS-EX-3010-KA-STD', 23_900);
        $jasa = $this->produk('SRV00001', 50_000);
        DB::table('products')->where('id', $jasa)->update(['sale_type' => 'service']);

        $this->artisan('harga:kanal-massal', ['--jalankan' => true, '--jeda' => 0])->assertSuccessful();

        $this->assertDatabaseCount('product_channel_prices', 0);
    }

    public function test_harga_dasar_ditolak_turun_sebelum_harga_kanal_terkirim(): void
    {
        $id = $this->produk('KS-K1-M3', 69_950);
        // Shopee sudah, TikTok belum dikirim.
        ProductChannelPrice::create(['product_id' => $id, 'channel' => 'shopee', 'price' => 69_950])
            ->forceFill(['pushed_price' => 69_950, 'pushed_at' => now()])->save();

        $this->artisan('harga:turunkan-dasar', ['--jalankan' => true])
            ->expectsOutputToContain('belum terkirim')
            ->assertSuccessful();

        $this->assertEquals(69_950, DB::table('product_prices')->where('product_id', $id)->value('price'));
    }

    public function test_harga_dasar_turun_sekali_dan_bisa_dipulihkan(): void
    {
        $id = $this->produk('KS-K1-M3', 69_950);
        $this->artisan('harga:kanal-massal', ['--jalankan' => true, '--jeda' => 0])->assertSuccessful();

        $this->artisan('harga:turunkan-dasar', ['--jalankan' => true])->assertSuccessful();

        $this->assertEquals(59_400, DB::table('product_prices')->where('product_id', $id)->value('price'));
        $this->assertEquals(59_400, DB::table('products')->where('id', $id)->value('base_price'));
        // (Penanda jubelio_price_pending dipasang observer harga hanya bila Jubelio aktif —
        // di tes mati; di server cron meneruskan harga dasar baru sebagai harga master.)
        // Harga marketplace tetap.
        $this->assertEquals(69_950, ProductChannelPrice::where('product_id', $id)->where('channel', 'shopee')->value('price'));

        // Dijalankan lagi: tidak turun dua kali.
        $this->artisan('harga:turunkan-dasar', ['--jalankan' => true])
            ->expectsOutputToContain('sudah diturunkan')
            ->assertSuccessful();
        $this->assertEquals(59_400, DB::table('product_prices')->where('product_id', $id)->value('price'));

        $cadangan = collect(glob(storage_path('app/harga/dasar-*.csv')))->sort()->last();
        $this->artisan('harga:turunkan-dasar', ['--pulihkan' => $cadangan])->assertSuccessful();
        $this->assertEquals(69_950, DB::table('product_prices')->where('product_id', $id)->value('price'));
        @unlink($cadangan);
    }

    private function produk(string $sku, float $harga): int
    {
        $id = DB::table('products')->insertGetId([
            'sku' => $sku, 'name' => 'Produk ' . $sku, 'base_price' => $harga, 'sale_type' => 'ready',
            'is_sellable' => 1, 'is_active' => 1, 'sync_to_jubelio' => 1,
            'jubelio_item_id' => 55, 'jubelio_item_group_id' => 550,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('product_prices')->insert([
            'product_id' => $id, 'unit_name' => 'pcs', 'channel' => 'default',
            'price' => $harga, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function petakanToko(string $nama, int $storeId): void
    {
        $customerId = DB::table('customers')->insertGetId([
            'code' => 'C-' . $storeId, 'name' => $nama, 'created_at' => now(), 'updated_at' => now(),
        ]);
        MarketplaceConfig::create([
            'customer_id' => $customerId, 'admin_fee_percent' => 14, 'admin_fee_fixed' => 1_250, 'is_active' => true,
        ]);
        JubelioChannelMap::create(['store' => (string) $storeId, 'customer_id' => $customerId, 'is_active' => true]);
    }

    private function klienPalsu(): void
    {
        $this->app->bind(JubelioClient::class, fn () => new class extends JubelioClient {
            public function __construct() {}

            public function isReady(): bool
            {
                return true;
            }

            public function updatePrices(array $items): array
            {
                HargaMassalTest::$kiriman[] = array_map(fn ($it) => [
                    'store_id' => (string) ($it['store_id'] ?? '-1'), 'price' => (float) $it['price'],
                ], $items);

                return ['success' => true, 'error' => null, 'data' => []];
            }

            public function syncPricesToChannels(array $groupIds, ?int $storeId = null): array
            {
                return ['success' => true, 'error' => null, 'data' => ['status' => 'ok']];
            }

            public function getItem(int $itemId): array
            {
                return ['success' => true, 'error' => null, 'data' => ['product_skus' => []]];
            }
        });
    }
}
