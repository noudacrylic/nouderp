<?php

namespace Tests\Feature\Analysis;

use App\Core\Inventory\Warehouse;
use App\Models\Customer;
use App\Modules\Analysis\Services\ProductionCalendarService;
use App\Modules\Sales\Models\SalesDelivery;
use App\Modules\Sales\Models\SalesOrder;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Kalender Packing (10 Des 2026): packing dari scan resi, picking = jeda di dalam [resi dicetak,
 * di-scan] milik yang men-scan, potong kayu = jeda petugas tahap 1 sampai tahap 2 paket kayu,
 * istirahat dari jadwal karyawan.
 */
class KalenderPackingTest extends TestCase
{
    use RefreshDatabase;

    private int $fahmi;
    private int $danang;
    private int $gudang;
    private int $pelanggan;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-09 17:00:00'); // Rabu

        $dept = DB::table('production_departments')->insertGetId(['code' => 'PCK', 'name' => 'Packing', 'type' => 'non_produksi',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        foreach (['fahmi' => 'Fahmi', 'danang' => 'Danang'] as $prop => $nama) {
            $this->$prop = DB::table('sdm_karyawan')->insertGetId(['staf_code' => 'K-' . $nama, 'name' => $nama,
                'department_id' => $dept, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            foreach (range(0, 6) as $dow) {
                DB::table('sdm_karyawan_schedule')->insert([
                    'karyawan_id' => $this->$prop, 'day_of_week' => $dow,
                    'jam_masuk' => $dow ? '08:00:00' : null, 'jam_pulang' => $dow ? '16:00:00' : null,
                    'jam_istirahat_start' => $dow ? '11:30:00' : null, 'jam_istirahat_end' => $dow ? '12:30:00' : null,
                    'is_off' => $dow ? 0 : 1, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
        $this->gudang = Warehouse::create(['name' => 'Utama', 'is_sellable' => true, 'is_active' => true])->id;
        $this->pelanggan = Customer::create(['code' => 'C1', 'name' => 'Budi', 'is_active' => true])->id;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_picking_dihitung_dari_resi_dicetak_dan_tidak_dobel_dengan_paket_sebelumnya(): void
    {
        $a = $this->so('SO-A', '08:10');
        $b = $this->so('SO-B', '08:10');
        $c = $this->so('SO-C', '09:00');
        $this->scan($a, $this->fahmi, '08:20', '08:22');
        $this->scan($b, $this->fahmi, '08:30', '08:32');
        // 08:32–09:00 belum ada resi C yang tercetak → bukan picking.
        $this->scan($c, $this->fahmi, '09:20', '09:22');

        $row = $this->baris('Fahmi');
        // 08:10–08:20 (10) + 08:22–08:30 (8) + 09:00–09:20 (20)
        $this->assertSame(38 * 60, $row['detik_jenis']['picking']);
        $this->assertSame(6 * 60, $row['detik_jenis']['packing']);
        $this->assertSame(3, $row['paket']);
        $this->assertTrue(collect($row['gaps'])->contains(fn ($g) => $g['start']->format('H:i') === '08:32' && $g['end']->format('H:i') === '09:00'),
            'Jeda sebelum resi dicetak = tanpa keterangan');
    }

    public function test_jeda_lebih_dari_30_menit_bukan_picking(): void
    {
        $a = $this->so('SO-A', '08:00');
        $b = $this->so('SO-B', '08:00');
        $this->scan($a, $this->fahmi, '08:05', '08:07');
        $this->scan($b, $this->fahmi, '09:00', '09:02');

        $row = $this->baris('Fahmi');
        $this->assertSame(5 * 60, $row['detik_jenis']['picking']); // hanya 08:00–08:05
    }

    public function test_paket_bersambung_jadi_satu_blok_packing(): void
    {
        $a = $this->so('SO-A', '08:00');
        $b = $this->so('SO-B', '08:00');
        $this->scan($a, $this->danang, '08:10', '08:12');
        $this->scan($b, $this->danang, '08:12:30', '08:14');

        $packing = collect($this->baris('Danang')['blocks'])->where('jenis', 'packing')->values();
        $this->assertCount(1, $packing);
        $this->assertSame('2 paket', $packing[0]['label']);
    }

    public function test_potong_kayu_antara_tahap_1_dan_2_tanpa_istirahat_walau_rekan_absen(): void
    {
        $k = $this->so('SO-KAYU', '08:00');
        // Fahmi tidak masuk: hanya Danang yang men-scan. Tahap 1 pagi, tahap 2 setelah istirahat.
        $this->scan($k, $this->danang, '10:30', '10:32', 'kayu');
        $this->scan($k, $this->danang, '13:45', '13:47', 'kayu');

        $row = $this->baris('Danang');
        // 10:32–11:30 (58) + 12:30–13:45 (75) — istirahat 11:30–12:30 dari jadwal dibuang.
        $this->assertSame(133 * 60, $row['detik_jenis']['kayu']);
        $kayu = collect($row['blocks'])->where('jenis', 'kayu')->map(fn ($b) => $b['start']->format('H:i') . '-' . $b['end']->format('H:i'))->values()->all();
        $this->assertSame(['10:32-11:30', '12:30-13:45'], $kayu);
        $this->assertSame(0, $this->baris('Fahmi')['detik_jenis']['kayu']);
    }

    public function test_jeda_pendek_di_sela_packing_dalam_jendela_kayu_tetap_picking(): void
    {
        // Kasus Fahmi 10 Des: di antara tahap 1 & 2 masih packing paket lain dengan jeda 11–14 mnt.
        $k = $this->so('SO-KAYU', '08:00');
        $a = $this->so('SO-A', '08:00');
        $b = $this->so('SO-B', '08:00');
        $this->scan($k, $this->fahmi, '09:50', '09:59', 'kayu');
        $this->scan($a, $this->fahmi, '10:10', '10:32');
        $this->scan($b, $this->fahmi, '10:46', '10:56');
        $this->scan($k, $this->fahmi, '13:54', '13:57', 'kayu');

        $row = $this->baris('Fahmi');
        $kayu = collect($row['blocks'])->where('jenis', 'kayu')->map(fn ($x) => $x['start']->format('H:i') . '-' . $x['end']->format('H:i'))->values()->all();
        // 09:59–10:10 & 10:32–10:46 = picking; 10:56–13:54 (dikurangi istirahat) = potong kayu.
        $this->assertSame(['10:56-11:30', '12:30-13:54'], $kayu);
        $this->assertSame((11 + 14) * 60, $row['detik_jenis']['picking']);
    }

    public function test_paket_kayu_tanpa_tahap_2_ditandai(): void
    {
        $k = $this->so('SO-KAYU', '08:00');
        $this->scan($k, $this->fahmi, '10:30', '10:32', 'kayu');

        $pk = $this->bagian();
        $this->assertCount(1, $pk['kayu_tanpa_tahap2']);
        $this->assertSame('SO-KAYU', $pk['kayu_tanpa_tahap2'][0]['order_number']);
        $this->assertTrue($pk['kayu_tanpa_tahap2'][0]['menunggu']); // hari ini: tahap 2 masih ditunggu

        Carbon::setTestNow('2026-12-10 09:00:00');
        $this->assertFalse($this->bagian()['kayu_tanpa_tahap2'][0]['menunggu']); // hari sudah lewat: tidak ada
    }

    public function test_tanpa_opsi_packing_kalender_produksi_tidak_berubah(): void
    {
        $a = $this->so('SO-A', '08:00');
        $this->scan($a, $this->fahmi, '08:05', '08:07');

        $kal = app(ProductionCalendarService::class);
        $this->assertNull(collect($kal->build(Carbon::parse('2026-12-09'))['departments'])->firstWhere('jenis', 'packing'));

        $dengan = $kal->build(Carbon::parse('2026-12-09'), true);
        $this->assertNotNull(collect($dengan['departments'])->firstWhere('jenis', 'packing'));
        $this->assertSame(0, $dengan['totals']['slot_count'], 'Packing tidak masuk total kapasitas produksi');
    }

    public function test_sj_terkirim_tanpa_scan_dihitung(): void
    {
        $a = $this->so('SO-A', '08:00');
        $this->so('SO-LUPA', '08:00');
        $this->scan($a, $this->fahmi, '08:05', '08:07');

        $this->assertSame(['SO-LUPA'], $this->bagian()['tanpa_scan']->pluck('order_number')->all());
    }

    // ── bantu ──────────────────────────────────────────────────────────────────

    private function so(string $no, string $jamCetak): SalesOrder
    {
        $so = SalesOrder::create(['order_number' => $no, 'customer_id' => $this->pelanggan, 'warehouse_id' => $this->gudang,
            'order_date' => '2026-12-09', 'status' => 'confirmed', 'subtotal' => 100000, 'grand_total' => 100000, 'paid_amount' => 100000]);
        SalesDelivery::create(['delivery_number' => 'DO-' . $no, 'sales_order_id' => $so->id, 'warehouse_id' => $this->gudang,
            'delivery_date' => '2026-12-09', 'tracking_number' => 'R-' . $no, 'status' => 'posted',
            'resi_printed_at' => "2026-12-09 {$jamCetak}:00"]);

        return $so;
    }

    private function scan(SalesOrder $so, int $karyawan, string $mulai, string $selesai, string $jenis = 'buble_kardus'): void
    {
        $jam = fn ($j) => '2026-12-09 ' . (strlen($j) === 5 ? $j . ':00' : $j);
        DB::table('packing_catatan')->insert([
            'sales_order_id' => $so->id, 'kode' => 'R-' . $so->order_number, 'resi' => 'R-' . $so->order_number,
            'jenis_paket' => $jenis, 'meja' => 1, 'karyawan_id' => $karyawan, 'status' => 'selesai',
            'mulai_at' => $jam($mulai), 'selesai_at' => $jam($selesai), 'cara_selesai' => 'scan_kedua',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function bagian(): array
    {
        return collect(app(ProductionCalendarService::class)->build(Carbon::parse('2026-12-09'), true)['departments'])
            ->firstWhere('jenis', 'packing');
    }

    private function baris(string $nama): array
    {
        return collect($this->bagian()['rows'])->firstWhere('name', $nama);
    }
}
