<?php

namespace Tests\Feature\Marketplace\Shopee;

use App\Core\Inventory\Product;
use App\Modules\Marketplace\Shopee\Models\ShopeeShop;
use App\Modules\Marketplace\Shopee\Services\ShopeeRiwayatService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Riwayat penjualan Shopee untuk analisa: tersimpan terpisah, tanpa SO/stok/jurnal/data pembeli,
 * dan jendela yang sudah final tidak ditarik ulang.
 */
class ShopeeRiwayatTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'https://openplatform.sandbox.test-stable.shopee.sg';

    private ShopeeShop $shop;
    private int $listCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.shopee' => ['partner_id' => '1000001', 'partner_key' => 'kunci-rahasia-uji', 'env' => 'test']]);
        $this->shop = ShopeeShop::create([
            'shop_id' => 555, 'env' => 'test', 'access_token' => 'a', 'refresh_token' => 'r',
            'access_expires_at' => now()->addHours(3), 'refresh_expires_at' => now()->addDays(20), 'terhubung_at' => now(),
        ]);
        Product::create(['sku' => 'AM-40x30x6-LEX', 'name' => 'Mahar', 'sale_type' => 'ready', 'base_unit' => 'pcs',
            'base_price' => 100000, 'is_active' => true, 'is_sellable' => true]);

        Http::fake([
            self::HOST . '/api/v2/order/get_order_list*' => function ($req) {
                $this->listCalls++;
                parse_str(parse_url($req->url(), PHP_URL_QUERY), $q);
                // Hanya jendela yang memuat 10 Mei 2025 yang berisi pesanan.
                $ada = (int) $q['time_from'] <= Carbon::parse('2025-05-10')->timestamp
                    && (int) $q['time_to'] >= Carbon::parse('2025-05-10')->timestamp;
                return Http::response(['response' => [
                    'order_list' => $ada ? [['order_sn' => 'SN1'], ['order_sn' => 'SN2']] : [],
                    'more' => false, 'next_cursor' => ''], 'error' => '']);
            },
            self::HOST . '/api/v2/order/get_order_detail*' => Http::response(['response' => ['order_list' => [
                ['order_sn' => 'SN1', 'order_status' => 'COMPLETED', 'create_time' => Carbon::parse('2025-05-10 10:00')->timestamp,
                 'buyer_username' => 'rahasia', 'recipient_address' => ['name' => 'Budi'],
                 'item_list' => [
                     ['item_id' => 7, 'model_id' => 70, 'item_sku' => '', 'model_sku' => 'AM-40x30x6-LEX', 'item_name' => 'Box Mahar',
                      'model_name' => 'Landscape', 'model_quantity_purchased' => 2, 'model_original_price' => 120000, 'model_discounted_price' => 115000],
                     // baris kembar (paket diskon) dijumlahkan
                     ['item_id' => 7, 'model_id' => 70, 'item_sku' => '', 'model_sku' => 'AM-40x30x6-LEX', 'item_name' => 'Box Mahar',
                      'model_name' => 'Landscape', 'model_quantity_purchased' => 1, 'model_original_price' => 120000, 'model_discounted_price' => 115000],
                 ]],
                ['order_sn' => 'SN2', 'order_status' => 'CANCELLED', 'create_time' => Carbon::parse('2025-05-10 11:00')->timestamp,
                 'item_list' => [['item_id' => 8, 'model_id' => 0, 'item_sku' => 'SKU-LAMA', 'model_sku' => '', 'item_name' => 'Lama',
                                  'model_name' => '', 'model_quantity_purchased' => 1, 'model_original_price' => 5000, 'model_discounted_price' => 5000]]],
            ]], 'error' => '']),
        ]);
    }

    private function svc(): ShopeeRiwayatService
    {
        $s = app(ShopeeRiwayatService::class);
        $s->jedaUs = 0;
        return $s;
    }

    public function test_riwayat_tersimpan_terpisah_tanpa_pembukuan_dan_data_pembeli(): void
    {
        $h = $this->svc()->tarik($this->shop, Carbon::parse('2025-05-01'), Carbon::parse('2025-05-31 23:59:59'));

        $this->assertSame(3, $h['jendela']);
        $this->assertSame(2, $h['pesanan']);

        $mahar = DB::table('shopee_riwayat_penjualan')->where('order_sn', 'SN1')->get();
        $this->assertCount(1, $mahar);
        $this->assertSame(3, (int) $mahar[0]->qty);
        $this->assertSame('AM-40x30x6-LEX', $mahar[0]->sku);
        $this->assertNotNull($mahar[0]->product_id);
        $this->assertSame('COMPLETED', $mahar[0]->status);

        $lama = DB::table('shopee_riwayat_penjualan')->where('order_sn', 'SN2')->first();
        $this->assertSame('SKU-LAMA', $lama->sku);
        $this->assertNull($lama->product_id);
        $this->assertSame('CANCELLED', $lama->status);

        // Pembukuan & banding tidak tersentuh, data pembeli tidak tersimpan.
        $this->assertSame(0, DB::table('sales_orders')->count());
        $this->assertSame(0, DB::table('shopee_orders')->count());
        $this->assertSame(0, DB::table('journals')->count());
        $this->assertStringNotContainsString('Budi', json_encode(DB::table('shopee_riwayat_penjualan')->get()));
    }

    public function test_jendela_final_dilewati_dan_ulang_tidak_dobel(): void
    {
        $this->svc()->tarik($this->shop, Carbon::parse('2025-05-01'), Carbon::parse('2025-05-31 23:59:59'));
        $panggilan = $this->listCalls;

        $h = $this->svc()->tarik($this->shop, Carbon::parse('2025-05-01'), Carbon::parse('2025-05-31 23:59:59'));

        $this->assertSame(3, $h['dilewati']);
        $this->assertSame(0, $h['jendela']);
        $this->assertSame($panggilan, $this->listCalls);
        $this->assertSame(2, DB::table('shopee_riwayat_penjualan')->count());
    }

    public function test_jendela_baru_ditarik_ulang_karena_status_masih_bisa_berubah(): void
    {
        Carbon::setTestNow('2025-05-20');
        $this->svc()->tarik($this->shop, Carbon::parse('2025-05-01'), Carbon::parse('2025-05-15 23:59:59'));
        Carbon::setTestNow('2025-05-25');

        $h = $this->svc()->tarik($this->shop, Carbon::parse('2025-05-01'), Carbon::parse('2025-05-15 23:59:59'));

        $this->assertSame(0, $h['dilewati']);
        $this->assertSame(2, DB::table('shopee_riwayat_penjualan')->count());
        Carbon::setTestNow();
    }
}
