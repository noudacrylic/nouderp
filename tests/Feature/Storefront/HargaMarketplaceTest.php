<?php

namespace Tests\Feature\Storefront;

use App\Core\Inventory\Product;
use App\Models\StoreProduct;
use App\Models\StorefrontSetting;
use App\Modules\Analysis\Models\ProductChannelPrice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 17 Des 2026: harga web = harga dasar (lebih murah). Etalase menampilkan pembanding
 * "Di marketplace Rp X" dari harga kanal Shopee — atau hasil rumus kalau belum ada.
 */
class HargaMarketplaceTest extends TestCase
{
    use RefreshDatabase;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->key = StorefrontSetting::generateKey();
        StorefrontSetting::singleton()->update(['is_active' => true, 'api_key' => $this->key]);
    }

    public function test_varian_membawa_harga_marketplace_sebagai_pembanding(): void
    {
        $denganKanal = $this->sku('KS-K1-M3', 59_400);
        ProductChannelPrice::create(['product_id' => $denganKanal->id, 'channel' => 'shopee', 'price' => 69_950]);
        $tanpaKanal = $this->sku('KS-K2-M3', 59_400);

        $store = StoreProduct::create(['slug' => 'kotak-saran-uji', 'name' => 'Kotak Saran Uji', 'status' => 'published']);
        foreach ([$denganKanal, $tanpaKanal] as $i => $p) {
            $store->variants()->create([
                'product_id' => $p->id, 'variant_label' => $p->sku, 'option_values' => [$p->sku],
                'allow_courier' => true, 'allow_pickup' => true, 'is_default' => $i === 0, 'sort_order' => $i,
            ]);
        }

        $res = $this->withHeaders(['Authorization' => 'Bearer ' . $this->key, 'Accept' => 'application/json'])
            ->getJson('/api/storefront/products/kotak-saran-uji')->assertOk();

        $varian = collect($res->json('data.variants'))->keyBy('product_id');
        $this->assertEquals(59_400, $varian[$denganKanal->id]['price']);
        $this->assertEquals(69_950, $varian[$denganKanal->id]['price_marketplace']);
        // Tanpa harga kanal: rumus Shopee dari harga dasar (59.400 ÷ 0,85 → 69.900).
        $this->assertEquals(69_900, $varian[$tanpaKanal->id]['price_marketplace']);
    }

    private function sku(string $sku, float $harga): Product
    {
        $p = Product::create([
            'sku' => $sku, 'name' => 'Uji ' . $sku, 'sale_type' => 'ready', 'base_unit' => 'pcs',
            'is_active' => true, 'is_sellable' => true,
        ]);
        DB::table('product_prices')->insert([
            'product_id' => $p->id, 'unit_name' => 'pcs', 'channel' => 'default', 'price' => $harga,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $p;
    }
}
