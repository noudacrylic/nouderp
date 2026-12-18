<?php

namespace Tests\Feature\Production;

use App\Core\Accounting\Account;
use App\Core\Journal\Journal;
use App\Core\Journal\JournalLine;
use App\Core\Inventory\Warehouse;
use App\Enums\AccountCodeEnum;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Models\Customer;
use App\Modules\Finance\Models\CashDisbursement;
use App\Modules\Finance\Models\CashDisbursementLine;
use App\Modules\Production\Models\ProductionOrder;
use App\Modules\Production\Services\ProductionOrderService;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Services\SalesOrderCostService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Belanja bahan custom yang dibeli sebelum OP ada dicatat di 1204 (biaya pesanan), lalu
 * dimasukkan manual ke WIP OP milik pesanannya: Dr WIP / Cr 1204. Yang dijaga:
 *  - masuk WIP & tidak diakui lagi saat faktur (tidak dobel HPP);
 *  - dikeluarkan / OP batal → kembali ke 1204 (atau ke beban bila sudah difakturkan);
 *  - hanya biaya milik pesanan OP itu.
 */
class BiayaTertahanOpTest extends TestCase
{
    use RefreshDatabase;

    private SalesOrderCostService $biaya;
    private Account $kas;
    private Account $hpp;
    private int $wipId;
    private int $deferredId;
    private Warehouse $gudang;

    protected function setUp(): void
    {
        parent::setUp();
        $this->biaya = app(SalesOrderCostService::class);

        $this->kas = Account::firstOrCreate(['code' => '1101'], ['name' => 'Kas', 'type' => 'asset']);
        $this->hpp = Account::firstOrCreate(['code' => AccountCodeEnum::ORDER_COST_COGS], ['name' => 'HPP Jasa', 'type' => 'expense']);
        $this->wipId = Account::firstOrCreate(['code' => AccountCodeEnum::WIP], ['name' => 'WIP', 'type' => 'asset'])->id;
        $this->deferredId = $this->biaya->deferredAccountId();
        $this->gudang = Warehouse::firstOrCreate(['name' => 'Gudang Uji Biaya Tertahan']);

        app(\App\Core\Period\PeriodService::class)->ensureOpen(now());
    }

    private function pesanan(): SalesOrder
    {
        $c = Customer::create(['code' => 'C-BT-' . uniqid(), 'name' => 'Pelanggan Uji', 'phone' => '0800' . random_int(1000000, 9999999), 'is_active' => true]);

        return SalesOrder::create([
            'order_number' => 'SO-BT-' . uniqid(), 'customer_id' => $c->id, 'warehouse_id' => $this->gudang->id,
            'order_date' => now(), 'status' => 'confirmed', 'grand_total' => 500000,
        ]);
    }

    private function op(SalesOrder $so, string $status = 'in_progress'): ProductionOrder
    {
        return ProductionOrder::create([
            'order_number' => 'OP-BT-' . uniqid(), 'type' => 'custom', 'sales_order_id' => $so->id,
            'warehouse_id' => $this->gudang->id, 'planned_qty' => 1, 'planned_cycles' => 1,
            'production_date' => now()->toDateString(), 'status' => $status,
        ]);
    }

    private function belanja(SalesOrder $so, float $nominal, string $nomor): CashDisbursementLine
    {
        $cd = CashDisbursement::create([
            'number' => $nomor, 'date' => now()->toDateString(), 'type' => 'general',
            'cash_account_id' => $this->kas->id, 'payee' => 'Toko Bahan', 'total' => $nominal, 'status' => 'posted',
        ]);

        return CashDisbursementLine::create([
            'cash_disbursement_id' => $cd->id, 'account_id' => $this->hpp->id,
            'sales_order_id' => $so->id, 'amount' => $nominal, 'description' => 'Bahan custom',
        ]);
    }

    private function faktur(SalesOrder $so): SalesInvoice
    {
        return SalesInvoice::create([
            'invoice_number' => 'SI-BT-' . uniqid(), 'sales_order_id' => $so->id, 'customer_id' => $so->customer_id,
            'warehouse_id' => $this->gudang->id, 'invoice_date' => now()->toDateString(), 'status' => 'posted',
        ]);
    }

    private function saldo(int $accountId): float
    {
        $r = JournalLine::where('account_id', $accountId)
            ->whereHas('journal', fn ($q) => $q->where('status', '!=', 'void'))
            ->selectRaw('COALESCE(SUM(debit),0) - COALESCE(SUM(credit),0) as s')->first();

        return (float) $r->s;
    }

    public function test_masuk_wip_dan_tidak_diakui_lagi_saat_faktur(): void
    {
        $so = $this->pesanan();
        $op = $this->op($so);
        $a  = $this->belanja($so, 150000, 'CD-BT-1');
        $b  = $this->belanja($so, 40000, 'CD-BT-2');

        $this->assertCount(2, $this->biaya->linesForProductionOrder($op));

        $n = $this->biaya->moveToProductionOrder($op, [$a->id]);

        $this->assertSame(1, $n);
        $this->assertSame($op->id, (int) $a->fresh()->production_order_id);
        $this->assertEqualsWithDelta(150000, $this->saldo($this->wipId), 0.01);
        $this->assertEqualsWithDelta(-150000, $this->saldo($this->deferredId), 0.01);
        $this->assertEqualsWithDelta(150000, app(ProductionOrderService::class)->wipBreakdown($op->id)['deferred_cost'], 0.01);
        $this->assertEqualsWithDelta(150000, app(ProductionOrderService::class)->wipBreakdown($op->id)['total'], 0.01);

        // Faktur: hanya baris yang tidak masuk OP yang jadi beban.
        $this->biaya->recognizeForInvoice($this->faktur($so));
        $this->assertNull($a->fresh()->cost_invoice_id);
        $this->assertNotNull($b->fresh()->cost_invoice_id);
        $this->assertEqualsWithDelta(40000, $this->saldo($this->hpp->id), 0.01);
    }

    public function test_dikeluarkan_kembali_ke_1204_atau_beban_bila_sudah_faktur(): void
    {
        $so = $this->pesanan();
        $op = $this->op($so);
        $a  = $this->belanja($so, 100000, 'CD-BT-3');
        $this->biaya->moveToProductionOrder($op, [$a->id]);

        $this->biaya->returnFromProductionOrder($a->fresh());
        $a->refresh();
        $this->assertNull($a->production_order_id);
        $this->assertNull($a->cost_recognition_journal_id);
        $this->assertEqualsWithDelta(0, $this->saldo($this->wipId), 0.01);

        // Masuk lagi, lalu SO difakturkan, lalu dikeluarkan → langsung jadi beban.
        $this->biaya->moveToProductionOrder($op, [$a->id]);
        $this->faktur($so);
        $this->biaya->returnFromProductionOrder($a->fresh());
        $this->assertNotNull($a->fresh()->cost_invoice_id);
        $this->assertEqualsWithDelta(100000, $this->saldo($this->hpp->id), 0.01);
        $this->assertEqualsWithDelta(0, $this->saldo($this->wipId), 0.01);
        $this->assertSame(2, Journal::where('reference_type', SalesOrderCostService::OP_REFERENCE_TYPE)->where('reference_id', $a->id)->count());
    }

    public function test_op_batal_mengembalikan_biaya(): void
    {
        $so = $this->pesanan();
        $op = $this->op($so, 'confirmed');
        $a  = $this->belanja($so, 75000, 'CD-BT-4');
        $this->biaya->moveToProductionOrder($op, [$a->id]);

        app(ProductionOrderService::class)->cancel($op->id);

        $this->assertSame('cancelled', $op->fresh()->status);
        $this->assertNull($a->fresh()->production_order_id);
        $this->assertEqualsWithDelta(0, $this->saldo($this->wipId), 0.01);
        $this->assertEqualsWithDelta(0, $this->saldo($this->deferredId), 0.01);
    }

    public function test_biaya_pesanan_lain_dan_op_tertutup_ditolak(): void
    {
        $so   = $this->pesanan();
        $lain = $this->belanja($this->pesanan(), 50000, 'CD-BT-5');

        try {
            $this->biaya->moveToProductionOrder($this->op($so), [$lain->id]);
            $this->fail('Biaya pesanan lain seharusnya ditolak.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('bukan milik pesanan', $e->getMessage());
        }

        $milik = $this->belanja($so, 50000, 'CD-BT-6');
        $this->expectException(\DomainException::class);
        $this->biaya->moveToProductionOrder($this->op($so, 'finalized'), [$milik->id]);
    }

    public function test_tombol_masukkan_di_halaman_op(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $so = $this->pesanan();
        $op = $this->op($so);
        $a  = $this->belanja($so, 120000, 'CD-BT-7');

        $this->actingAs($admin)->get(route('production.orders.show', $op->id))
            ->assertOk()->assertSee('Biaya tertahan dari pesanan')->assertSee('CD-BT-7');

        $this->actingAs($admin)->from(route('production.orders.show', $op->id))
            ->post(route('production.orders.biaya-tertahan.store', $op->id), ['line_ids' => [$a->id]])
            ->assertSessionHas('success');
        $this->assertSame($op->id, (int) $a->fresh()->production_order_id);

        $this->actingAs($admin)->from(route('production.orders.show', $op->id))
            ->delete(route('production.orders.biaya-tertahan.destroy', [$op->id, $a->id]))
            ->assertSessionHas('success');
        $this->assertNull($a->fresh()->production_order_id);
    }
}
