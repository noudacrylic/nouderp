<?php

namespace Tests\Feature\CRM;

use App\Models\User;
use App\Modules\Analysis\Models\CustomPriceCategory;
use App\Modules\Analysis\Services\CustomPriceService;
use App\Modules\Analysis\Services\ProductionQuotaService;
use App\Modules\Assistant\Services\ClaudeClient;
use App\Modules\Assistant\Services\FakeClaudeClient;
use App\Modules\CRM\Agents\AgenTools;
use App\Modules\CRM\ChatManager;
use App\Modules\CRM\Models\CrmAgent;
use App\Modules\CRM\Models\CrmConversation;
use App\Modules\CRM\Models\CrmMessage;
use App\Modules\CRM\Models\CrmSaranAi;
use App\Modules\CRM\Services\HargaCustomAiService;
use App\Modules\Production\Models\Department;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Alat AI `hitung_harga_custom` (keputusan owner 12 Des 2026): kategori sederhana berumus dihitung
 * AI dengan angka yang sama dengan tab Custom CRM; saran berisi harga ditahan untuk dicek admin.
 */
class HargaCustomAiTest extends TestCase
{
    use RefreshDatabase;

    private int $bening2;
    private int $bening3;

    protected function setUp(): void
    {
        parent::setUp();

        $cnc = Department::create(['code' => 'PRD-001', 'name' => 'CNC', 'type' => 'produksi', 'is_active' => true])->id;
        $asm = Department::create(['code' => 'PRD-002', 'name' => 'Assembling', 'type' => 'produksi', 'is_active' => true])->id;

        $this->bening2 = $this->bahan('LBR-2-TR', 'Akrilik Lembaran 122x244 2 mm Transparan / Bening', 405_000);
        $this->bening3 = $this->bahan('LBR-3-TR', 'Akrilik Lembaran 122x244 3 mm Transparan / Bening', 600_000);
        $this->bahan('LBR-3-PK', 'Akrilik Lembaran 122x244 3 mm Putih Kapur', 620_000);

        CustomPriceCategory::query()->update(['cnc_department_id' => $cnc, 'assembly_department_id' => $asm]);

        $slots = [];
        foreach ([$cnc, $asm] as $d) {
            $slots[] = ['department_id' => $d, 'hours_per_day' => 7.0, 'working_days' => 24];
        }
        $this->app->instance(ProductionQuotaService::class, new class($slots) extends ProductionQuotaService {
            public function __construct(private array $stubSlots)
            {
            }

            public function build(array $filters = []): array
            {
                return ['slots' => $this->stubSlots, 'cost' => ['rate_per_slot_hour' => 36_000.0, 'packing_per_transaction' => 0.0]];
            }
        });
    }

    private function bahan(string $sku, string $nama, int $harga): int
    {
        $id = DB::table('products')->insertGetId(['sku' => $sku, 'name' => $nama, 'last_cost' => $harga,
            'created_at' => now(), 'updated_at' => now()]);
        DB::table('production_raw_materials')->insert(['product_id' => $id, 'panjang' => 244, 'lebar' => 122,
            'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function rp(float $v): string
    {
        return 'Rp' . number_format($v, 0, ',', '.');
    }

    public function test_harga_mahar_sama_dengan_rumus_tab_custom(): void
    {
        $hasil = app(HargaCustomAiService::class)->hitung([
            'kategori' => 'mahar', 'panjang' => 40, 'lebar' => 30, 'tinggi' => 6, 'jumlah' => 3, 'tebal_mm' => 3,
        ]);

        $this->assertTrue($hasil['ok'], $hasil['teks']);
        $rumus = app(CustomPriceService::class)->calculate(CustomPriceCategory::where('code', 'mahar')->first(),
            ['p' => '40', 'l' => '30', 't' => '6', 'bahan' => ['utama' => $this->bening3]], 3);
        $harga = $rumus['current']['price'];

        $this->assertStringStartsWith(HargaCustomAiService::HASIL_OK . ' Frame Mahar', $hasil['teks']);
        $this->assertStringContainsString('bahan bening 3 mm', $hasil['teks']);
        $this->assertStringContainsString($this->rp($harga) . '/pcs × 3 pcs = ' . $this->rp($harga * 3), $hasil['teks']);

        $shopee = app(HargaCustomAiService::class)->hitung([
            'kategori' => 'mahar', 'panjang' => 40, 'lebar' => 30, 'tinggi' => 6, 'jumlah' => 3, 'tebal_mm' => 3,
        ], 'shopee');
        $this->assertStringContainsString('Harga Shopee: ' . $this->rp($rumus['current']['channels']['shopee']['price']), $shopee['teks']);
    }

    public function test_tanpa_bahan_pakai_bening_2mm_dan_penolakan(): void
    {
        $svc = app(HargaCustomAiService::class);

        $nm = $svc->hitung(['kategori' => 'nama_meja', 'panjang' => 20, 'jumlah' => 10, 'sisi' => 2]);
        $this->assertTrue($nm['ok'], $nm['teks']);
        $this->assertStringContainsString('bening 2 mm', $nm['teks']);

        $this->assertStringContainsString('lempar ke owner', $svc->hitung(['kategori' => 'box_charger', 'jumlah' => 1])['teks']);
        $this->assertStringContainsString('putih susu', $svc->hitung(['kategori' => 'mahar', 'panjang' => 40, 'lebar' => 30, 'tinggi' => 6, 'jumlah' => 1, 'warna' => 'putih'])['teks']);
        $this->assertStringContainsString('tidak ada di daftar bahan', $svc->hitung(['kategori' => 'mahar', 'panjang' => 40, 'lebar' => 30, 'tinggi' => 6, 'jumlah' => 1, 'tebal_mm' => 5, 'warna' => 'hitam'])['teks']);
        $this->assertFalse($svc->hitung(['kategori' => 'tempat_obat', 'panjang' => 19, 'jumlah' => 1])['ok'], 'Ukuran kurang.');

        $alat = collect(app(AgenTools::class)->skema(CrmAgent::where('kode', CrmAgent::CS_WHATSAPP)->first()))->pluck('name');
        $this->assertContains('hitung_harga_custom', $alat);
    }

    public function test_saran_berisi_harga_custom_ditahan_walau_mode_penuh(): void
    {
        config(['crm.dry_run' => true, 'crm.agen.saran_aktif' => true]);
        app(ChatManager::class)->fake()->reset();
        $claude = new FakeClaudeClient();
        $this->app->instance(ClaudeClient::class, $claude);
        CrmAgent::where('kode', CrmAgent::CS_WHATSAPP)->update(['is_active' => true, 'kirim_otomatis' => CrmAgent::KIRIM_PENUH]);

        $c = CrmConversation::findOrCreateFor('6281234567890', CrmConversation::KANAL_CERMIN);
        CrmMessage::create(['conversation_id' => $c->id, 'direction' => CrmMessage::MASUK, 'message_type' => 'text',
            'content' => 'mahar 40x30x6 bening 3mm 3 pcs berapa kak', 'sent_at' => now()->subMinutes(2)]);
        $c->forceFill(['last_inbound_at' => null, 'last_message_at' => now()->subMinutes(2)])->save();

        $claude->antrekan(FakeClaudeClient::panggilAlat('hitung_harga_custom', ['kategori' => 'mahar', 'panjang' => 40,
                'lebar' => 30, 'tinggi' => 6, 'jumlah' => 3, 'tebal_mm' => 3]))
            ->antrekan(FakeClaudeClient::panggilAlat('usulkan_balasan', ['butir' => 'D10',
                'teks' => 'untuk frame mahar 40x30x6 bening 3 mm harganya Rp99.900/pcs kak', 'lempar_ke' => 'tidak', 'alasan' => 'uji']));

        $this->artisan('crm:saran-ai')->assertSuccessful();

        $s = CrmSaranAi::firstOrFail();
        $this->assertStringStartsWith(HargaCustomAiService::HASIL_OK, $s->harga_custom);
        $this->assertStringNotContainsString(HargaCustomAiService::PETUNJUK, $s->harga_custom, 'Petunjuk AI tidak ditampilkan ke admin.');
        $this->assertSame(CrmSaranAi::BARU, $s->status, 'Tidak terkirim otomatis.');
        $this->assertNotNull($c->fresh()->menunggu_admin_at);
        $this->assertSame(0, CrmMessage::where('direction', CrmMessage::KELUAR)->count());

        $admin = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $json = $this->actingAs($admin)->getJson(route('crm.inbox.saran-ai', $c))->json('saran');
        $this->assertStringContainsString('Frame Mahar', $json['harga_custom']);

        // Pembanding: saklar dinyalakan → saran yang sama terkirim sendiri.
        config(['crm.agen.harga_custom_otomatis' => true]);
        CrmMessage::create(['conversation_id' => $c->id, 'direction' => CrmMessage::MASUK, 'message_type' => 'text',
            'content' => 'kalau 4 pcs kak', 'sent_at' => now()->subMinute()]);
        $c->forceFill(['last_message_at' => now()->subMinute(), 'menunggu_admin_at' => null])->save();
        $claude->antrekan(FakeClaudeClient::panggilAlat('hitung_harga_custom', ['kategori' => 'mahar', 'panjang' => 40,
                'lebar' => 30, 'tinggi' => 6, 'jumlah' => 4, 'tebal_mm' => 3]))
            ->antrekan(FakeClaudeClient::panggilAlat('usulkan_balasan', ['butir' => 'D10',
                'teks' => '4 pcs harganya Rp95.900/pcs kak', 'lempar_ke' => 'tidak', 'alasan' => 'uji']));

        $this->artisan('crm:saran-ai')->assertSuccessful();
        $this->assertSame(CrmSaranAi::DIPAKAI, CrmSaranAi::latest('id')->first()->status);
    }
}
