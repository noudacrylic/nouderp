<?php

namespace Tests\Feature\Analysis;

use App\Models\User;
use App\Modules\Analysis\Models\CustomPriceCategory;
use App\Modules\Analysis\Models\CustomPriceMaterial;
use App\Modules\Analysis\Models\CustomPriceSample;
use App\Modules\Analysis\Services\ChannelPricingService;
use App\Modules\Analysis\Services\CustomPriceService;
use App\Modules\Analysis\Services\MaterialRecipeService;
use App\Modules\Analysis\Services\ProductHppService;
use App\Modules\Analysis\Services\ProductionQuotaService;
use App\Modules\Production\Models\Department;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Harga Custom — resep Kotak + rumus harga yang disepakati pemilik 15 Okt 2026.
 *
 * Angka uji dipilih supaya bisa dihitung tangan: kotak 30×20×15 bertutup engsel 2 dan satu
 * sekat melintang, bahan 2 mm Rp405.000 per lembar 122×244.
 */
class CustomPriceServiceTest extends TestCase
{
    use RefreshDatabase;

    public const TARIF = 36_000.0;      // Rp per slot-jam → Rp10 per detik
    public const JAM_PER_SLOT = 7.0;
    public const LUAS_LEMBAR = 244 * 122;

    /**
     * Waktu dasar kotak uji (rumus 25 Nov 2026):
     *  CNC   = keliling 5900 mm ÷ 24 mm/dtk + 30 mnt/lembar × 3000 cm² ÷ luas lembar
     *  rakit = 6 komponen × 15 dtk + 210 cm lem × 2,2 dtk + 2 engsel × 60 dtk = 672
     */
    private function cncDasar(): float
    {
        return 5900 / 24 + 1800 * 3000 / self::LUAS_LEMBAR;
    }

    public const RAKIT_DASAR = 672.0;

    private int $cnc;
    private int $asm;
    private int $bahan;
    private int $engsel;
    private CustomPriceCategory $kotak;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cnc = Department::create(['code' => 'PRD-001', 'name' => 'CNC', 'type' => 'produksi', 'is_active' => true])->id;
        $this->asm = Department::create(['code' => 'PRD-002', 'name' => 'Assembling', 'type' => 'produksi', 'is_active' => true])->id;

        $this->bahan = DB::table('products')->insertGetId([
            'sku' => 'L-4x8-2-T', 'name' => 'Akrilik Lembaran 2 mm Bening', 'last_cost' => 405_000,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('production_raw_materials')->insert([
            'product_id' => $this->bahan, 'panjang' => 244, 'lebar' => 122, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->engsel = DB::table('products')->insertGetId([
            'sku' => 'ENG-1', 'name' => 'Engsel Akrilik Kecil', 'last_cost' => 2_000,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->kotak = CustomPriceCategory::where('code', 'kotak')->firstOrFail();
        $this->kotak->update([
            'cnc_department_id'      => $this->cnc,
            'assembly_department_id' => $this->asm,
            'setup_cost'             => 100_000,
            'markup_percent'         => 60,
            'waste_percent'          => 15,
            'min_order_enabled'      => true,
        ]);

        $this->stubKuota();
    }

    private function input(array $extra = []): array
    {
        return array_merge([
            'p' => '30', 'l' => '20', 't' => '15',
            'bahan' => ['utama' => $this->bahan],
            'sekat_lt' => '1',
            'tutup' => '1', 'tutup_tipe' => 'engsel', 'engsel_product_id' => $this->engsel, 'engsel_qty' => '2',
        ], $extra);
    }

    public function test_geometri_kotak_panel_lem_dan_waktu_dasar(): void
    {
        $geo = app(CustomPriceService::class)->geometry($this->kotak, $this->input());

        $this->assertTrue($geo['ok'], implode(' ', $geo['errors'] ?? []));

        // alas 600 + depan/belakang 2×450 + samping 2×300 + sekat 300 + tutup 600
        $this->assertEqualsWithDelta(3000, $geo['area_total'], 0.001);
        // dinding: 4×15 + 2×(30+20) = 160; sekat melintang: 2×15 + 20 = 50
        $this->assertEqualsWithDelta(210, $geo['lem_cm'], 0.001);
        // keliling: 1000 + 1800 + 1400 + 700 + 1000 mm
        $this->assertEqualsWithDelta(5900, $geo['cut_mm'], 0.001);

        // 2 mm → 24 mm/dtk (dibaca dari nama) + persiapan per lembar dibagi luas
        $this->assertEqualsWithDelta($this->cncDasar(), $geo['cnc_base_sec'], 0.001);
        // Komponen dilem: alas, 4 dinding, 1 sekat (tutup tidak) = 6
        $this->assertEqualsWithDelta(6, $geo['komponen'], 0.001);
        $this->assertEqualsWithDelta(self::RAKIT_DASAR, $geo['asm_base_sec'], 0.001);

        $perCm2 = 405_000 / (244 * 122);
        $this->assertEqualsWithDelta(3000 * $perCm2 * 1.15, $geo['material_cost'], 0.01);
        // Engsel ikut harga beli terakhir produknya.
        $this->assertEqualsWithDelta(4_000, $geo['accessory_cost'], 0.001);
    }

    public function test_ukuran_kosong_ditolak(): void
    {
        $geo = app(CustomPriceService::class)->geometry($this->kotak, $this->input(['t' => '']));

        $this->assertFalse($geo['ok']);
        $this->assertNotEmpty($geo['errors']);
    }

    public function test_harga_setup_dibagi_qty_dan_minimal_order_setengah_hari(): void
    {
        $svc = app(CustomPriceService::class);
        $r1  = $svc->calculate($this->kotak, $this->input(), 1);
        $r10 = $svc->calculate($this->kotak, $this->input(), 10);

        $perCm2   = 405_000 / (244 * 122);
        $variabel = 3000 * $perCm2 * 1.15 + 4_000 + ($this->cncDasar() + self::RAKIT_DASAR) * 10;   // Rp10/detik, faktor 1

        $this->assertEqualsWithDelta($variabel + 100_000, $r1['current']['hpp'], 0.01);
        $this->assertEqualsWithDelta($variabel + 10_000, $r10['current']['hpp'], 0.01);

        // Markup 60%, dibulatkan KE ATAS berakhiran 900.
        $harga = $r10['current']['price'];
        $this->assertSame(900.0, fmod($harga, 1000));
        $this->assertGreaterThanOrEqual($r10['current']['hpp'] * 1.6, $harga);
        $this->assertLessThan($r10['current']['hpp'] * 1.6 + 1000, $harga);

        // Kapasitas: 3 slot × 7 jam per divisi. Rakit (672 dtk) lebih lambat dari CNC (±417 dtk),
        // jadi rakit yang menentukan: 75.600 / 672 = 112,5 pcs/hari → ½ hari = 57 pcs.
        $this->assertSame('Assembling', $r10['capacity']['bottleneck']);
        $this->assertSame(57, $r10['min_order']);
        $this->assertTrue($r10['current']['below_min']);
        $this->assertNotEmpty(array_filter($r10['warnings'], fn ($w) => str_contains($w, 'minimal order')));
    }

    public function test_minimal_order_bisa_dimatikan(): void
    {
        $this->kotak->update(['min_order_enabled' => false]);

        $r = app(CustomPriceService::class)->calculate($this->kotak, $this->input(), 1);

        $this->assertNull($r['min_order']);
        $this->assertFalse($r['current']['below_min']);
    }

    public function test_bahan_beda_per_bagian_dan_kecepatan_diisi_sendiri(): void
    {
        $hitam = DB::table('products')->insertGetId([
            'sku' => 'L-4x8-3-H', 'name' => 'Akrilik Lembaran 3 mm Hitam', 'last_cost' => 650_000,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('production_raw_materials')->insert([
            'product_id' => $hitam, 'panjang' => 244, 'lebar' => 122, 'created_at' => now(), 'updated_at' => now(),
        ]);
        CustomPriceMaterial::create(['product_id' => $hitam, 'tebal_mm' => 3, 'cut_speed' => 10]);

        $geo = app(CustomPriceService::class)->geometry($this->kotak, $this->input([
            'bahan' => ['utama' => $this->bahan, 'alas' => $hitam],
        ]));

        $alas = collect($geo['panels'])->firstWhere('bagian', 'Alas');
        $this->assertSame($hitam, $alas['material_id']);

        // Alas (1000 mm) dipotong 10 mm/dtk, sisanya 24 mm/dtk.
        $this->assertEqualsWithDelta(1000 / 10 + 4900 / 24 + 1800 * 3000 / self::LUAS_LEMBAR, $geo['cnc_base_sec'], 0.001);
    }

    public function test_tutup_geser_memakai_rail_sepanjang_p(): void
    {
        $geo = app(CustomPriceService::class)->geometry($this->kotak, $this->input([
            'tutup_tipe' => 'geser', 'sekat_lt' => '0',
        ]));

        $rail = collect($geo['panels'])->firstWhere('bagian', 'Rail tutup geser');
        $this->assertSame(4.0, $rail['qty']);
        $this->assertEqualsWithDelta(30, $rail['p'], 0.001);
        $this->assertEqualsWithDelta(1, $rail['l'], 0.001);
        $this->assertSame([], $geo['accessories']);   // engsel tidak ikut kalau geser
        $this->assertEqualsWithDelta(160 + 4 * 30, $geo['lem_cm'], 0.001);
    }

    public function test_faktor_dari_sampel_berbobot_dan_sampel_dicoret_tidak_ikut(): void
    {
        $c = $this->cncDasar();
        $a = self::RAKIT_DASAR;
        $svc = $this->serviceDenganTimer([
            101 => [$this->cnc => $c * 2 * 10, $this->asm => $a * 1.5 * 10],   // 10 unit, CNC 2×, rakit 1,5×
            102 => [$this->cnc => $c * 1 * 10, $this->asm => $a * 1.0 * 10],   // 10 unit, pas
            103 => [$this->cnc => $c * 9 * 10, $this->asm => $a * 9.0 * 10],   // ngawur, dicoret
        ]);

        foreach ([101, 102, 103] as $op) {
            CustomPriceSample::create([
                'category_id' => $this->kotak->id, 'production_order_id' => $op, 'units' => 10,
                'input' => $this->input(), 'excluded' => $op === 103, 'exclude_reason' => $op === 103 ? 'timer lupa ditutup' : null,
            ]);
        }

        $f = $svc->factors($this->kotak);

        $this->assertEqualsWithDelta(1.5, $f['cnc']['data'], 0.0001);
        $this->assertEqualsWithDelta(1.25, $f['assembly']['data'], 0.0001);
        $this->assertSame(2, $f['cnc']['n']);
        $this->assertSame('data', $f['cnc']['source']);

        // Kunci manual menang atas data.
        $this->kotak->update(['cnc_factor_manual' => 1.1]);
        $f = $svc->factors($this->kotak->fresh());
        $this->assertEqualsWithDelta(1.1, $f['cnc']['effective'], 0.0001);
        $this->assertSame('manual', $f['cnc']['source']);
        $this->assertEqualsWithDelta(1.25, $f['assembly']['effective'], 0.0001);
    }

    public function test_halaman_hitung_faktor_dan_pengaturan_terbuka(): void
    {
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);

        $this->actingAs($user)->get(route('analisa.harga-custom.index'))
            ->assertOk()->assertSee('Hitung harga');

        $this->actingAs($user)->get(route('analisa.harga-custom.index', $this->input(['qty' => '10', 'nama' => 'Kotak Amal'])))
            ->assertOk()
            ->assertSee('Teks siap kirim')
            ->assertSee('Kotak Amal 30 x 20 x 15 cm')
            ->assertSee('Minimal order');

        $this->actingAs($user)->get(route('analisa.harga-custom.faktor'))
            ->assertOk()->assertSee('Tambah sampel');

        $this->actingAs($user)->get(route('analisa.harga-custom.pengaturan'))
            ->assertOk()->assertSee('Akrilik Lembaran 2 mm Bening');
    }

    public function test_simpan_pengaturan_dan_parameter(): void
    {
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);

        $this->actingAs($user)->post(route('analisa.harga-custom.pengaturan.save'), [
            'kategori'               => 'kotak',
            'setup_cost'             => '150.000',
            'markup_percent'         => '75',
            'waste_percent'          => '20',
            'cnc_department_id'      => $this->cnc,
            'assembly_department_id' => $this->asm,
            'params'                 => ['harga_grendel' => '12.500', 'rakit_detik_per_komponen' => ''],
        ])->assertRedirect();

        $k = $this->kotak->fresh();
        $this->assertEqualsWithDelta(150_000, $k->setup_cost, 0.001);
        $this->assertEqualsWithDelta(75, $k->markup_percent, 0.001);
        $this->assertFalse($k->min_order_enabled);   // checkbox tidak dikirim = mati

        $params = app(CustomPriceService::class)->params($k);
        $this->assertEqualsWithDelta(12_500, $params['harga_grendel'], 0.001);
        $this->assertEqualsWithDelta(15, $params['rakit_detik_per_komponen'], 0.001);   // kosong = bawaan
    }

    // ── Frame Mahar (25 Nov 2026) ────────────────────────────────────────────────

    private function mahar(): CustomPriceCategory
    {
        $m = CustomPriceCategory::where('code', 'mahar')->firstOrFail();
        $m->update(['cnc_department_id' => $this->cnc, 'assembly_department_id' => $this->asm]);

        return $m->fresh();
    }

    public function test_kategori_mahar_setting_50rb_tanpa_minimal_order(): void
    {
        $m = $this->mahar();

        $this->assertEqualsWithDelta(50_000, $m->setup_cost, 0.001);
        $this->assertEqualsWithDelta(60, $m->markup_percent, 0.001);
        $this->assertEqualsWithDelta(15, $m->waste_percent, 0.001);
        $this->assertFalse($m->min_order_enabled);
    }

    public function test_geometri_mahar_40x30x6_body_dan_tutup_beda_bahan(): void
    {
        $putih = DB::table('products')->insertGetId([
            'sku' => 'L-4x8-2-PS', 'name' => 'Akrilik Lembaran 2 mm Putih Susu', 'last_cost' => 400_000,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('production_raw_materials')->insert([
            'product_id' => $putih, 'panjang' => 244, 'lebar' => 122, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $geo = app(CustomPriceService::class)->geometry($this->mahar(), [
            'p' => '40', 'l' => '30', 't' => '6',
            'bahan' => ['utama' => $putih, 'tutup' => $this->bahan],
        ]);

        $this->assertTrue($geo['ok'], implode(' ', $geo['errors'] ?? []));
        // bawah 1200 + samping 480 + depan-belakang 360 + sliding 4×48 + tutup 1200
        $this->assertEqualsWithDelta(3432, $geo['area_total'], 0.001);
        // keliling bawah 140 + 4 rusuk 24 + 4 sliding 160
        $this->assertEqualsWithDelta(324, $geo['lem_cm'], 0.001);
        $this->assertEqualsWithDelta(9, $geo['komponen'], 0.001);
        // keliling potong 140 + 184 + 144 + 329,6 + 140 = 937,6 cm
        $this->assertEqualsWithDelta(9376, $geo['cut_mm'], 0.001);
        $this->assertEqualsWithDelta(9376 / 24 + 1800 * 3432 / self::LUAS_LEMBAR, $geo['cnc_base_sec'], 0.001);
        $this->assertEqualsWithDelta(9 * 15 + 324 * 2.2, $geo['asm_base_sec'], 0.001);

        $tutup = collect($geo['panels'])->firstWhere('bagian', 'Tutup');
        $sliding = collect($geo['panels'])->firstWhere('bagian', 'Sliding');
        $this->assertSame($this->bahan, $tutup['material_id']);
        $this->assertSame($putih, $sliding['material_id']);   // sliding ikut body

        $bening = 405_000 / self::LUAS_LEMBAR;
        $psCm2  = 400_000 / self::LUAS_LEMBAR;
        $this->assertEqualsWithDelta((2232 * $psCm2 + 1200 * $bening) * 1.15, $geo['material_cost'], 0.01);
        $this->assertSame(['AM-40x30x6', 'AM-30x40x6'], $geo['ready_skus']);
        // Volumetrik (40+6)(30+5)(6+5) ÷ 5000
        $this->assertEqualsWithDelta(46 * 35 * 11 / 5000, $geo['volumetric_kg'], 0.0001);
    }

    public function test_packing_kayu_rumus_sheet_pemilik(): void
    {
        $svc    = app(CustomPriceService::class);
        $params = $svc->params($this->mahar());

        // Satu peti per pcs (maks isi 1, rumus sheet): peti 32 × 44 × 8,
        // atas-bawah 2816 cm², samping 1216 cm² (sama dengan sheet: Rp29.206)
        $kayu = $svc->packingKayu(['p' => 40, 'l' => 30, 't' => 6], ['kayu_isi_per_peti' => 1] + $params);
        $this->assertEqualsWithDelta(2816, $kayu['luas_ab'], 0.001);
        $this->assertEqualsWithDelta(1216, $kayu['luas_samping'], 0.001);
        $this->assertEqualsWithDelta(2816 * 4.464 + 1216 * 5.456 + 10_000, $kayu['total'], 0.01);

        // Mahar kini satu peti per pesanan, tiap ukuran + 6 cm (pemilik, 2 Des 2026).
        $this->assertSame(0.0, (float) $params['kayu_isi_per_peti']);
        $this->assertSame(6.0, (float) $params['kayu_tambah_isi']);
        $dua = $svc->packingKayu(['p' => 40, 'l' => 30, 't' => 6], $params, 2);
        $this->assertSame(1, $dua['jumlah_peti']);
        $this->assertEqualsWithDelta($dua['peti_total'] / 2, $dua['total'], 0.01);

        $input = ['p' => '40', 'l' => '30', 't' => '6', 'bahan' => ['utama' => $this->bahan]];
        $instan = $svc->calculate($this->mahar(), $input, 2, 0, 'instant');
        $peti   = $svc->calculate($this->mahar(), $input, 2, 0, 'kayu');
        $this->assertEqualsWithDelta($dua['total'], $peti['current']['hpp'] - $instan['current']['hpp'], 0.01);
    }

    public function test_teks_siap_kirim_bahan_cukup_warna_dan_tebal(): void
    {
        $svc = app(CustomPriceService::class);
        $this->assertSame('bening 3 mm', $svc->bahanSingkat('Akrilik Lembaran 122x244 3 mm Transparan / Bening'));
        $this->assertSame('bening 5 mm', $svc->bahanSingkat('Akrilik Lembaran 92x183 5 mm Transparan Bening'));
        $this->assertSame('putih susu 2 mm', $svc->bahanSingkat('Akrilik Lembaran 122x244 2 mm Putih Susu'));
        $this->assertSame('Kayu', $svc->bahanSingkat('Kayu'));   // tanpa tebal: nama apa adanya
    }

    public function test_tab_custom_crm_isian_dan_hitung_cepat(): void
    {
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $this->mahar();
        $to = CustomPriceCategory::where('code', 'tempat_obat')->firstOrFail();
        $to->update(['cnc_department_id' => $this->cnc, 'assembly_department_id' => $this->asm]);

        // Isian ringkas: field resep + jumlah, tanpa tombol "Jadikan bawaan".
        // Dibuka langsung sebagai halaman (bukan fetch) → diantar ke Inbox, bukan potongan HTML polos.
        $this->actingAs($user)->get(route('crm.inbox.harga-custom.form', ['kategori' => 'tempat_obat']))
            ->assertRedirect(route('crm.inbox.index'));

        $this->actingAs($user)->get(route('crm.inbox.harga-custom.form', ['kategori' => 'tempat_obat']), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertSee('Varian')
            ->assertSee('name="qty"', false)
            ->assertDontSee('Jadikan bawaan');

        // Dibuka dari draft chat: ukuran, jumlah, dan packing kembali terisi.
        $this->actingAs($user)->get(route('crm.inbox.harga-custom.form', [
            'kategori' => 'mahar', 'p' => '40', 'l' => '30', 't' => '6', 'qty' => '3', 'packing' => 'kayu',
        ]), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertSee('name="p" value="40"', false)
            ->assertSee('name="qty" value="3"', false)
            ->assertSee('value="kayu" selected', false);

        // Hitung satu ukuran → harga, kanal, teks siap kirim, tautan rincian Analisa.
        $j = $this->actingAs($user)->getJson(route('crm.inbox.harga-custom.hitung', [
            'kategori' => 'mahar', 'p' => '40', 'l' => '30', 't' => '6',
            'bahan' => ['utama' => $this->bahan], 'qty' => '2', 'packing' => 'instant',
        ]))->assertOk()->json();
        $this->assertTrue($j['ok']);
        $this->assertFalse($j['multi']);
        $this->assertSame(2, $j['qty']);
        $this->assertGreaterThan(0, $j['price']);
        $this->assertStringContainsString('40 x 30 x 6 cm', $j['teks']);
        $this->assertStringContainsString('/erp/analisa/harga-custom', $j['rincian']);

        // Ukuran kosong → pesan galat, bukan 500.
        $this->actingAs($user)->getJson(route('crm.inbox.harga-custom.hitung', ['kategori' => 'mahar']))
            ->assertOk()->assertJson(['ok' => false]);

        // Banyak ukuran (Tutup Seserahan).
        $ts = CustomPriceCategory::where('code', 'tutup_seserahan')->firstOrFail();
        $ts->update(['cnc_department_id' => $this->cnc, 'assembly_department_id' => $this->asm]);
        $m = $this->actingAs($user)->getJson(route('crm.inbox.harga-custom.hitung', [
            'kategori' => 'tutup_seserahan', 'bahan' => ['utama' => $this->bahan],
            'baris'    => [['p' => '30', 'l' => '20', 't' => '15', 'qty' => '1'], ['p' => '40', 'l' => '30', 't' => '20', 'qty' => '2']],
        ]))->assertOk()->json();
        $this->assertTrue($m['multi']);
        $this->assertSame(3, $m['qty']);
        $this->assertCount(2, $m['baris']);
        $this->assertStringContainsString('Total 3 pcs', $m['teks']);
    }

    public function test_pembulatan_berakhiran_900(): void
    {
        $svc = app(CustomPriceService::class);

        $this->assertSame(103_900.0, $svc->roundPrice(103_080));
        $this->assertSame(103_900.0, $svc->roundPrice(103_900));
        $this->assertSame(104_900.0, $svc->roundPrice(103_900.5));
        $this->assertSame(900.0, $svc->roundPrice(120));
    }

    public function test_harga_mp_untung_sama_dan_potongan_tambahan_custom(): void
    {
        $svc = app(CustomPriceService::class);
        $m   = $this->mahar();
        $r   = $svc->calculate($m, ['p' => '40', 'l' => '30', 't' => '6', 'bahan' => ['utama' => $this->bahan]], 10);

        $fees = $svc->channelFees($svc->params($m));
        $this->assertEqualsWithDelta(3, $fees['shopee']['extra'], 0.001);
        $this->assertEqualsWithDelta(3, $fees['tiktok_tokopedia']['extra'], 0.001);
        $this->assertEqualsWithDelta(0, $fees['lazada']['extra'], 0.001);

        $dasar = $r['current']['hpp'] * 1.6;
        foreach ($r['current']['channels'] as $key => $ch) {
            $f = $fees[$key];
            $this->assertSame($svc->roundPrice(($dasar + $f['fixed']) / (1 - $f['percent'] / 100)), $ch['price'], $key);
            // Untung bersih di MP tidak kurang dari untung Non-MP sebelum pembulatan.
            $this->assertGreaterThanOrEqual($dasar - $r['current']['hpp'] - 0.01, $ch['profit'], $key);
        }

        // Pesanan lebih banyak = biaya setting per pcs lebih kecil = lebih murah.
        $t = collect($r['tiers'])->keyBy('qty');
        $this->assertGreaterThan($t[10]['price'], $t[1]['price']);
        $this->assertGreaterThanOrEqual($t[20]['price'], $t[10]['price']);
    }

    public function test_harga_grosir_terkunci_per_kelompok_dan_untung_pesanan(): void
    {
        $svc   = app(CustomPriceService::class);
        $m     = $this->mahar();
        $input = ['p' => '40', 'l' => '30', 't' => '6', 'bahan' => ['utama' => $this->bahan]];
        $harga = fn (int $q) => $svc->calculate($m, $input, $q)['current']['price'];

        $r4 = $svc->calculate($m, $input, 4);
        $g  = $r4['grosir'];
        $this->assertSame(['1 pcs', '2–5 pcs', '6 pcs ke atas'], array_column($g['groups'], 'label'));
        $this->assertSame([$harga(1), $harga(2), $harga(6)], array_column($g['groups'], 'price'));
        $this->assertSame('2–5 pcs', $g['berlaku']);

        // Pesanan 4 pcs dibayar harga kelompok 2–5 (dihitung pada 2 pcs), HPP pada 4 pcs.
        $non = $g['pesanan']['nonmp'];
        $this->assertSame($harga(2), $non['price']);
        $this->assertEqualsWithDelta(($harga(2) - $r4['current']['hpp']) * 4, $non['untung'], 0.01);

        // 10 dan 50 pcs: harga grosir sama.
        $g10 = $svc->calculate($m, $input, 10)['grosir'];
        $g50 = $svc->calculate($m, $input, 50)['grosir'];
        $this->assertSame('6 pcs ke atas', $g10['berlaku']);
        $this->assertSame($harga(6), $g10['pesanan']['nonmp']['price']);
        $this->assertSame($g10['pesanan']['nonmp']['price'], $g50['pesanan']['nonmp']['price']);
        $this->assertSame($g10['pesanan']['shopee']['price'], $g50['pesanan']['shopee']['price']);
    }

    public function test_geometri_tempat_obat_19x8x6(): void
    {
        $to = CustomPriceCategory::where('code', 'tempat_obat')->firstOrFail();
        $to->update(['cnc_department_id' => $this->cnc, 'assembly_department_id' => $this->asm]);

        $geo = app(CustomPriceService::class)->geometry($to->fresh(), [
            'p' => '19', 'l' => '8', 't' => '6', 'bahan' => ['utama' => $this->bahan],
        ]);

        $this->assertTrue($geo['ok'], implode(' ', $geo['errors'] ?? []));
        // bawah 19,5×8 + samping 2×19,5×6 + depan-belakang 2×8×6 + kantong 8×4,2
        $this->assertEqualsWithDelta(156 + 234 + 96 + 33.6, $geo['area_total'], 0.001);
        // keliling bawah 55 + 4 rusuk 24 + 2 sisi kantong 8,4
        $this->assertEqualsWithDelta(87.4, $geo['lem_cm'], 0.001);
        $this->assertEqualsWithDelta(6, $geo['komponen'], 0.001);
        // ±4,7 menit — timer nyata Tempat Obat ready 4,9 menit/pcs
        $this->assertEqualsWithDelta(6 * 15 + 87.4 * 2.2, $geo['asm_base_sec'], 0.001);
        $this->assertEqualsWithDelta(2374, $geo['cut_mm'], 0.001);
        $this->assertSame(['TO-8-M2-2'], $geo['ready_skus']);

        $geo2 = app(CustomPriceService::class)->geometry($to->fresh(), [
            'p' => '8', 'l' => '19', 't' => '6', 'bahan' => ['utama' => $this->bahan],
        ]);
        $this->assertSame(['TO-8-M2-2'], $geo2['ready_skus']);
    }

    public function test_tempat_obat_tanpa_kantong(): void
    {
        $to = CustomPriceCategory::where('code', 'tempat_obat')->firstOrFail();
        $to->update(['cnc_department_id' => $this->cnc, 'assembly_department_id' => $this->asm]);

        $geo = app(CustomPriceService::class)->geometry($to->fresh(), [
            'p' => '19', 'l' => '8', 't' => '6', 'kantong' => '0', 'bahan' => ['utama' => $this->bahan],
        ]);

        $this->assertTrue($geo['ok'], implode(' ', $geo['errors'] ?? []));
        // bawah 19×8 + samping 2×19×6 + depan-belakang 2×8×6, tanpa kantong & tanpa +0,5
        $this->assertEqualsWithDelta(152 + 228 + 96, $geo['area_total'], 0.001);
        // keliling bawah 2(19+8) + 4 rusuk 24
        $this->assertEqualsWithDelta(78, $geo['lem_cm'], 0.001);
        $this->assertEqualsWithDelta(5, $geo['komponen'], 0.001);
        $this->assertSame([], $geo['ready_skus']);
    }

    public function test_tempat_obat_peti_kayu_mengikuti_jumlah_pesanan(): void
    {
        $svc    = app(CustomPriceService::class);
        $params = $svc->params(CustomPriceCategory::where('code', 'tempat_obat')->firstOrFail());
        $this->assertSame(0.0, (float) $params['kayu_isi_per_peti']);   // seluruh pesanan satu peti
        $o = ['p' => 19.5, 'l' => 6, 't' => 7];

        // 30 pcs: tata 5 di lebar × 2 di panjang × tumpuk 3 = 30×39×21, +10 → 40×49×31
        $kayu = $svc->packingKayu($o, $params, 30);
        $this->assertSame(['lebar' => 5, 'panjang' => 2, 'tumpuk' => 3], $kayu['susunan']);
        $this->assertSame(1, $kayu['jumlah_peti']);
        $this->assertEqualsWithDelta(40, $kayu['pendek'], 0.001);
        $this->assertEqualsWithDelta(49, $kayu['panjang'], 0.001);
        $this->assertEqualsWithDelta(31, $kayu['tebal'], 0.001);
        $peti = 3920 * 4.464 + 5518 * 5.456 + 10_000;
        $this->assertEqualsWithDelta($peti, $kayu['peti_total'], 0.01);
        $this->assertEqualsWithDelta($peti / 30, $kayu['total'], 0.01);

        // Makin banyak pesanan, peti per pcs makin murah; 1 pcs = satu peti penuh.
        $satu  = $svc->packingKayu($o, $params, 1);
        $limaP = $svc->packingKayu($o, $params, 50);
        $this->assertSame(1, $satu['isi']);
        $this->assertEqualsWithDelta($satu['peti_total'], $satu['total'], 0.01);
        $this->assertSame(50, $limaP['isi']);
        $this->assertLessThan($kayu['total'], $limaP['total']);

        // Batas isi 30: 50 pcs dibagi rata 2 peti × 25.
        $dua = $svc->packingKayu($o, ['kayu_isi_per_peti' => 30] + $params, 50);
        $this->assertSame(2, $dua['jumlah_peti']);
        $this->assertSame(25, $dua['isi']);
        $this->assertEqualsWithDelta($dua['peti_total'] * 2 / 50, $dua['total'], 0.01);
    }

    public function test_grosir_tempat_obat_di_bawah_50_tetap_harga_normal(): void
    {
        $svc = app(CustomPriceService::class);
        $to  = CustomPriceCategory::where('code', 'tempat_obat')->firstOrFail();
        $to->update(['cnc_department_id' => $this->cnc, 'assembly_department_id' => $this->asm]);
        $to  = $to->fresh();
        $input = ['p' => '19', 'l' => '8', 't' => '6', 'bahan' => ['utama' => $this->bahan]];
        $harga = fn (int $q) => $svc->calculate($to, $input, $q)['current']['price'];

        $g = $svc->calculate($to, $input, 10)['grosir'];
        $this->assertSame(['1–99 pcs', '100 pcs ke atas'], array_column($g['groups'], 'label'));
        $this->assertSame([$harga(50), $harga(100)], array_column($g['groups'], 'price'));
        $this->assertSame('1–99 pcs', $g['berlaku']);
        $this->assertSame($harga(50), $g['pesanan']['nonmp']['price']);   // 10 pcs bayar harga normal

        $this->assertSame('100 pcs ke atas', $svc->calculate($to, $input, 250)['grosir']['berlaku']);
    }

    public function test_cek_silang_produk_ready_ukuran_sama(): void
    {
        DB::table('products')->insert([
            'sku' => 'AM-40x30x6', 'name' => 'Frame Mahar Akrilik 40x30x6 Instant', 'base_price' => 94_900,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $r = app(CustomPriceService::class)->calculate($this->mahar(), [
            'p' => '30', 'l' => '40', 't' => '6', 'bahan' => ['utama' => $this->bahan],
        ], 1);

        $this->assertSame('AM-40x30x6', $r['ready']['sku']);
        $this->assertEqualsWithDelta(94_900, $r['ready']['base_price'], 0.001);
    }

    public function test_bahan_dan_varian_bawaan_terisi_saat_dibuka_lagi(): void
    {
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $to   = CustomPriceCategory::where('code', 'tempat_obat')->firstOrFail();

        foreach ([['bahan.utama', (string) $this->bahan], ['kantong', '0']] as [$field, $value]) {
            $this->actingAs($user)->postJson(route('analisa.harga-custom.pengaturan.isian'), [
                'kategori' => 'tempat_obat', 'field' => $field, 'value' => $value,
            ])->assertOk();
        }
        $this->actingAs($user)->postJson(route('analisa.harga-custom.pengaturan.isian'), [
            'kategori' => 'tempat_obat', 'field' => 'p', 'value' => '1',
        ])->assertStatus(422);   // hanya bahan & varian

        $this->assertSame(['bahan.utama' => (string) $this->bahan, 'kantong' => '0'], $to->fresh()->params['form_default']);

        // Dibuka lagi tanpa isian: bahan & varian langsung terpilih.
        $html = $this->actingAs($user)->get(route('analisa.harga-custom.index', ['kategori' => 'tempat_obat']))
            ->assertOk()->getContent();
        // Pemilih bahan berpencarian: nilai terpilih jadi argumen ke-2 pilihBahan(opsi, nilai, kosong).
        $this->assertMatchesRegularExpression("/pilihBahan\(.*?, '" . $this->bahan . "', null\)/s", $html);
        $this->assertMatchesRegularExpression('/value="0"\s+selected/', $html);

        // Simpan Pengaturan kategori tidak menghapus bawaan isian.
        $this->actingAs($user)->post(route('analisa.harga-custom.pengaturan.save'), [
            'kategori' => 'tempat_obat', 'setup_cost' => '50.000', 'markup_percent' => '60', 'waste_percent' => '15',
        ])->assertRedirect();
        $this->assertSame('0', $to->fresh()->params['form_default']['kantong']);
    }

    public function test_geometri_tutup_seserahan_saja_dan_pakai_alas(): void
    {
        $ts = CustomPriceCategory::where('code', 'tutup_seserahan')->firstOrFail();
        $ts->update(['cnc_department_id' => $this->cnc, 'assembly_department_id' => $this->asm]);
        $svc = app(CustomPriceService::class);

        $saja = $svc->geometry($ts->fresh(), ['p' => '30', 'l' => '20', 't' => '15', 'bahan' => ['utama' => $this->bahan]]);
        $this->assertTrue($saja['ok'], implode(' ', $saja['errors'] ?? []));
        // atas 30×20 + samping 2×30×15 + depan-belakang 2×20×15
        $this->assertEqualsWithDelta(600 + 900 + 600, $saja['area_total'], 0.001);
        $this->assertEqualsWithDelta(2 * 50 + 4 * 15, $saja['lem_cm'], 0.001);
        $this->assertEqualsWithDelta(5, $saja['komponen'], 0.001);

        $alas = $svc->geometry($ts->fresh(), ['p' => '30', 'l' => '20', 't' => '15', 'alas' => '1', 'bahan' => ['utama' => $this->bahan]]);
        // + alas 30×20 + 2×30×5 + 2×20×5 (tinggi alas 5 cm)
        $this->assertEqualsWithDelta(2100 + 600 + 300 + 200, $alas['area_total'], 0.001);
        $this->assertEqualsWithDelta(160 + 2 * 50 + 4 * 5, $alas['lem_cm'], 0.001);
        $this->assertEqualsWithDelta(10, $alas['komponen'], 0.001);
        $this->assertEqualsWithDelta(20, $alas['outer']['t'], 0.001);
    }

    public function test_tutup_seserahan_banyak_ukuran_setting_per_ukuran(): void
    {
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $ts   = CustomPriceCategory::where('code', 'tutup_seserahan')->firstOrFail();
        $ts->update(['cnc_department_id' => $this->cnc, 'assembly_department_id' => $this->asm]);
        $svc  = app(CustomPriceService::class);

        $baris = [
            ['p' => '30', 'l' => '20', 't' => '15', 'qty' => '1'],
            ['p' => '40', 'l' => '30', 't' => '20', 'qty' => '2'],
            ['p' => '', 'l' => '', 't' => '', 'qty' => '1'],   // baris kosong diabaikan
        ];
        $m = $svc->calculateRows($ts->fresh(), ['bahan' => ['utama' => $this->bahan]], $baris);

        $this->assertTrue($m['ok'], implode(' ', $m['errors']));
        $this->assertCount(2, $m['rows']);
        $this->assertSame(3, $m['total_qty']);
        // Setting per ukuran: baris 1 pcs kena Rp50rb penuh, baris 2 pcs Rp25rb/pcs.
        $this->assertEqualsWithDelta(50_000, $m['rows'][0]['result']['current']['setup_per_unit'], 0.01);
        $this->assertEqualsWithDelta(25_000, $m['rows'][1]['result']['current']['setup_per_unit'], 0.01);

        // Pakai alas: + tambahan setting alas (bawaan Rp20rb) per ukuran.
        $ma = $svc->calculateRows($ts->fresh(), ['alas' => '1', 'bahan' => ['utama' => $this->bahan]], $baris);
        $this->assertEqualsWithDelta(70_000, $ma['rows'][0]['result']['current']['setup_per_unit'], 0.01);
        $this->assertEqualsWithDelta(35_000, $ma['rows'][1]['result']['current']['setup_per_unit'], 0.01);
        $this->assertEqualsWithDelta(
            $m['rows'][0]['result']['current']['total'] + $m['rows'][1]['result']['current']['total'],
            $m['total'], 0.01,
        );
        $this->assertStringContainsString('30 x 20 x 15 cm', $m['text']);
        $this->assertStringContainsString('x 2 pcs', $m['text']);
        $this->assertStringContainsString('Total 3 pcs', $m['text']);

        // Halaman: ringkasan banyak ukuran, tanpa kartu grosir.
        $this->actingAs($user)->get(route('analisa.harga-custom.index', [
            'kategori' => 'tutup_seserahan', 'alas' => '1',
            'bahan'    => ['utama' => $this->bahan], 'baris' => $baris, 'rincian' => 1,
        ]))
            ->assertOk()
            ->assertSee('Total pesanan 3 pcs')
            ->assertSee('Tambah ukuran')
            ->assertSee('40 x 30 x 20 cm + alas')
            ->assertSee('per ukuran')
            ->assertSee('param[setting_alas]', false)
            ->assertDontSee('Harga Grosir');

        // Dibuka tanpa isian: satu baris kosong, belum ada hasil.
        $this->actingAs($user)->get(route('analisa.harga-custom.index', ['kategori' => 'tutup_seserahan']))
            ->assertOk()
            ->assertSee('Tambah ukuran')
            ->assertDontSee('Total pesanan');

        // Faktor Waktu (form sampel satu ukuran) & Pengaturan tetap terbuka.
        $this->actingAs($user)->get(route('analisa.harga-custom.faktor', ['kategori' => 'tutup_seserahan']))
            ->assertOk()->assertDontSee('Tambah ukuran');
        $this->actingAs($user)->get(route('analisa.harga-custom.pengaturan', ['kategori' => 'tutup_seserahan']))
            ->assertOk()->assertSee('Tinggi alas');

        // Tambahan setting alas diubah dari rincian → tersimpan di parameter kategori.
        $this->actingAs($user)->post(route('analisa.harga-custom.pengaturan.harga'), [
            'kategori' => 'tutup_seserahan', 'setup_cost' => '50.000', 'markup_percent' => '60',
            'param'    => ['setting_alas' => '15.000', 'bukan_param' => '9'],
        ])->assertRedirect();
        $params = $ts->fresh()->params;
        $this->assertEqualsWithDelta(15_000, $params['setting_alas'], 0.001);
        $this->assertArrayNotHasKey('bukan_param', $params);
    }

    public function test_halaman_hitung_mahar(): void
    {
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $this->mahar();

        $this->actingAs($user)->get(route('analisa.harga-custom.index', [
            'kategori' => 'mahar', 'p' => '40', 'l' => '30', 't' => '6',
            'bahan' => ['utama' => $this->bahan], 'qty' => '5', 'packing' => 'kayu',
        ]))
            ->assertOk()
            ->assertSee('Frame Mahar')
            ->assertSee('Harga Non-MP')
            ->assertSee('Packing kayu')
            ->assertSee('Shopee')
            ->assertSee('tersimpan jadi bawaan Frame Mahar')
            ->assertSee('form-simpan-bawaan');

        // Kolom kuning (format Indonesia) langsung tersimpan jadi bawaan kategori.
        $this->actingAs($user)->post(route('analisa.harga-custom.pengaturan.harga'), [
            'kategori' => 'mahar', 'setup_cost' => '30.000', 'markup_percent' => '45,50',
        ])->assertRedirect();
        $m = $this->mahar();
        $this->assertEqualsWithDelta(30_000, $m->setup_cost, 0.001);
        $this->assertEqualsWithDelta(45.5, $m->markup_percent, 0.001);

        // Dibuka lagi tanpa isian setting/markup: tetap memakai angka yang disimpan.
        $this->actingAs($user)->get(route('analisa.harga-custom.index', [
            'kategori' => 'mahar', 'p' => '40', 'l' => '30', 't' => '6',
            'bahan' => ['utama' => $this->bahan], 'qty' => '2',
        ]))
            ->assertOk()
            ->assertSee('Rp15.000');   // 30.000 ÷ 2 pcs
    }

    // ── Bantuan ──────────────────────────────────────────────────────────────────

    /** Service dengan waktu timer palsu per OP, supaya tes faktor tidak perlu membangun OP lengkap. */
    private function serviceDenganTimer(array $secByOrder): CustomPriceService
    {
        return new class(app(ProductionQuotaService::class), app(MaterialRecipeService::class), app(ChannelPricingService::class), app(ProductHppService::class), $secByOrder) extends CustomPriceService {
            public function __construct($q, $m, $c, $h, private array $secByOrder)
            {
                parent::__construct($q, $m, $c, $h);
            }

            public function measuredSeconds(array $orderIds): array
            {
                $out = [];
                foreach ($orderIds as $id) {
                    $out[$id] = [
                        'order_number' => 'OP-' . $id, 'product_name' => null, 'production_date' => null,
                        'sec' => $this->secByOrder[$id] ?? [], 'unfinished' => false,
                    ];
                }

                return $out;
            }
        };
    }

    private function stubKuota(): void
    {
        $slots = [];
        foreach ([$this->cnc, $this->asm] as $dept) {
            for ($i = 0; $i < 3; $i++) {
                $slots[] = ['department_id' => $dept, 'hours_per_day' => self::JAM_PER_SLOT, 'working_days' => 24];
            }
        }

        $this->app->instance(ProductionQuotaService::class, new class($slots) extends ProductionQuotaService {
            public function __construct(private array $stubSlots)
            {
            }

            public function build(array $filters = []): array
            {
                return [
                    'slots' => $this->stubSlots,
                    'cost'  => [
                        'rate_per_slot_hour'      => CustomPriceServiceTest::TARIF,
                        'packing_per_transaction' => 0.0,
                    ],
                ];
            }
        });
    }

    public function test_frame_poster_dua_lembar_pen_dari_sku_tanpa_rakit(): void
    {
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        DB::table('products')->insert(['sku' => 'PEN-16x30', 'name' => 'Pen Iklan 16x30 stainless', 'last_cost' => 2_000, 'created_at' => now(), 'updated_at' => now()]);
        $fp = CustomPriceCategory::where('code', 'frame_poster')->firstOrFail();
        $fp->update(['cnc_department_id' => $this->cnc, 'assembly_department_id' => $this->asm]);
        $svc = app(CustomPriceService::class);

        $geo = $svc->geometry($fp->fresh(), ['p' => '60', 'l' => '90', 'pen' => '6', 'bahan' => ['utama' => $this->bahan]]);
        $this->assertTrue($geo['ok'], implode(' ', $geo['errors'] ?? []));
        $this->assertEqualsWithDelta(2 * 60 * 90, $geo['area_total'], 0.001);
        $this->assertEqualsWithDelta(0, $geo['asm_base_sec'], 0.001);
        $this->assertEqualsWithDelta(6 * 2_000, $geo['accessory_cost'], 0.001);
        $this->assertSame('60 x 90 cm, 6 pen', $geo['description']);

        // Jumlah pen kosong → 4 (sama dengan ready).
        $empat = $svc->geometry($fp->fresh(), ['p' => '30', 'l' => '42', 'bahan' => ['utama' => $this->bahan]]);
        $this->assertEqualsWithDelta(4 * 2_000, $empat['accessory_cost'], 0.001);

        // Lapis beda bahan (2+3 mm): lapis 2 dihitung dengan bahannya sendiri.
        $tiga = DB::table('products')->insertGetId(['sku' => 'L-4x8-3-T', 'name' => 'Akrilik Lembaran 3 mm Bening', 'last_cost' => 600_000, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('production_raw_materials')->insert(['product_id' => $tiga, 'panjang' => 244, 'lebar' => 122, 'created_at' => now(), 'updated_at' => now()]);
        $campur = $svc->geometry($fp->fresh(), ['p' => '60', 'l' => '90', 'pen' => '6', 'bahan' => ['utama' => $this->bahan, 'kedua' => $tiga]]);
        $this->assertSame([$this->bahan, $tiga], array_column($campur['panels'], 'material_id'));
        $this->assertGreaterThan($geo['material_cost'], $campur['material_cost']);

        $this->actingAs($user)->get(route('analisa.harga-custom.index', ['kategori' => 'frame_poster', 'p' => '60', 'l' => '90', 'pen' => '6', 'bahan' => ['utama' => $this->bahan]]))
            ->assertOk()->assertSee('Jumlah pen')->assertSee('60 x 90 cm, 6 pen');
        $this->actingAs($user)->getJson(route('crm.inbox.harga-custom.hitung', ['kategori' => 'frame_poster', 'p' => '60', 'l' => '90', 'pen' => '6', 'bahan' => ['utama' => $this->bahan]]))
            ->assertOk()->assertJson(['ok' => true]);
    }

    public function test_nama_meja_bentangan_dan_waktu_tekuk(): void
    {
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $nm = CustomPriceCategory::where('code', 'nama_meja')->firstOrFail();
        $nm->update(['cnc_department_id' => $this->cnc, 'assembly_department_id' => $this->asm]);
        $svc = app(CustomPriceService::class);

        // 1 sisi (L): bentangan 4,7 + 7 + 4,7 (kaki ⅔T), 2 tekukan sepanjang 25 cm.
        $l = $svc->geometry($nm->fresh(), ['p' => '25', 't' => '7', 'sisi' => '1', 'bahan' => ['utama' => $this->bahan]]);
        $this->assertTrue($l['ok'], implode(' ', $l['errors'] ?? []));
        $this->assertEqualsWithDelta(25 * (7 + 2 * 7 * 0.667), $l['area_total'], 0.001);
        $this->assertEqualsWithDelta(2 * 13.5 + 50 * 1.35, $l['asm_base_sec'], 0.001);
        $this->assertSame('7 x 25 cm 1 sisi', $l['description']);

        // 2 sisi (V): bentangan 3,5 + 7 + 7 + 3,5 = 21 cm, 3 tekukan. Tinggi kosong = 7.
        $v = $svc->geometry($nm->fresh(), ['p' => '25', 'sisi' => '2', 'bahan' => ['utama' => $this->bahan]]);
        $this->assertEqualsWithDelta(25 * 21, $v['area_total'], 0.001);
        $this->assertEqualsWithDelta(3 * 13.5 + 75 * 1.35, $v['asm_base_sec'], 0.001);

        // Faktor tebal: 2 mm = 1, 3 mm = 2,9 (Dudukan Tab Alan), 2,5 mm bertahap, 5 mm diteruskan.
        $this->assertEqualsWithDelta(1.0, $svc->faktorTebalTekuk(2, 2.9), 0.001);
        $this->assertEqualsWithDelta(1.95, $svc->faktorTebalTekuk(2.5, 2.9), 0.001);
        $this->assertEqualsWithDelta(2.9, $svc->faktorTebalTekuk(3, 2.9), 0.001);
        $this->assertEqualsWithDelta(6.7, $svc->faktorTebalTekuk(5, 2.9), 0.001);
        $this->assertEqualsWithDelta(1.0, $svc->faktorTebalTekuk(null, 2.9), 0.001);

        // SKU ready beda huruf besar (NM-7X25-M2) tetap ketemu untuk cek silang.
        DB::table('products')->insert(['sku' => 'NM-7X25-M2', 'name' => 'Nama Meja Akrilik 7x25 cm 2 sisi', 'base_price' => 18_499, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame('NM-7X25-M2', $svc->readyComparison(['NM-7x25-M2'], 10_000)['sku']);

        $this->actingAs($user)->get(route('analisa.harga-custom.index', ['kategori' => 'nama_meja', 'p' => '25', 'sisi' => '2', 'bahan' => ['utama' => $this->bahan]]))
            ->assertOk()->assertSee('Waktu tekuk')->assertSee('3 tekukan')->assertSee('7 x 25 cm 2 sisi');
    }

    public function test_box_charger_2x4_sama_dengan_sheet_pemilik(): void
    {
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        foreach (['PRD00001' => 15_000, 'PRD00002' => 5_000, 'PRD00003' => 2_500, 'PRD00004' => 5_000, 'PRD00005' => 1_000] as $sku => $harga) {
            DB::table('products')->insert(['sku' => $sku, 'name' => $sku, 'last_cost' => $harga, 'created_at' => now(), 'updated_at' => now()]);
        }
        $bc = CustomPriceCategory::where('code', 'box_charger')->firstOrFail();
        $bc->update(['cnc_department_id' => $this->cnc, 'assembly_department_id' => $this->asm]);
        $svc = app(CustomPriceService::class);

        $in  = ['kolom' => '2', 'baris' => '4', 'p' => '20', 'l' => '15', 't' => '15', 'tebal' => '3', 'bahan' => ['utama' => $this->bahan]];
        $geo = $svc->geometry($bc->fresh(), $in);
        $this->assertTrue($geo['ok'], implode(' ', $geo['errors'] ?? []));

        // Luas per bagian = kolom Luas × Jumlah di sheet (atas-bawah dikoreksi pemilik: 40,9 × 20,3;
        // tinggi samping 78 → 76,2 karena header menjorok 1,5 + tebal tutup atas, pemilik 12 Des).
        $sheet = [
            'Samping' => 76.2 * 20.3 * 2, 'Sekat V' => 940.95, 'Sekat H' => 625.77 * 3, 'Atas dan bawah' => 40.9 * 20.3 * 2,
            'Tempat stop kontak' => 2515.35, 'Belakang' => 2576.7, 'Tempat branding' => 613.5, 'Penahan depan' => 30.45 * 4,
            'Penahan pintu' => 92.25 * 8, 'Penahan belakang melintang' => 81.8 * 2, 'Penahan belakang tegak' => 123 * 2,
            'Ganjel pintu' => 12 * 24, 'Pintu' => 243 * 8,
        ];
        $luas = [];
        foreach ($geo['panels'] as $pn) {
            $luas[$pn['bagian']] = ($luas[$pn['bagian']] ?? 0) + $pn['p'] * $pn['l'] * $pn['qty'];
        }
        foreach ($sheet as $bagian => $harap) {
            $this->assertEqualsWithDelta($harap, $luas[$bagian] ?? 0, 0.01, $bagian);
        }
        $this->assertEqualsWithDelta(array_sum($sheet), $geo['area_total'], 0.05);

        // Aksesoris = total sheet Rp199.900 (kabel 3 + 0,4×8 = 6,2 m; baut 6 + 4×8 = 38).
        $this->assertEqualsWithDelta(199_900, $geo['accessory_cost'], 0.01);
        $this->assertSame('2 x 4 kotak @ 20 x 15 x 15 cm (luar 40,9 x 20,3 x 76,2 cm)', $geo['description']);

        // Rakit: 51 komponen dilem (pintu tidak) + aksesoris dari CCTV per kotak
        // (stop kontak 345 + kabel 225 + pintu-engsel 375 dtk; kunci dipasang pelanggan).
        $lem = 0.0;
        foreach ($geo['panels'] as $pn) {
            if ($pn['bagian'] !== 'Pintu') {
                $lem += ($pn['p'] + $pn['l']) * $pn['qty'];
            }
        }
        $this->assertEqualsWithDelta(51 * 15 + $lem * 2.2 + 8 * (345 + 225 + 375), $geo['asm_base_sec'], 0.01);
        $this->assertEqualsWithDelta(8 * 945, $geo['aksesoris_detik'], 0.01);

        // BC-2x2: aksesoris = 63 mnt seperti CCTV (23 + 15 + 25).
        $dua = $svc->geometry($bc->fresh(), ['kolom' => '2', 'baris' => '2', 'p' => '20', 'l' => '15', 't' => '15', 'bahan' => ['utama' => $this->bahan]]);
        $this->assertEqualsWithDelta(63 * 60, $dua['aksesoris_detik'], 0.01);

        // 1 kolom: tanpa sekat V.
        $satu = $svc->geometry($bc->fresh(), ['kolom' => '1', 'baris' => '2', 'p' => '20', 'l' => '15', 't' => '15', 'bahan' => ['utama' => $this->bahan]]);
        $this->assertNotContains('Sekat V', array_column($satu['panels'], 'bagian'));

        // Ukuran luar dari pelanggan (40,9 x 20,3 x 78) → kotak 20 x 15 x 15, panel sama persis.
        $luar = $svc->geometry($bc->fresh(), ['ukuran' => 'luar', 'p' => '40,9', 'l' => '20,3', 't' => '76,2'] + $in);
        $this->assertTrue($luar['ok'], implode(' ', $luar['errors'] ?? []));
        $this->assertEqualsWithDelta($geo['area_total'], $luar['area_total'], 0.01);
        $this->assertSame('2 x 4 kotak @ 20 x 15 x 15 cm (luar 40,9 x 20,3 x 76,2 cm, dihitung dari ukuran luar)', $luar['description']);

        $this->assertSame('Ukuran tiap kotak (dalam): 20 x 15 x 15 cm · pintu 18 x 13,5 cm', $luar['info'][0]);

        // Tanpa grosir (pemilik 10 Des): harga per pcs berapa pun jumlahnya = harga 1 pcs.
        $satuPcs = $svc->calculate($bc->fresh(), $in, 1);
        $limaPcs = $svc->calculate($bc->fresh(), $in, 5);
        $this->assertFalse($limaPcs['grosir']['aktif']);
        $this->assertEquals($satuPcs['current']['price'], $limaPcs['current']['price']);
        $this->assertEquals($satuPcs['current']['price'] * 5, $limaPcs['current']['total']);

        // Tinggi header bisa diubah per pesanan: 8 cm → kotak lebih tinggi; 0 = tanpa panel branding.
        $header = $svc->geometry($bc->fresh(), ['ukuran' => 'luar', 'p' => '40,9', 'l' => '20,3', 't' => '78', 'branding' => '8'] + $in);
        // (78 − 1,5 − 8 + 1,8 − 5 × 0,3) / 4 = 17,2 pas → luar tetap 78.
        $this->assertSame('Ukuran tiap kotak (dalam): 20 x 15 x 17,2 cm · pintu 18 x 15,7 cm', $header['info'][0]);
        $this->assertEqualsWithDelta(78, $header['outer']['t'], 0.001);
        // Gambar asli pemilik: 3x2, tinggi luar 42,5, header 11,9 → kotak 15; header 12 tinggi 43 → 15,2.
        $tigaDua = $svc->geometry($bc->fresh(), ['ukuran' => 'luar', 'kolom' => '3', 'baris' => '2', 'p' => '66', 'l' => '32', 't' => '43', 'branding' => '12'] + $in);
        $this->assertStringContainsString('x 15,2 cm', $tigaDua['info'][0]);
        $gambar = $svc->geometry($bc->fresh(), ['ukuran' => 'luar', 'kolom' => '3', 'baris' => '2', 'p' => '66', 'l' => '32', 't' => '42,5', 'branding' => '11,9'] + $in);
        $this->assertStringContainsString('x 15 cm', $gambar['info'][0]);
        $this->assertEqualsWithDelta(42.5, $gambar['outer']['t'], 0.001);
        $tanpa = $svc->geometry($bc->fresh(), ['branding' => '0'] + $in);
        $this->assertNotContains('Tempat branding', array_column($tanpa['panels'], 'bagian'));
        $this->assertEqualsWithDelta(63, $tanpa['outer']['t'], 0.01);

        // Varian sheet pemilik 10 Des: 3 x 3 kotak @ 30 x 21 x 13.
        $tiga = ['kolom' => '3', 'baris' => '3', 'p' => '30', 'l' => '21', 't' => '13', 'tebal' => '3', 'bahan' => ['utama' => $this->bahan]];
        $luasDari = function (array $g) {
            $out = [];
            foreach ($g['panels'] as $pn) {
                $out[$pn['bagian']] = round($pn['p'] * $pn['l'] * $pn['qty'], 2);
            }

            return $out;
        };
        $aks = fn (array $g) => collect($g['accessories'])->mapWithKeys(fn ($a) => [$a['name'] => (float) $a['qty']])->all();

        // Tanpa colokan: tanpa ruang kabel (samping 56,7 x 21,3), tanpa tempat stop kontak/steker/kabel.
        $tc = $svc->geometry($bc->fresh(), ['colokan' => 'tidak'] + $tiga);
        $l = $luasDari($tc);
        $this->assertEqualsWithDelta(54.9 * 21.3 * 2, $l['Samping'], 0.01);
        $this->assertEqualsWithDelta(21.3 * 1.5 * 3, $l['Penahan depan'], 0.01);
        $this->assertEqualsWithDelta(322 * 9, $l['Pintu'], 0.01);
        $this->assertArrayNotHasKey('Tempat stop kontak', $l);
        $this->assertEquals(['PRD00005' => 9.0, 'PRD00004' => 9.0, 'Baut' => 42.0], $aks($tc));
        $this->assertEqualsWithDelta(9 * 375, $tc['aksesoris_detik'], 0.01);
        $this->assertStringContainsString('@ 30 x 21 x 13 cm, tanpa colokan (luar 91,2 x 21,3 x 54,9 cm)', $tc['description']);

        // Tanpa pintu: ruang kabel tetap (26,3), tanpa penahan pintu/ganjel/pintu/engsel/kunci, baut 6.
        $tp = $svc->geometry($bc->fresh(), ['pintu' => 'tidak'] + $tiga);
        $l = $luasDari($tp);
        $this->assertEqualsWithDelta(54.9 * 26.3 * 2, $l['Samping'], 0.01);
        $this->assertEqualsWithDelta(3666.24, $l['Tempat stop kontak'], 0.01);
        $this->assertEqualsWithDelta(39.45 * 3, $l['Penahan depan'], 0.01);
        foreach (['Penahan pintu', 'Ganjel pintu', 'Pintu'] as $b) {
            $this->assertArrayNotHasKey($b, $l);
        }
        $this->assertEquals(['PRD00001' => 9.0, 'PRD00002' => 1.0, 'PRD00003' => 6.6, 'Baut' => 6.0], $aks($tp));
        $this->assertEqualsWithDelta(9 * (345 + 225), $tp['aksesoris_detik'], 0.01);

        // Kaki lebih tinggi: samping & belakang ikut memanjang.
        $kk = $svc->geometry($bc->fresh(), ['kaki' => '10'] + $tiga);
        $this->assertEqualsWithDelta(1.5 + 40.2 + 15 + 8.5 - 1.8, $kk['outer']['t'], 0.01);
        // Pakai kaki (> 1,5): belakang setinggi kotak saja, kaki depan + belakang sendiri, atas-bawah 3.
        $lk = $luasDari($kk);
        $this->assertEqualsWithDelta(40.2 * 91.2, $lk['Belakang'], 0.01);
        $this->assertEqualsWithDelta(91.2 * 10, $lk['Kaki depan'], 0.01);
        $this->assertEqualsWithDelta(91.2 * 10, $lk['Kaki belakang'], 0.01);
        $this->assertEqualsWithDelta(91.2 * 26.3 * 3, $lk['Atas dan bawah'], 0.01);
        $this->assertEqualsWithDelta(63.4 * 26.3 * 2, $lk['Samping'], 0.01);
        // Pakai kaki: tambahan setting dari param setting_kaki (bawaan 0), kolom kuning di baris Setting.
        $this->assertSame('setting_kaki', $kk['setup_extra_param']);
        $bc->update(['params' => array_merge($bc->fresh()->params ?? [], ['setting_kaki' => 25000])]);
        $kaki = $svc->calculate($bc->fresh(), ['kaki' => '10'] + $tiga, 1);
        $this->assertEqualsWithDelta($bc->setup_cost + 25000, $kaki['current']['setup_per_unit'], 0.01);
        $this->assertEqualsWithDelta($bc->setup_cost, $svc->calculate($bc->fresh(), $tiga, 1)['current']['setup_per_unit'], 0.01);
        $this->actingAs($user)->get(route('analisa.harga-custom.index', ['kategori' => 'box_charger', 'kaki' => '10'] + $tiga))
            ->assertOk()->assertSee('name="param[setting_kaki]"', false)->assertSee('+ kaki');

        // Kaki standar: kolom tetap tampil (berisi nilai pengaturan) tapi biayanya tidak dipakai.
        $this->actingAs($user)->get(route('analisa.harga-custom.index', ['kategori' => 'box_charger'] + $tiga))
            ->assertOk()->assertSee('name="param[setting_kaki]"', false)->assertSee('value="25.000"', false)->assertSee('hanya bila kaki &gt; 1,5 cm', false);

        // Volumetrik BC: luar + 10 cm tiap sisi (bubble tebal).
        $vg = $svc->geometry($bc->fresh(), $tiga);
        $o = $vg['outer'];
        $this->assertEqualsWithDelta(($o['p'] + 10) * ($o['l'] + 10) * ($o['t'] + 10) / 5000, $vg['volumetric_kg'], 0.0001);

        // Kaki standar 1,5: tanpa panel kaki, atas-bawah tetap 2.
        $this->assertArrayNotHasKey('Kaki depan', $luasDari($svc->geometry($bc->fresh(), $tiga)));

        // Luar terlalu kecil → ditolak dengan pesan, bukan panel minus.
        $kecil = $svc->geometry($bc->fresh(), ['ukuran' => 'luar', 'p' => '40,9', 'l' => '20,3', 't' => '20'] + $in);
        $this->assertFalse($kecil['ok']);
        $this->assertStringContainsString('Ukuran luar terlalu kecil', implode(' ', $kecil['errors']));

        $this->actingAs($user)->get(route('analisa.harga-custom.index', ['kategori' => 'box_charger'] + $in))
            ->assertOk()->assertSee('Kotak kesamping')->assertSee('luar 40,9 x 20,3 x 76,2 cm')->assertSee('Ukuran tiap kotak (dalam): 20 x 15 x 15 cm');
        $this->actingAs($user)->getJson(route('crm.inbox.harga-custom.hitung', ['kategori' => 'box_charger'] + $in))
            ->assertOk()->assertJson(['ok' => true])->assertJsonPath('info.0', 'Ukuran tiap kotak (dalam): 20 x 15 x 15 cm · pintu 18 x 13,5 cm')
            ->assertJsonPath('berat.gram', (int) ceil(max($geo['weight_kg'], $geo['volumetric_kg']) * 1000))
            ->assertJsonPath('berat.dim', [50.9, 30.3, 86.2]);
    }

    public function test_harga_dasar_akrilik_menggantikan_harga_beli(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'super_admin', 'is_active' => true]));
        $svc   = app(CustomPriceService::class);
        $bahan = $svc->materials()->first();
        $id    = $bahan['product_id'];
        $this->assertNull($bahan['harga_dasar']);

        $this->post(route('analisa.kuota.bahan.save'), ['harga' => [$id => '350.000', 999999 => '1.000']])->assertSessionHasNoErrors();
        $baru = $svc->materials()[$id];
        $this->assertSame(350_000.0, $baru['price']);
        $this->assertEqualsWithDelta(350_000 / $baru['sheet_area'], $baru['price_per_cm2'], 0.0001);
        $this->assertEquals($bahan['price'], $baru['harga_beli'], 'Harga beli tetap terlihat untuk dibandingkan.');
        $this->assertDatabaseMissing('custom_price_materials', ['product_id' => 999999]);

        // Mengosongkan tebal & kecepatan di Pengaturan tidak menghapus harga dasar.
        $this->post(route('analisa.harga-custom.pengaturan.bahan'), ['bahan' => [$id => ['tebal_mm' => '', 'cut_speed' => '']]])->assertSessionHasNoErrors();
        $this->assertSame(350_000.0, $svc->materials()[$id]['price']);

        // Dikosongkan = kembali ke harga beli terakhir.
        $this->post(route('analisa.kuota.bahan.save'), ['harga' => [$id => '']])->assertSessionHasNoErrors();
        $this->assertEquals($bahan['price'], $svc->materials()[$id]['price']);
    }
}
