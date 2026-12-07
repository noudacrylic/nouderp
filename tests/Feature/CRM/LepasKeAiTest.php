<?php

namespace Tests\Feature\CRM;

use App\Core\Inventory\Warehouse;
use App\Models\Customer;
use App\Models\User;
use App\Modules\Assistant\Services\ClaudeClient;
use App\Modules\Assistant\Services\FakeClaudeClient;
use App\Modules\CRM\Agents\AgenPrompt;
use App\Modules\CRM\Models\CrmAgent;
use App\Modules\CRM\Models\CrmConversation;
use App\Modules\CRM\Models\CrmMessage;
use App\Modules\CRM\Services\LepasKeAiService;
use App\Modules\CRM\Services\TutupOtomatisService;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Tasks\MejaKerja\Models\MejaKerjaPeran;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Chat sepi 3 hari dilepas ke AI (keputusan owner 7 Des 2026): hanya bila pesan terakhirnya
 * dari toko & tanpa pesanan berjalan; distributor tak pernah dilepas maupun di-Close. Pembeli
 * yang kembali melanjutkan pembahasan lama dikembalikan AI ke admin terakhirnya.
 */
class LepasKeAiTest extends TestCase
{
    use RefreshDatabase;

    private FakeClaudeClient $claude;

    protected function setUp(): void
    {
        parent::setUp();
        $this->claude = new FakeClaudeClient();
        $this->app->instance(ClaudeClient::class, $this->claude);
        config(['crm.agen.saran_aktif' => true, 'crm.dry_run' => true]);
        CrmAgent::where('kode', CrmAgent::CS_WHATSAPP)->update(['is_active' => true]);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'is_active' => true]);
    }

    /** Chat WA milik $pemilik dengan pesan terakhir $arah, $hari hari lalu. */
    private function chat(User $pemilik, string $arah = CrmMessage::KELUAR, int $hari = 4, array $attrs = [], string $nomor = '6281234500001'): CrmConversation
    {
        $c = CrmConversation::findOrCreateFor($nomor, CrmConversation::KANAL_CERMIN);
        $saat = now()->subDays($hari);
        CrmMessage::create(['conversation_id' => $c->id, 'direction' => CrmMessage::MASUK, 'message_type' => 'text',
            'content' => 'kak harga box mahar 30x40 berapa?', 'sent_at' => $saat->copy()->subHour()]);
        CrmMessage::create(['conversation_id' => $c->id, 'direction' => $arah, 'message_type' => 'text',
            'content' => $arah === CrmMessage::KELUAR ? 'Rp150.000 kak, mau berapa pcs?' : 'oke kak nanti saya kabari', 'sent_at' => $saat]);
        $c->forceFill($attrs + ['owner_user_id' => $pemilik->id, 'status' => CrmConversation::STATUS_AKTIF,
            'queue_state' => 'tanya_harga', 'last_message_at' => $saat])->save();

        return $c->refresh();
    }

    private function soUntuk(CrmConversation $c, string $status): SalesOrder
    {
        $cust = Customer::create(['code' => 'CUST-L' . $c->id, 'name' => 'Budi', 'is_marketplace' => false, 'is_active' => true]);
        $c->forceFill(['customer_id' => $cust->id])->save();

        return SalesOrder::create(['order_number' => 'SO-L-' . $c->id, 'customer_id' => $cust->id,
            'warehouse_id' => Warehouse::firstOrCreate(['name' => 'Gudang Uji Lepas'])->id,
            'order_date' => now()->subDays(5)->toDateString(), 'status' => $status, 'grand_total' => 150000,
            'paid_amount' => 0, 'delivery_method' => 'ambil_toko']);
    }

    /* ------------------------------------------------------------- lepas */

    public function test_chat_sepi_3_hari_pesan_terakhir_dari_toko_dilepas_ke_ai(): void
    {
        $munif = $this->admin();
        $c = $this->chat($munif);

        $this->artisan('crm:lepas-ke-ai')->assertSuccessful();
        $c->refresh();

        $this->assertNull($c->owner_user_id);
        $this->assertSame($munif->id, (int) $c->pemilik_terakhir_user_id);
        $this->assertNotNull($c->dilepas_ke_ai_at);
        $this->assertSame('tanya_harga', $c->queue_state, 'Label tidak diubah.');
        $this->assertFalse($c->terbuka(), 'Dilepas sekalian di-Close.');
    }

    public function test_terlanjur_dilepas_tanpa_close_dirapikan_kecuali_sudah_ditulisi_lagi(): void
    {
        $diam = $this->chat($this->admin(), nomor: '6281234500020');
        $diam->forceFill(['owner_user_id' => null, 'dilepas_ke_ai_at' => now()->subHour()])->save();
        $ramai = $this->chat($this->admin(), nomor: '6281234500021');
        $ramai->forceFill(['owner_user_id' => null, 'dilepas_ke_ai_at' => now()->subHour(), 'last_message_at' => now()])->save();

        app(LepasKeAiService::class)->jalankan();

        $this->assertFalse($diam->refresh()->terbuka());
        $this->assertTrue($ramai->refresh()->terbuka());
    }

    public function test_tidak_dilepas_bila_pesan_terakhir_dari_pelanggan_atau_belum_3_hari(): void
    {
        $belumDibalas = $this->chat($this->admin(), CrmMessage::MASUK, 5, [], '6281234500002');
        $baru         = $this->chat($this->admin(), CrmMessage::KELUAR, 2, [], '6281234500003');

        app(LepasKeAiService::class)->jalankan();

        $this->assertNotNull($belumDibalas->refresh()->owner_user_id, 'Belum dibalas admin: tetap tanggung jawab admin.');
        $this->assertNotNull($baru->refresh()->owner_user_id);
    }

    public function test_pesanan_berjalan_menahan_chat_di_admin_tapi_pesanan_void_tidak(): void
    {
        $berjalan = $this->chat($this->admin(), nomor: '6281234500004');
        $this->soUntuk($berjalan, 'draft');   // nota belum dibayar = Menunggu Pembayaran
        $batal = $this->chat($this->admin(), nomor: '6281234500005');
        $this->soUntuk($batal, 'void');

        app(LepasKeAiService::class)->jalankan();

        $this->assertNotNull($berjalan->refresh()->owner_user_id);
        $this->assertNull($batal->refresh()->owner_user_id);
    }

    public function test_distributor_bukan_costumer_dan_close_lama_tidak_disentuh(): void
    {
        $dist  = $this->chat($this->admin(), attrs: ['is_distributor' => true, 'queue_state' => 'distributor'], nomor: '6281234500006');
        $bukan = $this->chat($this->admin(), attrs: ['queue_state' => 'bukan_costumer'], nomor: '6281234500007');
        $lama  = $this->chat($this->admin(), hari: 40, attrs: ['status' => CrmConversation::STATUS_ARSIP, 'closed_at' => now()->subDays(35)], nomor: '6281234500008');
        $baruClose = $this->chat($this->admin(), attrs: ['status' => CrmConversation::STATUS_ARSIP, 'closed_at' => now()->subDay()], nomor: '6281234500009');

        app(LepasKeAiService::class)->jalankan();

        $this->assertNotNull($dist->refresh()->owner_user_id);
        $this->assertNotNull($bukan->refresh()->owner_user_id);
        $this->assertNotNull($lama->refresh()->owner_user_id, 'Close ≥ 30 hari: pesanan baru saat kembali, tak perlu disentuh.');
        $this->assertNull($baruClose->refresh()->owner_user_id, 'Close < 30 hari ikut dilepas.');
    }

    public function test_simulasi_hanya_menghitung(): void
    {
        $c = $this->chat($this->admin());

        $this->assertSame(['whatsapp_waha' => 1], app(LepasKeAiService::class)->jalankan(true));
        $this->assertNotNull($c->refresh()->owner_user_id);
    }

    public function test_diambil_manusia_lagi_tanda_dilepas_gugur(): void
    {
        $c = $this->chat($this->admin());
        app(LepasKeAiService::class)->jalankan();

        $c->refresh()->forceFill(['owner_user_id' => $this->admin()->id])->save();

        $this->assertNull($c->refresh()->dilepas_ke_ai_at);
    }

    /* -------------------------------------------------------- distributor */

    public function test_distributor_tidak_pernah_di_close_otomatis(): void
    {
        $dist = $this->chat($this->admin(), hari: 10, attrs: ['is_distributor' => true, 'queue_state' => 'distributor'], nomor: '6281234500010');
        $selesai = $this->chat($this->admin(), hari: 10, attrs: ['queue_state' => 'selesai'], nomor: '6281234500011');

        app(TutupOtomatisService::class)->jalankan();

        $this->assertTrue($dist->refresh()->terbuka());
        $this->assertFalse($selesai->refresh()->terbuka());
    }

    public function test_menandai_distributor_membuka_chat_yang_close(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $c = $this->chat($admin, attrs: ['status' => CrmConversation::STATUS_ARSIP, 'closed_at' => now()->subDay()]);

        $this->actingAs($admin)->post(route('crm.inbox.distributor', $c->id))->assertRedirect();

        $c->refresh();
        $this->assertTrue($c->is_distributor);
        $this->assertTrue($c->terbuka());
    }

    /* ------------------------------------------------ pelanggan kembali */

    private function kembali(CrmConversation $c, string $isi): void
    {
        CrmMessage::create(['conversation_id' => $c->id, 'direction' => CrmMessage::MASUK, 'message_type' => 'text',
            'content' => $isi, 'sent_at' => now()->subMinutes(2)]);
        // Saran baru dibuat setelah jeda singkat (SaranAiService::JEDA_DETIK).
        $c->forceFill(['last_message_at' => now()->subMinutes(2)])->save();
    }

    public function test_keterangan_ai_menyebut_admin_terakhir(): void
    {
        $munif = $this->admin();
        $c = $this->chat($munif);
        app(LepasKeAiService::class)->jalankan();

        $ket = AgenPrompt::keterangan($c->refresh());

        $this->assertStringContainsString('dulu dipegang admin ' . $munif->name, $ket);
        $this->assertStringContainsString('admin_terakhir', $ket);
    }

    public function test_pembeli_melanjutkan_harga_lama_dikembalikan_ke_admin_terakhir(): void
    {
        $this->travelTo(now()->next('Monday')->setTime(10, 0));
        $munif = $this->admin();
        $layanan = $this->admin();
        MejaKerjaPeran::create(['peran' => 'layanan', 'user_id' => $layanan->id, 'urutan' => 1]);
        $c = $this->chat($munif);
        app(LepasKeAiService::class)->jalankan();

        $this->kembali($c, 'kak jadi pesan 10 pcs yang kemarin ya');
        $this->claude->antrekan(FakeClaudeClient::panggilAlat('usulkan_balasan', ['butir' => 'D1',
            'teks' => 'baik kak, saya teruskan ke admin yang kemarin menangani ya', 'lempar_ke' => 'admin_terakhir', 'alasan' => 'uji']));
        $this->artisan('crm:saran-ai')->assertSuccessful();

        $c->refresh();
        $this->assertSame($munif->id, (int) $c->owner_user_id, 'Kembali ke admin yang memberi harga, bukan Admin Layanan.');
        $this->assertNull($c->dilepas_ke_ai_at);
    }

    public function test_admin_terakhir_tanpa_catatan_jadi_admin_layanan(): void
    {
        $this->travelTo(now()->next('Monday')->setTime(10, 0));
        $layanan = $this->admin();
        MejaKerjaPeran::create(['peran' => 'layanan', 'user_id' => $layanan->id, 'urutan' => 1]);
        $c = CrmConversation::findOrCreateFor('6281234500012', CrmConversation::KANAL_CERMIN);
        $this->kembali($c, 'kak pesanan saya gimana?');

        $this->claude->antrekan(FakeClaudeClient::panggilAlat('usulkan_balasan', ['butir' => 'F1',
            'teks' => 'saya teruskan ke admin ya kak', 'lempar_ke' => 'admin_terakhir', 'alasan' => 'uji']));
        $this->artisan('crm:saran-ai')->assertSuccessful();

        $this->assertSame($layanan->id, (int) $c->refresh()->owner_user_id);
    }
}
