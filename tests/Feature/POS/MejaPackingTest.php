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

    public function test_scan_kedua_resi_sama_menyelesaikan_paket(): void
    {
        $this->so('SO-K', resi: 'JXK');
        $this->scan(['kode' => 'JXK'])->assertJsonPath('tingkat', 'ok');
        Carbon::setTestNow('2026-11-30 09:03:00');
        $this->scan(['kode' => 'JXK'])->assertOk()->assertJsonPath('tingkat', 'selesai')->assertJsonPath('berjalan', null);

        $c = PackingCatatan::sole();
        $this->assertSame(['selesai', 'scan_kedua', 180], [$c->status, $c->cara_selesai, $c->detik()]);
    }

    /** Uji HP 2 Des: kamera membaca resi saat mulai, lalu barcode nomor pesanan saat selesai → dulu jadi 2 catatan. */
    public function test_scan_nomor_pesanan_menutup_paket_yang_dimulai_dengan_resi(): void
    {
        $this->so('SO-N', resi: 'JXN');
        $this->scan(['kode' => 'JXN'])->assertJsonPath('tingkat', 'ok');
        $this->scan(['kode' => 'SO-N'])->assertOk()->assertJsonPath('tingkat', 'selesai');

        $c = PackingCatatan::sole();
        $this->assertSame(['selesai', 'scan_kedua', 'JXN'], [$c->status, $c->cara_selesai, $c->resi]);
    }

    private function potong(int $id, int $seq, string $isi)
    {
        return $this->actingAs($this->user)->call('POST', route('pos.fulfillment.meja-packing.video.potong', $id) . "?seq={$seq}&mime=video/mp4",
            [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], $isi);
    }

    public function test_video_potongan_disambung_berurutan_ke_nas_dan_dibuang_saat_salah_scan(): void
    {
        $root = sys_get_temp_dir() . '/packing-video-' . uniqid();
        config(['packing.video_root' => $root, 'galeri.wajib_mount' => false]);

        $this->so('SO-V', resi: 'JXV1');
        $id = $this->scan(['kode' => 'JXV1'])->json('berjalan.id');

        $this->potong($id, 0, 'AAA')->assertOk()->assertJsonPath('diterima', 1);
        $this->potong($id, 0, 'AAA')->assertOk()->assertJsonPath('diterima', 1);      // kiriman ulang diabaikan
        $this->potong($id, 2, 'CCC')->assertStatus(409)->assertJsonPath('diterima', 1); // potongan 1 belum ada
        $this->potong($id, 1, 'BBB')->assertOk()->assertJsonPath('diterima', 2);
        $this->actingAs($this->user)->postJson(route('pos.fulfillment.meja-packing.video.tutup', $id), ['total' => 2])
            ->assertJsonPath('status', 'lengkap');

        $c = PackingCatatan::find($id);
        $this->assertStringEndsWith('.mp4', $c->video_path);
        $this->assertStringContainsString('SO-V_JXV1', $c->video_path);
        $this->assertSame('AAABBB', file_get_contents($root . '/' . $c->video_path));
        $this->assertSame(6, (int) $c->video_bytes);

        $this->actingAs($this->user)->get(route('pos.fulfillment.meja-packing.video', $id))->assertOk();
        $this->actingAs($this->user)->getJson(route('pos.fulfillment.meja-packing.keadaan', ['meja' => 1]))
            ->assertJsonPath('riwayat.0.video', route('pos.fulfillment.meja-packing.video', $id));

        // Salah scan → berkas dibuang, potongan susulan ditolak (410) supaya HP berhenti mengirim.
        $this->actingAs($this->user)->postJson(route('pos.fulfillment.meja-packing.batal', $id), ['meja' => 1])->assertOk();
        $this->assertFileDoesNotExist($root . '/' . $c->video_path);
        $this->potong($id, 2, 'CCC')->assertStatus(410);

        $this->actingAs($this->user)->get(route('pos.fulfillment.meja-packing.kamera'))->assertOk()->assertSee('Nyalakan kamera')->assertSee('Fahmi');
        \Illuminate\Support\Facades\File::deleteDirectory($root);
    }

    /** 3 Des: server reboot, mount NAS packing gagal permanen tanpa ada yang tahu. */
    public function test_alarm_telegram_nas_packing_putus_dan_pulih(): void
    {
        config(['galeri.wajib_mount' => true, 'crm.store_open_hour' => 8, 'crm.store_close_hour' => 16]);
        $pesan = [];
        $this->mock(\App\Modules\Notifications\Services\TelegramNotifier::class)
            ->shouldReceive('notifyApprovers')->andReturnUsing(function ($t) use (&$pesan) { $pesan[] = $t; return 1; });
        $svc = \Mockery::mock(\App\Modules\POS\Services\PackingVideoService::class)->makePartial();
        $svc->shouldReceive('tersambung')->andReturn(false, false, false, false, true, true);

        $this->assertSame('putus', $svc->pantau(Carbon::parse('2026-12-06 10:00')));      // Minggu: diam
        $this->assertSame('dikabari', $svc->pantau(Carbon::parse('2026-12-07 09:00')));
        $this->assertSame('putus', $svc->pantau(Carbon::parse('2026-12-07 09:05')));      // tidak diulang tiap 5 menit
        $this->assertSame('dikabari', $svc->pantau(Carbon::parse('2026-12-07 11:01')));   // pengingat setelah 2 jam
        $this->assertSame('pulih', $svc->pantau(Carbon::parse('2026-12-07 11:06')));
        $this->assertSame('aman', $svc->pantau(Carbon::parse('2026-12-07 11:11')));

        $this->assertCount(3, $pesan);
        $this->assertStringContainsString('PUTUS', $pesan[0]);
        $this->assertStringContainsString('6 Des', $pesan[0]);   // sejak pertama terdeteksi, bukan sejak dikabari
        $this->assertStringContainsString('tersambung lagi', $pesan[2]);
    }

    public function test_video_lewat_masa_simpan_dibuang_kecuali_pesanan_beretur(): void
    {
        $root = sys_get_temp_dir() . '/packing-sapu-' . uniqid();
        config(['packing.video_root' => $root, 'galeri.wajib_mount' => false, 'packing.simpan_hari' => 60]);

        $ids = [];
        foreach (['LAMA' => '2026-09-01 09:00:00', 'RETUR' => '2026-09-01 10:00:00', 'BARU' => '2026-11-20 09:00:00'] as $no => $jam) {
            Carbon::setTestNow($jam);
            $this->so("SO-$no", resi: "JX$no");
            $ids[$no] = $this->scan(['kode' => "JX$no"])->json('berjalan.id');
            $this->potong($ids[$no], 0, 'X')->assertOk();
            $this->actingAs($this->user)->postJson(route('pos.fulfillment.meja-packing.selesai'), ['meja' => 1]);
        }
        DB::table('sales_returns')->insert(['return_number' => 'RT-1', 'sales_order_id' => SalesOrder::where('order_number', 'SO-RETUR')->value('id'),
            'customer_id' => $this->pelanggan, 'return_date' => '2026-09-10', 'status' => 'draft',
            'created_at' => now(), 'updated_at' => now()]);

        Carbon::setTestNow('2026-11-30 03:45:00');
        $berkasLama = $root . '/' . PackingCatatan::find($ids['LAMA'])->video_path;
        $this->artisan('packing:sapu-video')->assertSuccessful();

        $this->assertFileDoesNotExist($berkasLama);
        $this->assertSame([null, 'dihapus'], [PackingCatatan::find($ids['LAMA'])->video_path, PackingCatatan::find($ids['LAMA'])->video_status]);
        $this->assertNotNull(PackingCatatan::find($ids['RETUR'])->video_path);
        $this->assertNotNull(PackingCatatan::find($ids['BARU'])->video_path);
        \Illuminate\Support\Facades\File::deleteDirectory($root);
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

    public function test_jenis_paket_dari_sku_dan_pesanan_campuran_pakai_yang_terberat(): void
    {
        $J = \App\Modules\POS\Services\JenisPaketService::class;
        $this->assertSame('buble', $J::dariBaris('AS-JE-3010-KI-STD', 'Akrilik Sign'));
        $this->assertSame('buble', $J::dariBaris('KOIN-PUAS', 'Koin'));
        $this->assertSame('buble_kardus', $J::dariBaris('TBKD-13-1', 'Tempat Brosur KD'));
        $this->assertSame('buble_kardus', $J::dariBaris('TB-13-T1P', 'Tempat Brosur'));
        $this->assertSame('custom', $J::dariBaris('TB-13-T1-M5', 'Tempat Brosur'));
        $this->assertSame('buble_kardus', $J::dariBaris('FF-2R', 'Frame Foto'));
        $this->assertSame('kardus', $J::dariBaris('AM-30x30x6', 'Frame Mahar'));
        $this->assertSame('kayu', $J::dariBaris('AM-30x30x6-GPK', 'Frame Mahar Packing Kayu'));
        $this->assertSame('kayu', $J::dariBaris('KS-K3-M2-PK', 'Kotak Saran Packing Kayu'));
        $this->assertSame('kayu', $J::dariBaris('623825528', 'Jasa Packing Kayu'));
        $this->assertSame('custom', $J::dariBaris('CS2', 'Produk Custom 2'));
        $this->assertNull($J::dariBaris('SRV00001', 'Jasa Perbaikan'));

        $so = $this->so('SO-CAMPUR');
        $ks = Product::create(['sku' => 'KS-K1-M3', 'name' => 'Kotak Saran', 'sale_type' => 'ready', 'base_unit' => 'pcs',
            'base_price' => 1, 'is_active' => true, 'is_sellable' => true]);
        $koin = Product::create(['sku' => 'KOIN-1', 'name' => 'Koin', 'sale_type' => 'ready', 'base_unit' => 'pcs',
            'base_price' => 1, 'is_active' => true, 'is_sellable' => true]);
        DB::table('sales_order_items')->where('sales_order_id', $so->id)->delete();
        foreach ([$koin->id, $ks->id] as $pid) {
            SalesOrderItem::create(['sales_order_id' => $so->id, 'product_id' => $pid, 'qty' => 1, 'conversion_to_base' => 1,
                'unit_price' => 1, 'net_unit_price' => 1, 'line_subtotal' => 1, 'line_discount' => 0, 'line_total' => 1]);
        }
        $this->assertSame('kardus', $J::dariPesanan($so->fresh()));
    }

    public function test_penilaian_packing_pelanggaran_salah_packing_dan_kecepatan(): void
    {
        Carbon::setTestNow('2026-12-10 09:00:00');
        $periode = DB::table('sdm_periode_penggajian')->insertGetId(['code' => 'P-2612', 'bulan' => 12, 'tahun' => 2026, 'label' => 'Des',
            'start_date' => '2026-12-01', 'end_date' => '2026-12-31', 'created_at' => now(), 'updated_at' => now()]);
        // 8 Des: Fahmi & Danang masuk; 9 Des: hanya Danang.
        foreach ([['2026-12-08', $this->fahmi], ['2026-12-08', $this->danang], ['2026-12-09', $this->danang]] as [$tgl, $k]) {
            DB::table('sdm_attendance')->insert(['periode_id' => $periode, 'karyawan_id' => $k, 'tanggal' => $tgl, 'on_work1' => '07:10:00',
                'created_at' => now(), 'updated_at' => now()]);
        }

        // SO-A di-scan Fahmi 6 menit (scan kedua), lalu diretur karena kesalahan packing.
        $a = $this->so('SO-A', resi: 'JXA');
        Carbon::setTestNow('2026-12-08 08:00:00');
        $this->scan(['kode' => 'JXA'])->assertOk();
        Carbon::setTestNow('2026-12-08 08:06:00');
        $this->scan(['kode' => 'JXA'])->assertOk();
        $this->assertSame('custom', PackingCatatan::first()->jenis_paket);   // TP-01 = awalan lain → kardus custom

        // Terkirim tanpa scan: SO-B (8 Des → Fahmi & Danang), SO-C (9 Des → Danang). SO-D ambil di toko: bukan pelanggaran.
        // Sebelum "mulai berlaku" (SO-E, 5 Des) tidak dihitung.
        foreach (['B' => '2026-12-08', 'C' => '2026-12-09', 'D' => '2026-12-09', 'E' => '2026-12-05'] as $h => $tgl) {
            $so = $this->so("SO-$h");
            SalesDelivery::create(['delivery_number' => "DO-$h", 'sales_order_id' => $so->id, 'warehouse_id' => $this->gudang,
                'delivery_date' => $tgl, 'status' => 'posted', 'delivery_method' => $h === 'D' ? 'ambil_toko' : 'kurir']);
        }
        Carbon::setTestNow('2026-12-10 09:00:00');

        $this->actingAs($this->user)->post(route('sdm.penilaian.packing.simpan'), ['mulai' => '2026-12-07', 'standar' => ['custom' => '5']])->assertRedirect();

        $retur = \App\Modules\Sales\Models\SalesReturn::create(['return_number' => 'RT-9', 'sales_order_id' => $a->id, 'customer_id' => $this->pelanggan,
            'return_date' => '2026-12-09', 'status' => 'draft']);
        $this->actingAs($this->user)->post(route('sales.returns.penyebab', $retur->id), ['penyebab' => 'packing', 'penyebab_catatan' => 'sudut tanpa buble'])
            ->assertRedirect();
        $this->assertSame('packing', $retur->fresh()->penyebab);

        $d = app(\App\Modules\POS\Services\PenilaianPackingService::class)->bulan(Carbon::parse('2026-12-01'));
        $orang = $d['petugas']->keyBy('nama');
        $this->assertSame(['paket' => 1, 'pelanggaran' => 1, 'salah' => 1, 'pencatatan' => 50.0],
            collect($orang['Fahmi'])->only(['paket', 'pelanggaran', 'salah', 'pencatatan'])->all());
        $this->assertSame(0.83, $orang['Fahmi']['kecepatan']);   // standar 5 mnt ÷ 6 mnt
        $this->assertSame(['paket' => 0, 'pelanggaran' => 2, 'salah' => 0], collect($orang['Danang'])->only(['paket', 'pelanggaran', 'salah'])->all());
        $this->assertSame(['paket' => 1, 'pelanggaran' => 2, 'salah' => 1, 'pencatatan' => 33.3], $d['tim']);

        $this->actingAs($this->user)->get(route('sdm.penilaian.packing', ['bulan' => '2026-12']))->assertOk()
            ->assertSee('SO-B')->assertSee('SO-C')->assertDontSee('SO-D')->assertDontSee('SO-E')->assertSee('sudut tanpa buble');
        $this->actingAs($this->user)->get(route('sdm.penilaian.index', ['bulan' => '2026-12']))->assertOk()
            ->assertSee('1 paket · 1 tanpa scan · 1 salah packing');
        $this->actingAs($this->user)->get(route('sales.returns.show', $retur->id))->assertOk()->assertSee('Penyebab Retur');
    }
}
