<?php

namespace Tests\Feature\POS;

use App\Core\Inventory\Product;
use App\Core\Inventory\Warehouse;
use App\Models\Customer;
use App\Models\User;
use App\Modules\POS\Models\PackingCatatan;
use App\Modules\Sales\Models\SalesDelivery;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Models\SalesOrderItem;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Meja Packing (29 Nov 2026): scan resi sebelum packing → meja, petugas, pesanan, jam mulai/selesai.
 */
class MejaPackingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private int $fahmi;
    private int $danang;
    private int $gudang;
    private int $pelanggan;
    private int $produk;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-30 09:00:00');

        $dept = DB::table('production_departments')->insertGetId(['code' => 'MKT-002', 'name' => 'Packing', 'type' => 'non_produksi',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        foreach (['fahmi' => 'Fahmi', 'danang' => 'Danang'] as $prop => $nama) {
            $this->$prop = DB::table('sdm_karyawan')->insertGetId(['staf_code' => 'K-' . $nama, 'name' => $nama, 'department_id' => $dept,
                'created_at' => now(), 'updated_at' => now()]);
        }
        $this->gudang = Warehouse::create(['name' => 'Utama', 'is_sellable' => true, 'is_active' => true])->id;
        $this->pelanggan = Customer::create(['code' => 'C1', 'name' => 'Budi', 'is_active' => true])->id;
        $this->produk = Product::create(['sku' => 'TP-01', 'name' => 'Tempat Pensil', 'sale_type' => 'ready',
            'base_unit' => 'pcs', 'base_price' => 50000, 'is_active' => true, 'is_sellable' => true])->id;
        $this->user = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function so(string $no, string $status = 'confirmed', ?string $resi = null): SalesOrder
    {
        $so = SalesOrder::create(['order_number' => $no, 'customer_id' => $this->pelanggan, 'warehouse_id' => $this->gudang,
            'order_date' => '2026-11-29', 'status' => $status, 'subtotal' => 100000, 'grand_total' => 100000, 'paid_amount' => 100000,
            'notes' => 'Bungkus rapi ya']);
        SalesOrderItem::create(['sales_order_id' => $so->id, 'product_id' => $this->produk, 'qty' => 2, 'conversion_to_base' => 1,
            'unit_price' => 50000, 'net_unit_price' => 50000, 'line_subtotal' => 100000, 'line_discount' => 0, 'line_total' => 100000]);
        if ($resi) {
            SalesDelivery::create(['delivery_number' => 'DO-' . $no, 'sales_order_id' => $so->id, 'warehouse_id' => $this->gudang,
                'delivery_date' => '2026-11-29', 'tracking_number' => $resi, 'status' => 'posted']);
        }

        return $so;
    }

    private function scan(array $data, int $meja = 1)
    {
        return $this->actingAs($this->user)->postJson(route('pos.fulfillment.meja-packing.scan'), $data + ['meja' => $meja, 'karyawan_id' => $this->fahmi]);
    }

    public function test_scan_resi_mulai_lalu_scan_berikut_menutup_paket_sebelumnya(): void
    {
        $this->so('SO-1', resi: 'JX123');
        $this->so('SP-2611ABC');

        $this->scan(['kode' => 'JX123'])->assertOk()
            ->assertJsonPath('tingkat', 'ok')
            ->assertJsonPath('berjalan.so', 'SO-1')
            ->assertJsonPath('berjalan.resi', 'JX123')
            ->assertJsonPath('berjalan.barang.0.nama', 'Tempat Pensil')
            ->assertJsonPath('berjalan.barang.0.qty', '2')
            ->assertJsonPath('berjalan.catatan', 'Bungkus rapi ya');

        Carbon::setTestNow('2026-11-30 09:04:30');
        // Nomor pesanan marketplace tanpa awalan "SP-" (barcode di label).
        $this->scan(['kode' => '2611ABC'])->assertOk()->assertJsonPath('berjalan.so', 'SP-2611ABC');

        $pertama = PackingCatatan::where('kode', 'JX123')->sole();
        $this->assertSame(['selesai', 'scan_berikut', 270], [$pertama->status, $pertama->cara_selesai, $pertama->detik()]);

        Carbon::setTestNow('2026-11-30 09:06:00');
        $this->actingAs($this->user)->postJson(route('pos.fulfillment.meja-packing.selesai'), ['meja' => 1])->assertOk()
            ->assertJsonPath('berjalan', null)
            ->assertJsonPath('ringkasan.0.nama', 'Fahmi')
            ->assertJsonPath('ringkasan.0.paket', 2);
        $this->assertSame('tombol', PackingCatatan::where('kode', '2611ABC')->sole()->cara_selesai);
    }

    public function test_pesanan_batal_diblokir_dan_packing_ulang_perlu_konfirmasi(): void
    {
        $this->so('SO-VOID', 'void', 'JXV');
        $this->scan(['kode' => 'JXV'])->assertOk()->assertJsonPath('tingkat', 'blokir');
        $this->assertSame(0, PackingCatatan::count());

        $so = $this->so('SO-2', resi: 'JX2');
        $this->scan(['kode' => 'JX2'])->assertJsonPath('tingkat', 'ok');
        $this->actingAs($this->user)->postJson(route('pos.fulfillment.meja-packing.selesai'), ['meja' => 1]);

        // Meja 2 scan resi yang sama → diminta konfirmasi; "Tetap packing" → tercatat sebagai ulang.
        $this->scan(['kode' => 'JX2', 'karyawan_id' => $this->danang], 2)->assertJsonPath('tingkat', 'konfirmasi');
        $this->scan(['so_id' => $so->id, 'ulang' => true, 'karyawan_id' => $this->danang], 2)->assertJsonPath('tingkat', 'ok');
        $this->assertTrue(PackingCatatan::where('meja', 2)->sole()->ulang);

        $this->scan(['kode' => 'TIDAKADA'])->assertJsonPath('tingkat', 'tidak_dikenal');
    }

    public function test_salah_scan_dibatalkan_dan_halaman_tampil(): void
    {
        $this->so('SO-3', resi: 'JX3');
        $id = $this->scan(['kode' => 'JX3'])->json('berjalan.id');
        $this->actingAs($this->user)->postJson(route('pos.fulfillment.meja-packing.batal', $id), ['meja' => 1])->assertOk()
            ->assertJsonPath('berjalan', null)->assertJsonCount(0, 'riwayat');

        $this->actingAs($this->user)->get(route('pos.fulfillment.meja-packing'))->assertOk()
            ->assertSee('Meja Packing')->assertSee('Fahmi')->assertSee('Danang');
    }
}
