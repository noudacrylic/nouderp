<?php

namespace Tests\Feature\CRM;

use App\Core\Inventory\Warehouse;
use App\Models\Customer;
use App\Modules\CRM\ChatManager;
use App\Modules\CRM\Models\CrmOutboxMessage;
use App\Modules\POS\Services\FulfillmentReadinessService;
use App\Modules\POS\Services\PickupReadyService;
use App\Modules\Production\Models\ProductionOrder;
use App\Modules\Sales\Models\SalesOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Jalur otomatis "Siap Diambil" sejak 1 Des 2026: hanya pesanan ambil-toko yang semua OP-nya
 * selesai. Pesanan stok siap (tanpa OP) TIDAK boleh ikut — itulah alasan pemindaian penuh
 * dimatikan 22 Okt. Bucket kesiapan dipalsukan: yang diuji syarat produksinya.
 */
class SiapDiambilSelesaiProduksiTest extends TestCase
{
    use RefreshDatabase;

    private int $gudang;

    protected function setUp(): void
    {
        parent::setUp();
        config(['crm.dry_run' => true]);
        app(ChatManager::class)->fake()->reset();
        $this->gudang = Warehouse::firstOrCreate(['name' => 'Gudang Uji Ambil'])->id;
    }

    /** @param SalesOrder[] $siap pesanan yang menurut bucket kesiapan sudah siap */
    private function bucketSiap(array $siap): void
    {
        $baris = collect($siap)->map(fn (SalesOrder $so) => ['id' => $so->id, 'is_pickup' => true]);
        $this->mock(FulfillmentReadinessService::class, fn ($m) => $m->shouldReceive('bucket')
            ->andReturnUsing(fn (string $b) => $b === 'perlu_diproses' ? $baris : collect()));
    }

    private function pesanan(): SalesOrder
    {
        $cust = Customer::create(['code' => 'C-' . uniqid(), 'name' => 'Budi', 'phone' => '628998844666', 'wa_opt_in' => true, 'is_active' => true]);

        return SalesOrder::create([
            'order_number' => 'SO-AMB-' . uniqid(), 'customer_id' => $cust->id, 'warehouse_id' => $this->gudang,
            'order_date' => now()->toDateString(), 'status' => 'confirmed', 'grand_total' => 100000,
            'delivery_method' => 'ambil_toko', 'pickup_code' => 'AMB-' . random_int(1000, 9999),
        ]);
    }

    private function op(SalesOrder $so, string $status, ?int $gabungKe = null): ProductionOrder
    {
        return ProductionOrder::create([
            'order_number' => 'OP-' . uniqid(), 'type' => 'custom', 'warehouse_id' => $this->gudang,
            'sales_order_id' => $so->id, 'planned_cycles' => 1, 'planned_qty' => 1,
            'production_date' => now()->toDateString(), 'status' => $status, 'merged_into_id' => $gabungKe,
        ]);
    }

    private function siapAmbil(SalesOrder $so): int
    {
        return CrmOutboxMessage::where('sales_order_id', $so->id)->where('event', CrmOutboxMessage::EVENT_SIAP_AMBIL)->count();
    }

    public function test_op_selesai_ditandai_siap_dan_pembeli_dikabari_sekali(): void
    {
        $selesai = $this->pesanan();
        $this->op($selesai, 'finalized');
        $this->op($selesai, 'cancelled');   // OP batal tak menahan
        $this->bucketSiap([$selesai]);

        $hasil = app(PickupReadyService::class)->pindaiSelesaiProduksi();
        app(PickupReadyService::class)->pindaiSelesaiProduksi();   // run berikutnya tak mengulang

        $this->assertSame([$selesai->order_number], $hasil['nomor']);
        $this->assertNotNull($selesai->fresh()->ready_at);
        $this->assertSame(1, $this->siapAmbil($selesai));
    }

    public function test_stok_siap_tanpa_op_dan_op_belum_selesai_tidak_disentuh(): void
    {
        $stokSiap = $this->pesanan();
        $masihJalan = $this->pesanan();
        $this->op($masihJalan, 'finalized');
        $this->op($masihJalan, 'in_progress');
        $this->bucketSiap([$stokSiap, $masihJalan]);

        $this->artisan('pos:pindai-siap-diambil --selesai-produksi')->assertSuccessful();

        $this->assertNull($stokSiap->fresh()->ready_at);
        $this->assertNull($masihJalan->fresh()->ready_at);
        $this->assertSame(0, CrmOutboxMessage::where('event', CrmOutboxMessage::EVENT_SIAP_AMBIL)->count());
    }

    public function test_op_digabung_menunggu_op_tujuannya_selesai(): void
    {
        $so = $this->pesanan();
        $tujuan = $this->op($this->pesanan(), 'in_progress');
        $this->op($so, 'finalized', $tujuan->id);
        $this->bucketSiap([$so]);
        $siap = app(PickupReadyService::class);

        $this->assertSame(0, $siap->pindaiSelesaiProduksi()['ditandai']);

        $tujuan->update(['status' => 'finalized']);
        $this->assertSame(1, $siap->pindaiSelesaiProduksi()['ditandai']);
        $this->assertSame(1, $this->siapAmbil($so));
    }
}
