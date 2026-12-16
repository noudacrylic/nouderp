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
        // Laporan: jual 50.000 − fee 14% (7.000) − biaya tetap 1.600 − beli 30.000 = 11.400
        $this->get('/mitra/laporan')->assertOk()->assertSee('Rp 50.000')->assertSee('Rp 11.400');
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

    // ───────────────────────── Tahap 3: batas kredit, setoran, retur ─────────────────────────

    /** Pesanan mitra ke-N (id Jubelio berbeda), harga beli 15.000 × 2 = 30.000. */
    private function pesananKe(int $n, array $o = []): array
    {
        return $this->pesanan(array_merge(['salesorder_id' => 900 + $n, 'salesorder_no' => "SP-MITRA-$n"], $o));
    }

    /** Buat N pesanan mitra yang sudah SELESAI → N faktur @30.000. */
    private function fakturMitra(int $n): void
    {
        $details = [];
        for ($i = 1; $i <= $n; $i++) {
            $details[] = $this->pesananKe($i, ['tracking_number' => "SPX$i", 'marked_as_complete' => true]);
        }
        $svc = $this->sync(...$details);
        for ($i = 1; $i <= $n; $i++) {
            $svc->syncOrderById(900 + $i);
        }
    }

    private function akunBank(): int
    {
        return Account::firstOrCreate(['code' => '1102'], [
            'name' => 'Bank BCA', 'type' => 'asset', 'normal_balance' => 'debit', 'account_category' => 'cash', 'is_active' => true,
        ])->id;
    }

    public function test_pesanan_ditahan_bila_melewati_batas_kredit(): void
    {
        $this->hargaBeli(15000);
        $this->mitra->update(['batas_kredit' => 40000]);

        $svc = $this->sync($this->pesananKe(1, ['tracking_number' => 'SPX1']), $this->pesananKe(2));
        $svc->syncOrderById(901); // terkirim, belum ditagih → paparan 30.000
        $link2 = $svc->syncOrderById(902);

        $so2 = SalesOrder::find($link2->sales_order_id);
        $mitraSvc = app(MitraDropshipService::class);
        $this->assertEqualsWithDelta(30000.0, $mitraSvc->paparan($this->mitra, true), 0.01);
        $this->assertNotNull($mitraSvc->alasanTahan($this->mitra, $so2, true), '30.000 + 30.000 > batas 40.000');

        $hasil = app(\App\Modules\Marketplace\Jubelio\Services\JubelioFulfillmentService::class)->process($link2);
        $this->assertFalse($hasil['success']);
        $this->assertStringContainsString('batas kredit', $hasil['message']);
        $this->assertNotNull(app(MitraDropshipService::class)->infoKartu($this->mitraCustomerId, $so2->id)['tahan']);

        // Kartu Pemrosesan (pola PenandaBatalPackingTest: SO tanpa baris → langsung "Siap Proses").
        $so3 = SalesOrder::create([
            'order_number' => 'SO-MITRA-KARTU', 'customer_id' => $this->mitraCustomerId, 'warehouse_id' => $this->warehouseId,
            'order_date' => now()->toDateString(), 'global_discount_type' => 'nominal',
            'status' => 'confirmed', 'grand_total' => 30000, 'paid_amount' => 0,
        ]);
        \App\Modules\Marketplace\Jubelio\Models\JubelioOrderLink::create([
            'jubelio_salesorder_id' => 9903, 'jubelio_salesorder_no' => 'SP-MITRA-KARTU',
            'sales_order_id' => $so3->id, 'store' => 'Toko Partner', 'dp_posted' => true,
        ]);
        $this->actingAs(\App\Models\User::factory()->create(['role' => 'super_admin', 'is_active' => true]));
        $this->get(route('pos.fulfillment.perlu-diproses'))->assertOk()
            ->assertSee('DROPSHIP · Toko Partner')->assertSee('DITAHAN · BATAS KREDIT')->assertSee('Ditahan — tunggu setoran partner');

        // Batas dinaikkan → boleh.
        $this->mitra->update(['batas_kredit' => 100000]);
        $this->assertNull($mitraSvc->alasanTahan($this->mitra->fresh(), $so2, true));
    }

    public function test_setoran_diterima_melunasi_faktur_tertua_dulu(): void
    {
        $this->hargaBeli(15000);
        $this->fakturMitra(2);
        $this->assertSame(2, SalesInvoice::where('customer_id', $this->mitraCustomerId)->count());

        \Illuminate\Support\Facades\Storage::fake('local');
        $this->actingAs($this->akunMitra());
        $this->post('/mitra/setoran', [
            'tanggal' => now()->toDateString(), 'jumlah' => '45.000',
            'bukti'   => \Illuminate\Http\UploadedFile::fake()->image('tf.jpg'),
        ])->assertRedirect(route('mitra.tagihan'));
        $setoran = \App\Modules\Sales\Models\MitraSetoran::firstOrFail();
        $this->assertSame('menunggu', $setoran->status);
        $this->get(route('mitra.setoran.bukti', $setoran->id))->assertOk();
        $this->get('/mitra/tagihan')->assertOk()->assertSee('Menunggu verifikasi');

        $this->actingAs(\App\Models\User::factory()->create(['role' => 'super_admin', 'is_active' => true]));
        $this->get(route('sales.mitra.show', $this->mitra->id))->assertOk()->assertSee('1 menunggu verifikasi');
        $this->post(route('sales.mitra.setoran.terima', [$this->mitra->id, $setoran->id]), ['cash_account_id' => $this->akunBank()])
            ->assertSessionHas('success');

        $inv = SalesInvoice::where('customer_id', $this->mitraCustomerId)->orderBy('id')->get();
        $this->assertEqualsWithDelta(0.0, (float) $inv[0]->fresh()->remaining_amount, 0.01, 'faktur tertua lunas');
        $this->assertEqualsWithDelta(15000.0, (float) $inv[1]->fresh()->remaining_amount, 0.01, 'sisanya mencicil faktur berikutnya');
        $this->assertSame('diterima', $setoran->fresh()->status);
        $this->assertCount(2, $setoran->fresh()->payment_ids);
    }

    public function test_setoran_berlebih_menjadi_saldo_dan_setoran_bisa_ditolak(): void
    {
        $this->hargaBeli(15000);
        $this->fakturMitra(1);
        $svc = app(MitraDropshipService::class);
        $bukti = \Illuminate\Http\UploadedFile::fake()->image('tf.jpg');
        \Illuminate\Support\Facades\Storage::fake('local');

        $lebih = $svc->simpanSetoran($this->mitra, ['tanggal' => now()->toDateString(), 'jumlah' => 40000], $bukti, null);
        $svc->terimaSetoran($lebih, $this->akunBank(), null);
        $this->assertEqualsWithDelta(0.0, (float) SalesInvoice::where('customer_id', $this->mitraCustomerId)->first()->remaining_amount, 0.01);
        $this->assertEqualsWithDelta(10000.0, (float) \App\Models\CustomerOverpayment::where('customer_id', $this->mitraCustomerId)->sum('amount'), 0.01,
            'kelebihan setor jadi saldo partner');

        $salah = $svc->simpanSetoran($this->mitra, ['tanggal' => now()->toDateString(), 'jumlah' => 5000], $bukti, null);
        $svc->tolakSetoran($salah, 'Bukti buram', null);
        $this->assertSame('ditolak', $salah->fresh()->status);
        $this->expectException(\DomainException::class);
        $svc->terimaSetoran($salah->fresh(), $this->akunBank(), null);
    }

    public function test_batal_setelah_dikirim_tidak_membuka_retur_marketplace(): void
    {
        $this->hargaBeli(15000);
        $svc = $this->sync(
            $this->pesananKe(1, ['tracking_number' => 'SPX1']),
            $this->pesananKe(1, ['tracking_number' => 'SPX1', 'is_canceled' => true, 'shipped_date' => now()->toDateString()]),
        );
        $link = $svc->syncOrderById(901);
        $svc->syncOrderById(901);

        $this->assertSame(0, \App\Modules\Sales\Models\SalesReturn::count(), 'retur mitra diputuskan admin, bukan otomatis');
        $this->assertNotSame('void', SalesOrder::find($link->sales_order_id)->status);
        $belum = app(MitraDropshipService::class)->belumDitagih($this->mitra);
        $this->assertCount(1, $belum, 'muncul di daftar menunggu keputusan');
        [$label] = app(MitraDropshipService::class)->statusPesanan(SalesOrder::find($link->sales_order_id), $link->fresh(), false);
        $this->assertSame('Retur · menunggu keputusan', $label);
    }

    public function test_penyelesaian_retur_mitra(): void
    {
        $this->hargaBeli(15000);
        $svc = $this->sync(
            $this->pesananKe(1, ['tracking_number' => 'SPX1']),
            $this->pesananKe(2, ['tracking_number' => 'SPX2']),
            $this->pesananKe(3, ['tracking_number' => 'SPX3']),
        );
        $l1 = $svc->syncOrderById(901);
        $l2 = $svc->syncOrderById(902);
        $l3 = $svc->syncOrderById(903);
        $stokAwal = (float) ProductStock::where('product_id', $this->productId)->value('qty_on_hand');

        // Tanggungan partner → ditagih harga beli.
        $this->assertTrue($svc->selesaikanPesananMitra($l1, 'ditagih_partner'));
        $this->assertEqualsWithDelta(30000.0, (float) SalesInvoice::where('sales_order_id', $l1->sales_order_id)->value('grand_total'), 0.01);

        // Salah Noud, barang kembali → SO & SJ void, stok kembali, tanpa faktur.
        $this->assertTrue($svc->selesaikanPesananMitra($l2, 'noud_kembali'));
        $this->assertSame('void', SalesOrder::find($l2->sales_order_id)->status);
        $this->assertSame(0, SalesInvoice::where('sales_order_id', $l2->sales_order_id)->count());
        $this->assertEqualsWithDelta($stokAwal + 2, (float) ProductStock::where('product_id', $this->productId)->value('qty_on_hand'), 0.001);

        // Salah Noud, barang hilang → faktur Rp0, HPP tetap terbukukan.
        $this->assertTrue($svc->selesaikanPesananMitra($l3, 'noud_hilang'));
        $inv = SalesInvoice::where('sales_order_id', $l3->sales_order_id)->firstOrFail();
        $this->assertEqualsWithDelta(0.0, (float) $inv->grand_total, 0.01, 'partner tak ditagih');
        $jurnal = \App\Core\Journal\Journal::where('reference_type', 'sales_invoice')->where('reference_id', $inv->id)->firstOrFail();
        $hpp = (float) \Illuminate\Support\Facades\DB::table('journal_lines')->where('journal_id', $jurnal->id)
            ->where('account_id', Account::where('code', '5001')->value('id'))->sum('debit');
        $this->assertEqualsWithDelta(18000.0, $hpp, 0.01, 'kerugian Noud = HPP 2 × 9.000');

        $this->assertCount(0, app(MitraDropshipService::class)->belumDitagih($this->mitra), 'semua sudah diputuskan');
        $this->assertSame('noud_hilang', $l3->fresh()->mitra_penyelesaian);
    }

    public function test_peringatan_dropship_di_meja_packing(): void
    {
        $this->hargaBeli(15000);
        $link = $this->sync($this->pesanan(['tracking_number' => 'SPX1']))->syncOrderById(self::SO_ID);
        $catatan = new \App\Modules\POS\Models\PackingCatatan(['sales_order_id' => $link->sales_order_id, 'resi' => 'SPX1']);

        $detail = app(\App\Modules\POS\Services\MejaPackingService::class)->detail($catatan);
        $this->assertStringContainsString('DROPSHIP Toko Partner', implode(' ', $detail['peringatan']));
    }

    public function test_harga_khusus_toko_tidak_dikirim_ke_toko_mitra(): void
    {
        $hasil = app(JubelioProductSyncService::class)
            ->pushStorePrice(Product::find($this->productId), [self::STORE_MITRA], 30000);

        $this->assertFalse($hasil['ok']);
        $this->assertStringContainsString('belum punya toko', $hasil['message']);
    }

    /**
     * Harga dasar (store_id -1) tetap ditulis, tapi "Sync Harga ke Online" diminta PER TOKO
     * Noud yang terpetakan — tanpa storeId Jubelio meneruskan ke semua toko, termasuk toko
     * partner (7 Des 2026). Toko yang belum dipetakan juga tidak ikut.
     */
    public function test_sinkron_harga_dasar_hanya_ke_toko_noud(): void
    {
        JubelioChannelMap::create(['store' => '127331', 'customer_id' => JubelioSetting::find(1)->default_customer_id, 'is_active' => true]);
        JubelioChannelMap::create(['store' => '127339', 'customer_id' => JubelioSetting::find(1)->default_customer_id, 'is_active' => true]);
        JubelioChannelMap::create(['store' => '127000', 'customer_id' => JubelioSetting::find(1)->default_customer_id, 'is_active' => false]);

        $produk = Product::find($this->productId);
        $produk->forceFill(['jubelio_item_group_id' => 86, 'sync_to_jubelio' => true])->save();
        \App\Models\ProductPrice::create(['product_id' => $produk->id, 'unit_name' => 'pcs', 'channel' => 'default', 'price' => 30000]);

        $sinkron = new \ArrayObject();
        $client = Mockery::mock(JubelioClient::class);
        $client->shouldReceive('isReady')->andReturn(true);
        $client->shouldReceive('updatePrices')->andReturn(['success' => true, 'error' => null, 'data' => []]);
        $client->shouldReceive('syncPricesToChannels')->andReturnUsing(function (array $groups, ?int $storeId = null) use ($sinkron) {
            $sinkron[] = [$groups, $storeId];

            return ['success' => true, 'error' => null, 'data' => ['status' => 'ok']];
        });
        $this->app->instance(JubelioClient::class, $client);

        $hasil = app(JubelioProductSyncService::class)->pushPrice($produk->fresh());

        $this->assertSame('pushed', $hasil);
        $this->assertSame([[[86], 127331], [[86], 127339]], $sinkron->getArrayCopy(),
            'hanya toko Noud aktif, satu per satu, tak pernah tanpa storeId dan tak pernah toko mitra');
    }

    /**
     * 8 Des 2026: harga standar dari Analisa ▸ Harga ▸ Dropship berlaku untuk semua partner;
     * harga khusus partner menimpanya. Mengetik harga khusus = standar tak membuat harga khusus.
     */
    public function test_harga_standar_dipakai_kecuali_ada_harga_khusus(): void
    {
        $svc = app(MitraDropshipService::class);
        \App\Modules\Analysis\Models\ProductChannelPrice::create(['product_id' => $this->productId, 'channel' => 'dropship', 'price' => 18000]);

        $this->assertEqualsWithDelta(18000.0, $svc->hargaBeli($this->mitra, $this->productId), 0.01);
        $this->assertSame('standar', $svc->hargaEfektif($this->mitra)[$this->productId]['sumber']);

        $this->assertSame(0, $svc->simpanHarga($this->mitra, [$this->productId => 18000], now()->toDateString()),
            'sama dengan standar → tak perlu harga khusus');

        $this->hargaBeli(16000);
        $this->assertEqualsWithDelta(16000.0, $svc->hargaBeli($this->mitra, $this->productId), 0.01);
        $this->assertSame('khusus', $svc->hargaEfektif($this->mitra)[$this->productId]['sumber']);
    }

    /** Pesanan partner tanpa harga khusus memakai harga standar. */
    public function test_pesanan_mitra_memakai_harga_standar(): void
    {
        \App\Modules\Analysis\Models\ProductChannelPrice::create(['product_id' => $this->productId, 'channel' => 'dropship', 'price' => 18000]);

        $link = $this->sync($this->pesanan())->syncOrderById(self::SO_ID);

        $so = SalesOrder::with('items')->find($link->sales_order_id);
        $this->assertEqualsWithDelta(18000.0, (float) $so->items->first()->unit_price, 0.01);
    }

    /** Katalog partner: saran jual = harga Shopee Noud, untung = saran − potongan − harga beli. */
    public function test_katalog_partner_menampilkan_saran_shopee_dan_untung(): void
    {
        \App\Modules\Analysis\Models\ProductChannelPrice::create(['product_id' => $this->productId, 'channel' => 'dropship', 'price' => 18000]);
        \App\Modules\Analysis\Models\ProductChannelPrice::create(['product_id' => $this->productId, 'channel' => 'shopee', 'price' => 30000]);
        $this->mitra->update(['estimasi_fee_persen' => 10, 'estimasi_fee_tetap' => 0]);

        $k = app(MitraDropshipService::class)->katalog($this->mitra->fresh())->first();
        $this->assertEqualsWithDelta(30000.0, $k['acuan'], 0.01);
        $this->assertEqualsWithDelta(3000.0, $k['potongan'], 0.01);
        $this->assertEqualsWithDelta(9000.0, $k['untung'], 0.01); // 30.000 − 3.000 − 18.000

        $this->actingAs($this->akunMitra());
        $this->get('/mitra/katalog')->assertOk()->assertSee('Saran jual Shopee')->assertSee('Rp 30.000')->assertSee('Rp 9.000');
    }

    /** Analisa ▸ Harga ▸ Dropship: halaman terbuka, simpan & hapus harga standar. */
    public function test_halaman_analisa_dropship_simpan_dan_hapus(): void
    {
        $this->actingAs(\App\Models\User::factory()->create(['role' => 'super_admin', 'is_active' => true]));
        Product::find($this->productId)->update(['is_sellable' => true]);

        $this->post(route('analisa.harga.dropship.save', $this->productId), ['price' => '18.500'])->assertSessionHas('success');
        $this->assertEqualsWithDelta(18500.0, app(MitraDropshipService::class)->hargaStandar()[$this->productId], 0.01);

        $this->get(route('analisa.harga.dropship'))->assertOk()->assertSee('Harga Dropship')->assertSee('Akrilik A4')->assertSee('18.500');

        $this->post(route('analisa.harga.dropship.save', $this->productId), ['price' => ''])->assertSessionHas('success');
        $this->assertSame([], app(MitraDropshipService::class)->hargaStandar());
    }

    /** Halaman Dropship hanya memuat produk di daftar; masuk daftar tanpa harga belum tampil ke partner. */
    public function test_halaman_dropship_hanya_menampilkan_daftar(): void
    {
        $this->actingAs(\App\Models\User::factory()->create(['role' => 'super_admin', 'is_active' => true]));
        $lain = Product::create(['sku' => 'TB-1', 'name' => 'Tempat Brosur A5', 'sale_type' => 'ready', 'base_unit' => 'pcs', 'base_price' => 26000, 'is_active' => true, 'is_sellable' => true]);

        $this->get(route('analisa.harga.dropship'))->assertOk()->assertDontSee('Akrilik A4')->assertDontSee('Tempat Brosur A5');
        $this->get(route('analisa.harga.dropship', ['tampil' => 'luar', 'search' => 'brosur']))->assertOk()
            ->assertSee('Masukkan 1 hasil pencarian')->assertDontSee('Akrilik A4');

        $this->post(route('analisa.harga.dropship.daftar'), ['product_ids' => [$lain->id]])->assertSessionHas('success');
        $this->get(route('analisa.harga.dropship'))->assertOk()->assertSee('Tempat Brosur A5')->assertDontSee('Akrilik A4');
        $this->assertSame([], app(MitraDropshipService::class)->hargaStandar(), 'belum berharga = belum ditawarkan');

        $this->post(route('analisa.harga.dropship.save', $lain->id), ['price' => '15.000']);
        $this->post(route('analisa.harga.dropship.daftar'), ['product_ids' => [$lain->id]]);
        $this->assertEqualsWithDelta(15000.0, app(MitraDropshipService::class)->hargaStandar()[$lain->id], 0.01, 'harga tak tertimpa');

        $this->delete(route('analisa.harga.dropship.keluar', $lain->id))->assertSessionHas('success');
        $this->get(route('analisa.harga.dropship'))->assertOk()->assertDontSee('TB-1'); // nama masih ada di pesan sukses
    }

    /** 13 Des 2026: saran jual partner lepas dari harga Shopee Noud, potongan ikut biaya tetap. */
    public function test_saran_jual_partner_terpisah_dan_potongan_memuat_biaya_tetap(): void
    {
        \App\Modules\Analysis\Models\ProductChannelPrice::create(['product_id' => $this->productId, 'channel' => 'shopee', 'price' => 33000]);
        $this->mitra->update(['estimasi_fee_persen' => 10, 'estimasi_fee_tetap' => 1600]);
        $svc = app(MitraDropshipService::class);

        $this->actingAs(\App\Models\User::factory()->create(['role' => 'super_admin', 'is_active' => true]));
        $this->post(route('analisa.harga.dropship.save', $this->productId), ['price' => '18.000', 'saran_jual' => '30.000'])->assertSessionHas('success');

        $k = $svc->katalog($this->mitra->fresh())->first();
        $this->assertEqualsWithDelta(30000.0, $k['acuan'], 0.01, 'saran yang diisi, bukan harga Noud 33.000');
        $this->assertEqualsWithDelta(4600.0, $k['potongan'], 0.01); // 10% + 1.600
        $this->assertEqualsWithDelta(7400.0, $k['untung'], 0.01);
        $this->get(route('analisa.harga.dropship'))->assertOk()->assertSee('Saran Jual')->assertSee('value="30.000"', false)->assertSee('lebih murah dari Noud');

        // Simpan harga saja tak menyentuh saran; mengosongkan saran = kembali ikut harga Noud.
        $this->post(route('analisa.harga.dropship.save', $this->productId), ['price' => '19.000']);
        $this->assertEqualsWithDelta(30000.0, $svc->saranHargaShopee([$this->productId])[$this->productId], 0.01);
        $this->post(route('analisa.harga.dropship.save', $this->productId), ['price' => '19.000', 'saran_jual' => '']);
        $this->assertEqualsWithDelta(33000.0, $svc->saranHargaShopee([$this->productId])[$this->productId], 0.01);
    }

    /** Laporan partner: biaya tetap dihitung sekali per pesanan. */
    public function test_laporan_partner_memotong_biaya_tetap_per_pesanan(): void
    {
        $this->hargaBeli(15000);
        $this->mitra->update(['estimasi_fee_persen' => 0, 'estimasi_fee_tetap' => 1600]);
        $link = $this->sync($this->pesanan())->syncOrderById(self::SO_ID);
        $link->forceFill(['mitra_nilai_jual' => 50000])->save();
        SalesOrder::whereKey($link->sales_order_id)->update(['order_date' => now()->toDateString()]);

        $this->assertEqualsWithDelta(1600.0, app(MitraDropshipService::class)->laporanBulanan($this->mitra->fresh())[0]['fee'], 0.01);
    }

    // ───────────── Pinjaman iklan & tabungan modal (Pasal 2A) ─────────────

    private function disisihkan(float $rupiah): void
    {
        \App\Modules\Analysis\Models\ProductChannelPrice::updateOrCreate(
            ['product_id' => $this->productId, 'channel' => MitraDropshipService::KANAL_STANDAR],
            ['disisihkan' => $rupiah],
        );
    }

    private function saldoAkun(string $kode): float
    {
        $id = Account::where('code', $kode)->value('id');

        return (float) \Illuminate\Support\Facades\DB::table('journal_lines')->where('account_id', $id)
            ->selectRaw('COALESCE(SUM(debit - credit), 0) s')->value('s');
    }

    public function test_disisihkan_melunasi_pinjaman_dulu_lalu_jadi_tabungan_di_luar_faktur(): void
    {
        $this->hargaBeli(15000);
        $this->disisihkan(1000);
        $svc = app(MitraDropshipService::class);

        $svc->cairkanPinjaman($this->mitra, ['tanggal' => now()->toDateString(), 'jumlah' => 3000, 'cash_account_id' => $this->akunBank()], null, null);
        $this->assertEqualsWithDelta(3000.0, $this->saldoAkun('1151'), 0.01, 'pinjaman = piutang 1151');

        $this->fakturMitra(2); // 2 pesanan × 2 pcs → disisihkan 4.000
        $inv = SalesInvoice::where('customer_id', $this->mitraCustomerId)->get();
        $this->assertEqualsWithDelta(60000.0, (float) $inv->sum('grand_total'), 0.01, 'faktur tetap harga dropship saja');
        $this->assertEqualsWithDelta(4000.0, (float) \App\Modules\Marketplace\Jubelio\Models\JubelioOrderLink::sum('mitra_disisihkan'), 0.01);

        $posisi = $svc->posisiModal($this->mitra);
        $this->assertEqualsWithDelta(4000.0, $posisi['belum_disetor'], 0.01);
        $this->assertEqualsWithDelta(3000.0, $posisi['sisa_pinjaman'], 0.01);

        \Illuminate\Support\Facades\Storage::fake('local');
        $bukti = \Illuminate\Http\UploadedFile::fake()->image('tf.jpg');
        $setoran = $svc->simpanSetoran($this->mitra, ['tanggal' => now()->toDateString(), 'jumlah' => 64000], $bukti, null);
        $svc->terimaSetoran($setoran, $this->akunBank(), null);

        foreach ($inv as $f) {
            $this->assertEqualsWithDelta(0.0, (float) $f->fresh()->remaining_amount, 0.01, 'faktur lunas dulu');
        }
        $this->assertEqualsWithDelta(0.0, (float) \App\Models\CustomerOverpayment::where('customer_id', $this->mitraCustomerId)->sum('amount'), 0.01,
            'bagian disisihkan bukan kelebihan bayar');
        $posisi = $svc->posisiModal($this->mitra);
        $this->assertEqualsWithDelta(0.0, $posisi['sisa_pinjaman'], 0.01, 'pinjaman lunas');
        $this->assertEqualsWithDelta(1000.0, $posisi['tabungan'], 0.01, 'sisanya tabungan modal');
        $this->assertEqualsWithDelta(0.0, $posisi['belum_disetor'], 0.01);
        $this->assertEqualsWithDelta(0.0, $this->saldoAkun('1151'), 0.01);
        $this->assertEqualsWithDelta(-1000.0, $this->saldoAkun('2131'), 0.01, 'tabungan = kewajiban ke partner');
    }

    public function test_setoran_khusus_disisihkan_boleh_tanpa_faktur_terbuka_dan_batas_pinjaman(): void
    {
        $this->hargaBeli(15000);
        $this->disisihkan(500);
        $this->fakturMitra(1); // disisihkan 1.000
        $svc = app(MitraDropshipService::class);
        \Illuminate\Support\Facades\Storage::fake('local');
        $bukti = \Illuminate\Http\UploadedFile::fake()->image('tf.jpg');

        $svc->terimaSetoran($svc->simpanSetoran($this->mitra, ['tanggal' => now()->toDateString(), 'jumlah' => 30000], $bukti, null), $this->akunBank(), null);
        $this->assertEqualsWithDelta(1000.0, $svc->posisiModal($this->mitra)['belum_disetor'], 0.01, 'setoran pas faktur → disisihkan masih terutang');

        $svc->terimaSetoran($svc->simpanSetoran($this->mitra, ['tanggal' => now()->toDateString(), 'jumlah' => 1000], $bukti, null), $this->akunBank(), null);
        $this->assertEqualsWithDelta(1000.0, $svc->posisiModal($this->mitra)['tabungan'], 0.01, 'tanpa pinjaman → langsung tabungan');

        $this->mitra->update(['batas_pinjaman' => 2000]);
        $this->expectException(\DomainException::class);
        $svc->cairkanPinjaman($this->mitra->fresh(), ['tanggal' => now()->toDateString(), 'jumlah' => 2500, 'cash_account_id' => $this->akunBank()], null, null);
    }

    public function test_halaman_pinjaman_admin_partner_dan_kolom_disisihkan(): void
    {
        $this->hargaBeli(15000);
        $admin = \App\Models\User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $this->actingAs($admin);

        $this->post(route('analisa.harga.dropship.save', $this->productId), ['price' => '15.000', 'disisihkan' => '1.000'])->assertSessionHas('success');
        $this->assertEqualsWithDelta(1000.0, app(MitraDropshipService::class)->disisihkanStandar()[$this->productId] ?? 0, 0.01);
        $this->get(route('analisa.harga.dropship'))->assertOk()->assertSee('Disisihkan');

        \Illuminate\Support\Facades\Storage::fake('local');
        $this->post(route('sales.mitra.pinjaman', $this->mitra->id), [
            'tanggal' => now()->toDateString(), 'jumlah' => '1.000.000', 'cash_account_id' => $this->akunBank(),
            'catatan' => 'Isi saldo iklan', 'bukti' => \Illuminate\Http\UploadedFile::fake()->image('va.jpg'),
        ])->assertSessionHas('success');
        $mutasi = \App\Modules\Sales\Models\MitraModalMutasi::firstOrFail();
        $this->get(route('sales.mitra.show', $this->mitra->id))->assertOk()->assertSee('Pinjaman iklan dicairkan')->assertSee('Rp 1.000.000');
        $this->get(route('sales.mitra.pinjaman.bukti', [$this->mitra->id, $mutasi->id]))->assertOk();

        $this->actingAs($this->akunMitra());
        $this->get('/mitra/tagihan')->assertOk()->assertSee('Sisa pinjaman iklan')->assertSee('Rp 1.000.000');
        $this->get('/mitra')->assertOk()->assertSee('Tabungan modal');
        $this->get('/mitra/katalog')->assertOk()->assertSee('disisihkan Rp 1.000');
    }
}
