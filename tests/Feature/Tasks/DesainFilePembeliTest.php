<?php

namespace Tests\Feature\Tasks;

use App\Core\Inventory\Product;
use App\Core\Inventory\Warehouse;
use App\Models\Customer;
use App\Models\User;
use App\Modules\KaryawanVirtual\Models\KaryawanVirtualSkill;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Models\SalesOrderItem;
use App\Modules\Tasks\MejaKerja\MejaKerjaService;
use App\Modules\Tasks\MejaKerja\Models\MejaKerjaPeran;
use App\Modules\Tasks\MejaKerja\Models\MejaKerjaSkill;
use App\Modules\Tasks\MejaKerja\Skills\DesainSkill;
use App\Modules\Tasks\Models\Task;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Varian "Termasuk Print" TH/AF (-PRT, keputusan owner 10 Des 2026): desain wajib file final dari
 * pembeli. Kartu Desain pesanan jadi "File cetak" — sapaan minta file, tahap pertama "File diterima".
 */
class DesainFilePembeliTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private int $nomor = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'user', 'is_active' => true]);
        MejaKerjaPeran::create(['peran' => 'desain', 'user_id' => $this->admin->id, 'urutan' => 1]);
        MejaKerjaSkill::updateOrCreate(['skill' => 'desain'], ['peran' => 'desain', 'bobot' => 8, 'sla_menit' => 120]);
        KaryawanVirtualSkill::updateOrCreate(['skill' => 'admin.desain'], ['mode' => 'otomatis', 'mode_diubah_at' => now()->subDay()]);
    }

    private function so(string ...$skus): SalesOrder
    {
        $this->nomor++;
        $so = SalesOrder::create(['order_number' => 'SO/2026/12/' . str_pad((string) $this->nomor, 5, '0', STR_PAD_LEFT),
            'customer_id' => Customer::create(['code' => 'CP' . $this->nomor, 'name' => 'Pelanggan', 'is_active' => true])->id,
            'warehouse_id' => Warehouse::create(['name' => 'Gudang P' . $this->nomor, 'is_sellable' => true, 'is_active' => true])->id,
            'order_date' => now()->toDateString(), 'status' => 'confirmed', 'subtotal' => 0, 'grand_total' => 0]);
        foreach ($skus as $sku) {
            $p = Product::firstOrCreate(['sku' => $sku], ['name' => 'Produk ' . $sku, 'sale_type' => 'ready', 'base_unit' => 'pcs', 'base_price' => 1, 'is_active' => true, 'is_sellable' => true]);
            SalesOrderItem::create(['sales_order_id' => $so->id, 'product_id' => $p->id, 'qty' => 1, 'unit_price' => 1,
                'net_unit_price' => 1, 'line_subtotal' => 1, 'line_discount' => 0, 'line_total' => 1]);
        }
        return $so;
    }

    private function kartu(SalesOrder $so): ?Task
    {
        app(MejaKerjaService::class)->sinkron();
        return Task::where('skill', 'desain')->where('taskable_id', $so->id)->first();
    }

    public function test_pesanan_prt_jadi_kartu_file_cetak_dengan_tahap_file_diterima(): void
    {
        $so = $this->so('TH-A5-M1-P-PRT', 'AF-A4-PRT');
        $t = $this->kartu($so);

        $this->assertNotNull($t, 'Pesanan -PRT TH/AF masuk kartu Desain pesanan.');
        $this->assertStringStartsWith('File cetak ', $t->title);
        $this->assertTrue($t->meta['file_pembeli']);

        $this->actingAs($this->admin)->post(route('tasks.meja.mulai', $t->id));
        $skill = app(DesainSkill::class);
        $this->assertSame('✓ File diterima', $skill->jawaban($t->fresh())[0]['label']);

        $this->post(route('tasks.meja.jawab', $t->id), ['jawaban' => 'desain-ok'])->assertSessionHas('success');
        $this->assertSame('✓ Print & pasang selesai', $skill->jawaban($t->fresh())[0]['label']);

        $this->post(route('tasks.meja.jawab', $t->id), ['jawaban' => 'cetak-ok'])->assertSessionHas('success');
        $this->assertSame('done', $t->fresh()->status, 'TH/AF bukan barang wajib foto → langsung selesai.');
    }

    public function test_pesanan_campur_nm_dan_prt_tetap_alur_desain_biasa(): void
    {
        $t = $this->kartu($this->so('NM-7X20-M1-TXT', 'TH-A6-M1-P-PRT'));

        $this->assertStringStartsWith('Desain ', $t->title);
        $this->assertArrayNotHasKey('file_pembeli', $t->meta);
    }

    public function test_tanpa_print_tidak_jadi_kartu(): void
    {
        $this->assertNull($this->kartu($this->so('TH-A6-M1-P', 'AF-A3')));
    }

    public function test_deteksi_semua_file_pembeli(): void
    {
        $this->assertTrue(DesainSkill::semuaFilePembeli(['TH-A4-M1-P-PRT', 'af-a3-prt']));
        $this->assertFalse(DesainSkill::semuaFilePembeli(['TH-A4-M1-P-PRT', 'KS-K3-M4']));
        $this->assertFalse(DesainSkill::semuaFilePembeli([]));
    }
}
