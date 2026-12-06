<?php

namespace Tests\Feature\Marketplace;

use App\Core\Accounting\Account;
use App\Core\Inventory\Product;
use App\Core\Inventory\ProductStock;
use App\Core\Inventory\StockLayer;
use App\Core\Inventory\Warehouse;
use App\Core\Period\AccountingPeriod;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\SalesInvoice;
use App\Modules\Marketplace\Jubelio\Models\JubelioChannelMap;
use App\Modules\Marketplace\Jubelio\Models\JubelioSetting;
use App\Modules\Marketplace\Jubelio\Services\JubelioClient;
use App\Modules\Marketplace\Jubelio\Services\JubelioOrderSyncService;
use App\Modules\Marketplace\Jubelio\Services\JubelioProductSyncService;
use App\Modules\Sales\Models\MitraDropship;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Services\MitraDropshipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/**
 * Pesanan toko MITRA DROPSHIP (toko partner di akun Jubelio yang sama) = penjualan Noud ke
 * partner: harga beli mitra, tanpa ongkir/fee/DP marketplace, dan faktur baru terbit saat
 * pesanan SELESAI.
 */
class JubelioMitraDropshipTest extends TestCase
{
    use RefreshDatabase;

    private const SO_ID = 888;
    private const STORE_MITRA = 5501;

    private int $mitraCustomerId;
    private int $warehouseId;
    private int $productId;
    private MitraDropship $mitra;

    protected function setUp(): void
    {
        parent::setUp();

        $this->warehouseId = Warehouse::firstOrCreate(['name' => 'Gudang Test'])->id;

        $default = Customer::create(['code' => 'CUST-MP', 'name' => 'Shopee Noud', 'is_marketplace' => true, 'is_active' => true]);
        $mitraCust = Customer::create(['code' => 'CUST-MITRA', 'name' => 'Dropship Toko Partner', 'is_marketplace' => true, 'is_active' => true]);
        $this->mitraCustomerId = $mitraCust->id;

        $this->productId = Product::create([
            'sku' => 'AKR-001', 'name' => 'Akrilik A4', 'sale_type' => 'ready', 'base_unit' => 'pcs',
            'jubelio_item_id' => 2001, 'base_price' => 25000, 'is_active' => true, 'is_sellable' => true,
        ])->id;

        $s = JubelioSetting::find(1) ?: new JubelioSetting();
        $s->forceFill([
            'id' => 1, 'username' => 'a@b.com', 'password' => 'secret', 'is_active' => true,
            'base_url' => JubelioSetting::DEFAULT_BASE_URL, 'default_location_id' => 1,
            'default_customer_id' => $default->id, 'default_warehouse_id' => $this->warehouseId,
        ])->save();

        JubelioChannelMap::create(['store' => (string) self::STORE_MITRA, 'customer_id' => $this->mitraCustomerId, 'is_active' => true]);
        $this->mitra = MitraDropship::create(['customer_id' => $this->mitraCustomerId, 'nama_toko' => 'Toko Partner', 'is_active' => true]);

        $this->siapkanAkuntansi();
    }

    private function siapkanAkuntansi(): void
    {
        AccountingPeriod::firstOrCreate(
            ['year' => (int) now()->year, 'month' => (int) now()->month],
            ['start_date' => now()->startOfMonth()->toDateString(), 'end_date' => now()->endOfMonth()->toDateString(), 'status' => 'open']
        );
        $akun = fn (string $code, string $name, string $type, string $normal, string $cat) => Account::firstOrCreate(['code' => $code], [
            'name' => $name, 'type' => $type, 'normal_balance' => $normal, 'account_category' => $cat, 'is_active' => true,
        ])->id;
        $akun('1101', 'Kas', 'asset', 'debit', 'cash');
        $akun('1120', 'Piutang Usaha', 'asset', 'debit', 'receivable');
        $akun('2105', 'Uang Muka Customer', 'liability', 'credit', 'payable');
        $akun('2106', 'Kelebihan Bayar Customer', 'liability', 'credit', 'payable');
        $akun('1130', 'Persediaan', 'asset', 'debit', 'inventory');
        $akun('1203', 'Titipan Ongkir', 'asset', 'debit', 'cash');
        $akun('4001', 'Penjualan', 'revenue', 'credit', 'revenue');
        $akun('4002', 'Pendapatan Tambahan', 'revenue', 'credit', 'revenue');
        $akun('4003', 'Diskon Penjualan', 'revenue', 'debit', 'revenue');
        $akun('5001', 'Harga Pokok Penjualan', 'expense', 'debit', 'expense');

        ProductStock::create(['product_id' => $this->productId, 'warehouse_id' => $this->warehouseId, 'qty_on_hand' => 10]);
        StockLayer::create([
            'product_id' => $this->productId, 'warehouse_id' => $this->warehouseId,
            'qty_in' => 10, 'qty_remaining' => 10, 'unit_cost' => 9000, 'source_type' => 'purchase', 'source_id' => 0,
        ]);
    }

    /** Pesanan toko partner: 2 pcs @25.000 harga jual pembeli + ongkir 12.000. */
    private function pesanan(array $o = []): array
    {
        return array_merge([
            'salesorder_id' => self::SO_ID, 'salesorder_no' => 'SP-MITRA-1',
            'store_name' => 'Toko Partner', 'store_id' => self::STORE_MITRA,
            'customer_name' => 'Pembeli Partner', 'transaction_date' => now()->toDateString(),
            'grand_total' => 56000, 'shipping_cost' => 12000, 'is_paid' => true,
            'items' => [['item_id' => 2001, 'item_code' => 'AKR-001', 'qty' => 2, 'price' => 25000, 'amount' => 50000]],
        ], $o);
    }

    private function sync(array ...$details): JubelioOrderSyncService
    {
        $client = Mockery::mock(JubelioClient::class);
        $client->shouldReceive('isReady')->andReturn(true);
        $client->shouldReceive('getOrder')->andReturnValues(
            array_map(fn ($d) => ['success' => true, 'status' => 200, 'data' => $d, 'error' => null], $details)
        );
        $client->shouldReceive('postCreateInvoice')->andReturn(['success' => true, 'data' => ['id' => 9001]]);
        $this->app->instance(JubelioClient::class, $client);

        return $this->app->make(JubelioOrderSyncService::class);
    }

    private function hargaBeli(float $harga): void
    {
        app(MitraDropshipService::class)->simpanHarga($this->mitra, [$this->productId => $harga], now()->subDay()->toDateString());
    }

    public function test_so_mitra_memakai_harga_beli_tanpa_ongkir_fee_dan_dp(): void
    {
        $this->hargaBeli(15000);

        $link = $this->sync($this->pesanan())->syncOrderById(self::SO_ID);

        $so = SalesOrder::with('items')->find($link->sales_order_id);
        $this->assertSame($this->mitraCustomerId, (int) $so->customer_id);
        $this->assertEqualsWithDelta(15000.0, (float) $so->items->first()->unit_price, 0.01, 'harga baris = harga beli mitra');
        $this->assertEqualsWithDelta(0.0, (float) $so->shipping_cost, 0.01, 'ongkir urusan partner');
        $this->assertEqualsWithDelta(0.0, (float) $so->marketplace_fee, 0.01, 'potongan marketplace urusan partner');
        $this->assertEqualsWithDelta(30000.0, (float) $so->grand_total, 0.01);

        $this->assertTrue((bool) $link->dp_posted, 'tercatat lunas di toko → tak ditahan sebagai belum bayar');
        $this->assertSame(0, CustomerPayment::count(), 'tanpa DP — uang marketplace milik partner');
    }

    public function test_faktur_mitra_baru_terbit_saat_pesanan_selesai(): void
    {
        $this->hargaBeli(15000);

        $svc = $this->sync(
            $this->pesanan(['tracking_number' => 'SPX1']),
            $this->pesanan(['tracking_number' => 'SPX1', 'marked_as_complete' => true]),
        );
        $link = $svc->syncOrderById(self::SO_ID);

        $this->assertTrue((bool) $link->sj_created, 'barang keluar → Surat Jalan');
        $this->assertFalse((bool) $link->invoice_posted, 'belum selesai → belum ditagih');
        $this->assertSame(0, SalesInvoice::count());

        $link = $svc->syncOrderById(self::SO_ID);
        $this->assertTrue((bool) $link->invoice_posted);

        $inv = SalesInvoice::where('sales_order_id', $link->sales_order_id)->firstOrFail();
        $this->assertEqualsWithDelta(30000.0, (float) $inv->grand_total, 0.01, 'faktur = harga beli × qty');
        $this->assertFalse((bool) $inv->fee_at_settlement, 'bukan faktur marketplace');
        $this->assertEqualsWithDelta(0.0, (float) $inv->shipping_cost, 0.01);
        $this->assertEqualsWithDelta(30000.0, (float) $inv->remaining_amount, 0.01, 'piutang penuh ke partner');
    }

    public function test_tombol_proses_tidak_menagih_pesanan_mitra(): void
    {
        $this->hargaBeli(15000);

        $svc = $this->sync($this->pesanan());
        $link = $svc->syncOrderById(self::SO_ID);
        $svc->createDeliveryOnProcess($link);

        $link->refresh();
        $this->assertTrue((bool) $link->sj_created);
        $this->assertFalse((bool) $link->invoice_posted, 'mitra ditagih saat selesai, bukan saat diproses');
        $this->assertSame(0, SalesInvoice::count());
    }

    public function test_harga_beli_kosong_menunda_faktur_lalu_tertagih_setelah_diisi(): void
    {
        $svc = $this->sync($this->pesanan(['tracking_number' => 'SPX1', 'marked_as_complete' => true]));
        $link = $svc->syncOrderById(self::SO_ID);

        $this->assertNotNull($link->sales_order_id, 'pesanan tetap masuk walau harga beli belum ada');
        $this->assertTrue((bool) $link->sj_created);
        $this->assertFalse((bool) $link->invoice_posted, 'faktur bernilai 0 tak boleh terbit');
        $this->assertSame(0, SalesInvoice::count());

        $this->hargaBeli(14000);
        $this->assertSame(1, $svc->terbitkanFakturMitraTertunda());

        $inv = SalesInvoice::where('sales_order_id', $link->sales_order_id)->firstOrFail();
        $this->assertEqualsWithDelta(28000.0, (float) $inv->grand_total, 0.01);
        $this->assertEqualsWithDelta(28000.0, (float) SalesOrder::find($link->sales_order_id)->grand_total, 0.01, 'SO ikut dilengkapi');
    }

    public function test_harga_beli_berubah_menjadi_riwayat_baru(): void
    {
        $svc = app(MitraDropshipService::class);
        $this->assertSame(1, $svc->simpanHarga($this->mitra, [$this->productId => 15000], '2026-01-01'));
        $this->assertSame(0, $svc->simpanHarga($this->mitra, [$this->productId => 15000], '2026-02-01'), 'harga sama tak dicatat');
        $this->assertSame(1, $svc->simpanHarga($this->mitra, [$this->productId => 16000], '2026-03-01'));

        $this->assertEqualsWithDelta(15000.0, $svc->hargaBeli($this->mitra, $this->productId, '2026-02-15'), 0.01);
        $this->assertEqualsWithDelta(16000.0, $svc->hargaBeli($this->mitra, $this->productId, '2026-03-02'), 0.01);
        $this->assertNull($svc->hargaBeli($this->mitra, $this->productId, '2025-12-31'));
    }

    public function test_halaman_mitra_terbuka_dan_simpan_harga(): void
    {
        $this->actingAs(\App\Models\User::factory()->create(['role' => 'super_admin', 'is_active' => true]));
        $this->hargaBeli(15000);
        $this->sync($this->pesanan(['tracking_number' => 'SPX1']))->syncOrderById(self::SO_ID);

        $this->get(route('sales.mitra.index'))->assertOk()->assertSee('Toko Partner');
        $this->get(route('sales.mitra.create'))->assertOk();
        $this->get(route('sales.mitra.edit', $this->mitra->id))->assertOk();
        $this->get(route('sales.mitra.show', $this->mitra->id))->assertOk()->assertSee('SP-MITRA-1');
        $this->get(route('sales.mitra.harga', $this->mitra->id) . '?filter=semua')->assertOk()->assertSee('AKR-001');

        $this->post(route('sales.mitra.harga.simpan', $this->mitra->id), [
            'berlaku_mulai' => now()->toDateString(),
            'harga'         => [$this->productId => '17.500'],
        ])->assertRedirect();
        $this->assertEqualsWithDelta(17500.0, app(MitraDropshipService::class)->hargaBeli($this->mitra, $this->productId), 0.01);
    }

    public function test_pelanggan_marketplace_noud_tidak_boleh_jadi_mitra(): void
    {
        $this->actingAs(\App\Models\User::factory()->create(['role' => 'super_admin', 'is_active' => true]));
        $noud = Customer::where('code', 'CUST-MP')->first();
        \App\Models\MarketplaceConfig::create(['customer_id' => $noud->id, 'admin_fee_percent' => 0, 'admin_fee_fixed' => 0, 'is_active' => true]);

        $this->from(route('sales.mitra.create'))->post(route('sales.mitra.store'), [
            'customer_id' => $noud->id, 'nama_toko' => 'Salah', 'hari_setor' => 1,
        ])->assertSessionHasErrors('customer_id');
        $this->assertSame(1, MitraDropship::count());
    }

    // ───────────────────────── Aplikasi Mitra (/mitra) ─────────────────────────

    private function akunMitra(?MitraDropship $mitra = null): \App\Models\User
    {
        return \App\Models\User::factory()->create([
            'role' => 'mitra', 'is_active' => true, 'mitra_dropship_id' => ($mitra ?? $this->mitra)->id,
        ]);
    }

    public function test_aplikasi_mitra_menampilkan_pesanan_laporan_dan_tagihan(): void
    {
        $this->hargaBeli(15000);
        Product::whereKey($this->productId)->update(['cost_price' => 9876]);
        $svc = $this->sync(
            $this->pesanan(['tracking_number' => 'SPX1']),
            $this->pesanan(['tracking_number' => 'SPX1', 'marked_as_complete' => true]),
        );
        $link = $svc->syncOrderById(self::SO_ID);
        $this->assertEqualsWithDelta(50000.0, (float) $link->fresh()->mitra_nilai_jual, 0.01, 'harga jual toko partner tersimpan');
        $svc->syncOrderById(self::SO_ID); // selesai → berfaktur

        $this->actingAs($this->akunMitra());

        $this->get('/mitra')->assertOk()->assertSee('Toko Partner');
        $this->get('/mitra/katalog')->assertOk()->assertSee('Akrilik A4')->assertSee('Rp 15.000')
            ->assertDontSee('9.876', false); // HPP tak boleh bocor
        $this->get('/mitra/pesanan')->assertOk()->assertSee('SP-MITRA-1')->assertSee('Selesai · ditagih');
        $this->get('/mitra/pesanan?status=selesai')->assertOk()->assertSee('SP-MITRA-1');
        $this->get('/mitra/pesanan?status=proses')->assertOk()->assertDontSee('SP-MITRA-1');
        // Laporan: jual 50.000 − fee 14% (7.000) − beli 30.000 = 13.000
        $this->get('/mitra/laporan')->assertOk()->assertSee('Rp 50.000')->assertSee('Rp 13.000');
        $this->get('/mitra/tagihan')->assertOk()->assertSee('Rp 30.000');
    }

    public function test_mitra_tidak_melihat_pesanan_mitra_lain(): void
    {
        $this->hargaBeli(15000);
        $this->sync($this->pesanan())->syncOrderById(self::SO_ID);

        $lain = MitraDropship::create([
            'customer_id' => Customer::create(['code' => 'CUST-M2', 'name' => 'Mitra Lain', 'is_active' => true])->id,
            'nama_toko' => 'Toko Lain', 'is_active' => true,
        ]);
        $this->actingAs($this->akunMitra($lain));

        $this->get('/mitra/pesanan')->assertOk()->assertSee('Toko Lain')->assertDontSee('SP-MITRA-1');
        $this->get('/mitra/katalog')->assertOk()->assertDontSee('Akrilik A4');
    }

    public function test_akun_mitra_tidak_bisa_membuka_erp_dan_karyawan_tidak_bisa_dashboard(): void
    {
        $this->actingAs($this->akunMitra());
        $this->get('/erp/dashboard')->assertRedirect(url('/mitra'));
        $this->get('/erp/sales/mitra')->assertRedirect(url('/mitra'));
        $this->getJson('/erp/notifikasi')->assertForbidden();
        $this->assertSame(url('/mitra'), user_landing_url());

        $this->actingAs(\App\Models\User::factory()->create(['role' => 'karyawan', 'is_active' => true]));
        $this->get('/erp/dashboard')->assertRedirect(url('/me'));

        $this->actingAs(\App\Models\User::factory()->create(['role' => 'super_admin', 'is_active' => true]));
        $this->get('/mitra')->assertRedirect(url('/erp/dashboard'));
    }

    public function test_mitra_nonaktif_tidak_bisa_masuk_aplikasi(): void
    {
        $user = $this->akunMitra();
        $this->mitra->update(['is_active' => false]);

        $this->actingAs($user)->get('/mitra')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_admin_membuat_akun_mitra(): void
    {
        $this->actingAs(\App\Models\User::factory()->create(['role' => 'super_admin', 'is_active' => true]));

        $this->post(route('sales.mitra.akun', $this->mitra->id), [
            'username' => 'partner1', 'name' => 'Partner Satu', 'password' => 'rahasia1',
        ])->assertSessionHasNoErrors();

        $u = \App\Models\User::where('username', 'partner1')->firstOrFail();
        $this->assertSame('mitra', $u->role);
        $this->assertSame($this->mitra->id, (int) $u->mitra_dropship_id);
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('rahasia1', $u->password));
        $this->get(route('sales.mitra.show', $this->mitra->id))->assertOk()->assertSee('partner1');

        // Username milik akun lain (bukan mitra ini) ditolak — tak boleh membajak akun staf.
        \App\Models\User::factory()->create(['username' => 'staf1', 'role' => 'user', 'is_active' => true]);
        $this->post(route('sales.mitra.akun', $this->mitra->id), [
            'username' => 'staf1', 'name' => 'X', 'password' => 'rahasia1',
        ])->assertSessionHasErrors('username');
        $this->assertSame('user', \App\Models\User::where('username', 'staf1')->value('role'));
    }

    public function test_harga_khusus_toko_tidak_dikirim_ke_toko_mitra(): void
    {
        $hasil = app(JubelioProductSyncService::class)
            ->pushStorePrice(Product::find($this->productId), [self::STORE_MITRA], 30000);

        $this->assertFalse($hasil['ok']);
        $this->assertStringContainsString('belum punya toko', $hasil['message']);
    }
}
