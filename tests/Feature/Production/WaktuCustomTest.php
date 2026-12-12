<?php

namespace Tests\Feature\Production;

use App\Core\Inventory\Product;
use App\Core\Inventory\Warehouse;
use App\Models\Customer;
use App\Models\User;
use App\Modules\Analysis\Models\CustomPriceCategory;
use App\Modules\Production\Models\Department;
use App\Modules\Production\Models\DepartmentExecutor;
use App\Modules\Production\Models\ProductionOrder;
use App\Modules\Production\Models\ProductionOrderOutput;
use App\Modules\Production\Models\ProductionOrderStep;
use App\Modules\Production\Models\ProductionStepTimeLog;
use App\Modules\Production\Services\PenilaianKinerjaService;
use App\Modules\Production\Services\ProductionOrderService;
use App\Modules\Production\Services\WaktuCustomService;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Models\SalesOrderCustomCalc;
use App\Modules\Sales\Models\SalesOrderItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Waktu standar produk custom bebas (CS): ukuran di OP → target dari rumus Harga Custom, pantauan saja. */
class WaktuCustomTest extends TestCase
{
    use RefreshDatabase;

    private int $gudang;
    private int $bahan;
    private Product $cs2;
    private Product $cs3;
    private DepartmentExecutor $reza;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Department::forceCreate(['id' => 1, 'code' => 'CNC', 'name' => 'CNC', 'type' => 'produksi', 'is_active' => true]);
        Department::forceCreate(['id' => 2, 'code' => 'ASM', 'name' => 'Assembling', 'type' => 'produksi', 'is_active' => true]);
        CustomPriceCategory::query()->update(['cnc_department_id' => 1, 'assembly_department_id' => 2]);

        $this->gudang = Warehouse::create(['name' => 'Utama', 'is_sellable' => true, 'is_active' => true])->id;
        $produk = fn ($sku) => Product::create(['sku' => $sku, 'name' => $sku, 'sale_type' => 'ready',
            'base_unit' => 'pcs', 'base_price' => 1, 'is_active' => true, 'is_sellable' => true]);
        $this->cs2 = $produk('CS2');
        $this->cs3 = $produk('CS3');
        $this->bahan = Product::create(['sku' => 'LBR-122x244-2-TR', 'name' => 'Akrilik 2 mm Bening', 'sale_type' => 'ready',
            'base_unit' => 'lembar', 'base_price' => 1, 'is_active' => true, 'is_sellable' => false])->id;
        DB::table('production_raw_materials')->insert(['product_id' => $this->bahan, 'panjang' => 244, 'lebar' => 122,
            'created_at' => now(), 'updated_at' => now()]);

        $this->reza = DepartmentExecutor::create(['department_id' => 2, 'name' => 'Reza', 'is_active' => true]);
        $this->reza->forceFill(['created_at' => now()->subDays(200)])->save();
        $this->owner = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
    }

    /** @param array<int, array{0: Product, 1: float}> $isi */
    private function op(array $isi, string $status = 'pending', float $menit = 0): ProductionOrder
    {
        static $n = 0;
        $n++;
        $op = ProductionOrder::create(['order_number' => "OP-WC-$n", 'type' => 'custom', 'warehouse_id' => $this->gudang,
            'planned_cycles' => 1, 'planned_qty' => 0, 'production_date' => now()->toDateString(),
            'status' => $status === 'completed' ? 'completed' : 'confirmed']);
        foreach ($isi as [$p, $qty]) {
            ProductionOrderOutput::create(['production_order_id' => $op->id, 'product_id' => $p->id,
                'qty_planned' => $qty, 'qty_produced' => 0, 'output_type' => 'main', 'percentage' => 100]);
        }
        $mulai = now()->subDays(3)->setTime(8, 0);
        $selesai = $mulai->copy()->addSeconds((int) round($menit * 60));
        $step = ProductionOrderStep::create(['production_order_id' => $op->id, 'step_number' => 1, 'department_id' => 2,
            'name' => 'Rakit', 'status' => $status] + ($status === 'completed' ? ['started_at' => $mulai, 'completed_at' => $selesai] : []));
        if ($status === 'completed') {
            ProductionStepTimeLog::create(['production_order_step_id' => $step->id, 'event_type' => 'started', 'occurred_at' => $mulai]);
            ProductionStepTimeLog::create(['production_order_step_id' => $step->id, 'event_type' => 'completed', 'occurred_at' => $selesai]);
            DB::table('production_order_step_executors')->insert(['step_id' => $step->id, 'executor_id' => $this->reza->id, 'joined_at' => $mulai]);
        }

        return $op;
    }

    private function simpan(ProductionOrder $op, array $isi)
    {
        return $this->actingAs($this->owner)->postJson(route('production.orders.ukuran-custom.store', $op->id),
            $isi + ['bahan' => ['utama' => $this->bahan]]);
    }

    private function namaMeja(float $qty): array
    {
        return ['kategori' => 'nama_meja', 'output_product_id' => $this->cs2->id, 'jumlah' => (string) $qty, 'p' => '20', 't' => '7', 'sisi' => '1'];
    }

    private function kartu(ProductionOrder $op): ?array
    {
        $steps = ProductionOrderStep::with('productionOrder.outputs.product')->where('production_order_id', $op->id)->get();

        return app(PenilaianKinerjaService::class)->targetKartu($steps)[$steps[0]->id] ?? null;
    }

    public function test_ukuran_lengkap_memunculkan_target_pantauan_di_kartu(): void
    {
        $op = $this->op([[$this->cs2, 10]]);
        $this->assertNull($this->kartu($op), 'Tanpa ukuran: tanpa target.');

        $this->simpan($op, $this->namaMeja(4))->assertOk()->assertJson(['ok' => true]);
        $this->assertNull($this->kartu($op), 'Baru 4 dari 10 pcs: target belum utuh.');

        $this->simpan($op, $this->namaMeja(6))->assertOk();
        $t = $this->kartu($op);
        // NM 1 sisi 20 cm: 2 tekukan × (13,5 + 1,35 × 20) dtk = 81 dtk/pcs × 10.
        $this->assertEqualsWithDelta(13.5, $t['menit'], 0.05);
        $this->assertTrue($t['pantauan']);
    }

    public function test_kategori_yang_belum_dipercaya_tidak_tampil_sampai_diaktifkan_owner(): void
    {
        $op = $this->op([[$this->cs3, 5]]);
        $this->simpan($op, ['kategori' => 'tutup_seserahan', 'output_product_id' => $this->cs3->id, 'alas' => '0', 'baris' => [
            ['p' => '37', 'l' => '32', 't' => '30', 'qty' => '2'], ['p' => '34,5', 'l' => '29,5', 't' => '25', 'qty' => '3'], ['p' => '', 'l' => '', 't' => '', 'qty' => '1'],
        ]])->assertOk();

        $this->assertSame([2.0, 3.0], $op->customSizes()->get()->pluck('qty')->all());
        $this->assertNull($this->kartu($op));

        $k = CustomPriceCategory::where('code', 'tutup_seserahan')->first();
        $this->actingAs($this->owner)->post(route('production.waktu-standar.custom.target', $k->id), ['aktif' => 1])->assertRedirect();
        $this->assertGreaterThan(0, $this->kartu($op)['menit']);
    }

    public function test_isian_salah_ditolak_dan_tidak_tersimpan(): void
    {
        $op = $this->op([[$this->cs2, 10]]);
        $this->simpan($op, ['p' => '0'] + $this->namaMeja(10))->assertStatus(422)->assertJson(['ok' => false]);
        $this->simpan($op, ['output_product_id' => $this->cs3->id] + $this->namaMeja(10))->assertStatus(422);
        $this->simpan($op, ['kategori' => 'lainnya', 'output_product_id' => $this->cs2->id, 'jumlah' => '10'])->assertStatus(422);
        $this->assertSame(0, $op->customSizes()->count());
    }

    public function test_op_custom_tetap_tidak_ikut_penilaian(): void
    {
        $op = $this->op([[$this->cs2, 10]], 'completed', 20);
        $this->simpan($op, $this->namaMeja(10))->assertOk();

        $r = app(PenilaianKinerjaService::class)->opBulan(2, now()->subDays(3));
        $this->assertCount(0, $r['op']);
        $this->assertCount(0, $r['tanpa_standar']);
    }

    public function test_layar_belajar_membandingkan_rumus_dan_timer(): void
    {
        $a = $this->op([[$this->cs2, 10]], 'completed', 27);
        $this->simpan($a, $this->namaMeja(10))->assertOk();
        $b = $this->op([[$this->cs3, 20]], 'completed', 100);
        $this->simpan($b, ['kategori' => 'lainnya', 'output_product_id' => $this->cs3->id, 'jumlah' => '20', 'label' => 'Dudukan Tab Rendah'])->assertOk();
        $c = $this->op([[$this->cs3, 1]], 'completed', 30);

        $r = app(WaktuCustomService::class)->pelajari(2, now()->subDays(90));
        $this->assertCount(1, $r['kategori']);
        $this->assertEqualsWithDelta(2.0, $r['kategori'][0]['usulan'], 0.01); // 27 mnt ÷ 13,5 mnt
        $this->assertSame(1, $r['kategori'][0]['n']);
        $this->assertSame([$b->id], $r['tanpa_rumus']->pluck('order.id')->all());
        $this->assertSame([$c->id], $r['belum']->pluck('order.id')->all());

        $this->actingAs($this->owner)->get(route('production.waktu-standar.custom'))->assertOk()
            ->assertSee('Dudukan Tab Rendah')->assertSee('5,0 mnt/pcs')->assertSee($c->order_number);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->assertNotSame(200, $this->actingAs($admin)->get(route('production.waktu-standar.custom'))->status());
    }

    public function test_halaman_op_dan_form_semua_jenis_terbuka(): void
    {
        $op = $this->op([[$this->cs2, 10]]);
        $this->simpan($op, $this->namaMeja(4))->assertOk();
        $this->actingAs($this->owner)->get(route('production.orders.show', $op->id))->assertOk()
            ->assertSee('Ukuran Produk Custom')->assertSee('ukuran terisi 4 pcs, di OP 10 pcs');

        foreach (['', 'lainnya', ...CustomPriceCategory::pluck('code')->all()] as $kode) {
            $this->get(route('production.orders.ukuran-custom.form', $op->id) . '?kategori=' . $kode, ['X-Requested-With' => 'XMLHttpRequest'])
                ->assertOk()->assertSee('Jenis produk');
        }

        $baris = $op->customSizes()->first();
        $this->delete(route('production.orders.ukuran-custom.destroy', [$op->id, $baris->id]))->assertRedirect();
        $this->assertSame(0, $op->customSizes()->count());
    }

    // ── Hitungan disimpan di pesanan ─────────────────────────────────────────────

    /** @param array<int, array{0: Product, 1: float}> $isi */
    private function so(array $isi): SalesOrder
    {
        static $n = 0;
        $n++;
        $pelanggan = Customer::firstOrCreate(['name' => 'Alan'], ['code' => 'C-ALAN']);
        $so = SalesOrder::create(['order_number' => "SO-WC-$n", 'customer_id' => $pelanggan->id, 'warehouse_id' => $this->gudang,
            'order_date' => now()->toDateString(), 'status' => 'confirmed', 'subtotal' => 1, 'grand_total' => 1, 'paid_amount' => 0]);
        foreach ($isi as [$p, $qty]) {
            SalesOrderItem::create(['sales_order_id' => $so->id, 'product_id' => $p->id, 'description' => 'Pesanan ' . $p->sku, 'qty' => $qty,
                'conversion_to_base' => 1, 'unit_price' => 1, 'net_unit_price' => 1, 'line_subtotal' => $qty, 'line_discount' => 0, 'line_total' => $qty]);
        }

        return $so;
    }

    private function tempel(SalesOrder $so, Product $p, array $isi, bool $ganti = true)
    {
        return $this->actingAs($this->owner)->postJson(route('analisa.harga-custom.pesanan.simpan'), [
            'q' => http_build_query($isi + ['bahan' => ['utama' => $this->bahan]]),
            'sales_order_id' => $so->id, 'product_id' => $p->id, 'ganti' => $ganti,
        ]);
    }

    private function hitunganNm(string $p, int $qty): array
    {
        return ['kategori' => 'nama_meja', 'p' => $p, 't' => '7', 'sisi' => '1', 'qty' => $qty];
    }

    public function test_hitungan_pesanan_menggantikan_yang_lama_dan_mengisi_op(): void
    {
        $so = $this->so([[$this->cs2, 10]]);
        $this->tempel($so, $this->cs2, $this->hitunganNm('15', 10))->assertOk();
        $this->tempel($so, $this->cs2, $this->hitunganNm('20', 10))->assertOk()->assertJsonPath('pesan', "Tersimpan di {$so->order_number} (CS2).");
        $this->assertSame(1, SalesOrderCustomCalc::count(), 'Disimpan lagi = mengganti.');

        $op = app(ProductionOrderService::class)->create(['type' => 'custom', 'sales_order_id' => $so->id, 'warehouse_id' => $this->gudang,
            'production_date' => now()->toDateString(), 'steps' => [['name' => 'Rakit', 'department_id' => 2]],
            'outputs' => [['product_id' => $this->cs2->id, 'qty_planned' => 4, 'output_type' => 'main', 'percentage' => 100]]]);
        // Pesanan dipecah: ukuran tunggal mengikuti jumlah OP (4 pcs × 81 dtk).
        $this->assertSame([4.0], $op->customSizes()->get()->pluck('qty')->all());
        $this->assertEqualsWithDelta(5.4, $this->kartu($op)['menit'], 0.05);
    }

    public function test_hitungan_diganti_setelah_op_jalan_hanya_ditandai_sampai_diambil(): void
    {
        $so = $this->so([[$this->cs2, 10]]);
        $op = $this->op([[$this->cs2, 10]]);
        $op->update(['sales_order_id' => $so->id]);
        $this->tempel($so, $this->cs2, $this->hitunganNm('20', 10))->assertOk(); // OP sudah ada & kosong → terisi
        $this->assertEqualsWithDelta(13.5, $this->kartu($op)['menit'], 0.05);

        $this->tempel($so, $this->cs2, $this->hitunganNm('40', 10))->assertOk();
        $this->assertEqualsWithDelta(13.5, $this->kartu($op)['menit'], 0.05, 'Target OP yang jalan tidak bergeser.');
        $this->get(route('production.orders.show', $op->id))->assertOk()->assertSee('Ambil dari pesanan');

        $this->post(route('production.orders.ukuran-custom.ambil', $op->id))->assertRedirect();
        $this->assertEqualsWithDelta(22.5, $this->kartu($op)['menit'], 0.05); // 2 × (13,5 + 54) × 10
        $this->get(route('production.orders.show', $op->id))->assertDontSee('Ambil dari pesanan');
    }

    public function test_hitungan_banyak_ukuran_tampil_di_pesanan_dan_hpp_hanya_owner(): void
    {
        $so = $this->so([[$this->cs3, 5]]);
        $this->tempel($so, $this->cs3, ['kategori' => 'tutup_seserahan', 'alas' => '0', 'baris' => [
            ['p' => '37', 'l' => '32', 't' => '30', 'qty' => '2'], ['p' => '35', 'l' => '30', 't' => '25', 'qty' => '2'],
        ]])->assertOk()->assertSee('jumlah hitungan 4 pcs, di pesanan 5 pcs');

        $h = SalesOrderCustomCalc::first();
        $this->assertSame([2, 2], array_column($h->ukuran, 'qty'));
        $this->get(route('sales.orders.show', $so->id))->assertOk()->assertSee('Hitungan Custom')->assertSee('HPP Rp');
        $this->get(route('analisa.harga-custom.index', $h->isi))->assertOk()->assertSee('Simpan ke pesanan');

        $html = function (User $u) use ($so) {
            $this->actingAs($u);

            return view('erp.sales.orders.partials.custom-calcs', ['so' => $so->fresh('items.product')])->render();
        };
        $this->assertStringContainsString('HPP Rp', $html($this->owner));
        $this->assertStringNotContainsString('HPP Rp', $html(User::factory()->create(['role' => 'admin', 'is_active' => true])));

        $this->actingAs($this->owner)->delete(route('sales.orders.custom-calc.destroy', [$so->id, $h->id]))->assertRedirect();
        $this->assertSame(0, SalesOrderCustomCalc::count());
    }

    public function test_daftar_pesanan_dan_penolakan(): void
    {
        $so = $this->so([[$this->cs2, 3], [$this->cs3, 1]]);
        $this->actingAs($this->owner)->getJson(route('crm.inbox.harga-custom.pesanan', ['q' => 'alan']))->assertOk()
            ->assertJsonCount(2, 'hasil')->assertJsonPath('hasil.0.nomor', $so->order_number)->assertJsonPath('hasil.0.lama', null);

        $lain = $this->so([[$this->cs2, 3]]);
        $this->tempel($lain, $this->cs3, $this->hitunganNm('20', 3))->assertStatus(422);   // produknya tak ada di pesanan
        $this->tempel($lain, $this->cs2, $this->hitunganNm('0', 3))->assertStatus(422);    // belum terhitung
        $lain->update(['status' => 'void']);
        $this->tempel($lain, $this->cs2, $this->hitunganNm('20', 3))->assertStatus(422);
        $this->assertSame(0, SalesOrderCustomCalc::count());
    }
}
