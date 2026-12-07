<?php

namespace Tests\Feature\CRM;

use App\Models\CrmSetting;
use App\Models\User;
use App\Modules\Assistant\Services\ClaudeClient;
use App\Modules\Assistant\Services\FakeClaudeClient;
use App\Modules\CRM\Models\CrmConversation;
use App\Modules\CRM\Models\CrmFollowup;
use App\Modules\CRM\Models\CrmMessage;
use App\Modules\CRM\Services\CrmReplyService;
use App\Modules\CRM\Services\FollowupService;
use App\Modules\CRM\Services\LepasKeAiService;
use App\Modules\Notifications\Services\TelegramNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Follow-up penawaran AI (keputusan owner 7 Des 2026): hanya WA yang sudah mendapat harga,
 * dinilai AI saat chat dilepas, Bayangan bawaan, kirim dari nomor utama dengan batas harian,
 * jam kirim, jeda, dan rem 48 jam bila kiriman gagal.
 */
class FollowupTest extends TestCase
{
    use RefreshDatabase;

    private FakeClaudeClient $claude;

    protected function setUp(): void
    {
        parent::setUp();
        $this->claude = new FakeClaudeClient();
        $this->app->instance(ClaudeClient::class, $this->claude);
        config(['crm.dry_run' => true]);
        $this->travelTo(now()->next('Monday')->setTime(10, 0));
    }

    private function setel(array $config, bool $aktif = true): void
    {
        $s = CrmSetting::for('followup');
        $s->is_enabled = $aktif;
        $s->config = array_merge($s->config ?? [], $config);
        $s->save();
    }

    /** Chat WA milik admin yang sudah diberi harga, sepi 4 hari → dilepas & dijadwalkan follow-up. */
    private function chatDilepas(string $nomor = '6281234500101', string $kanal = CrmConversation::KANAL_CERMIN): CrmConversation
    {
        $c = CrmConversation::findOrCreateFor($nomor, $kanal);
        $saat = now()->subDays(4);
        CrmMessage::create(['conversation_id' => $c->id, 'direction' => CrmMessage::MASUK, 'message_type' => 'text',
            'content' => 'kak box mahar 30x40 10 pcs berapa?', 'sent_at' => $saat->copy()->subHour()]);
        CrmMessage::create(['conversation_id' => $c->id, 'direction' => CrmMessage::KELUAR, 'message_type' => 'text',
            'content' => 'Rp150.000/pcs kak', 'sent_at' => $saat]);
        $c->forceFill(['owner_user_id' => User::factory()->create(['role' => 'admin', 'is_active' => true])->id,
            'status' => CrmConversation::STATUS_AKTIF, 'queue_state' => 'tanya_harga', 'last_message_at' => $saat])->save();

        app(LepasKeAiService::class)->jalankan();

        return $c->refresh();
    }

    private function jawabAi(bool $layak, string $teks = 'kak, untuk box mahar 30x40 yang 10 pcs kemarin jadi diproses?'): void
    {
        $this->claude->antrekan(FakeClaudeClient::panggilAlat('nilai_followup', ['layak' => $layak, 'alasan' => 'uji', 'teks' => $layak ? $teks : '']));
    }

    public function test_dilepas_dijadwalkan_hanya_untuk_whatsapp(): void
    {
        $wa = $this->chatDilepas();
        $shopee = $this->chatDilepas('99887766', CrmConversation::KANAL_SHOPEE);

        $this->assertSame(1, CrmFollowup::where('conversation_id', $wa->id)->count());
        $this->assertSame(0, CrmFollowup::where('conversation_id', $shopee->id)->count());
    }

    public function test_mode_bayangan_bawaan_tidak_mengirim_dan_teks_dibersihkan(): void
    {
        $c = $this->chatDilepas();
        $this->jawabAi(true, 'kak, box mahar 30x40 yang 10 pcs jadi diproses? 🙏 https://noudakrilik.com/x');

        $this->artisan('crm:followup')->assertSuccessful();

        $f = CrmFollowup::firstOrFail();
        $this->assertSame(CrmFollowup::BAYANGAN, $f->status);
        $this->assertSame('kak, box mahar 30x40 yang 10 pcs jadi diproses?', $f->teks);
        $this->assertSame(0, CrmMessage::where('conversation_id', $c->id)->where('source', CrmMessage::SOURCE_AI)->count());
        $this->assertStringContainsString('Rp150.000/pcs kak', $this->claude->diterima[0]['messages'][0]['content'], 'AI membaca riwayat chat.');
    }

    public function test_tidak_layak_dilewati(): void
    {
        $this->chatDilepas();
        $this->jawabAi(false);

        $this->artisan('crm:followup')->assertSuccessful();

        $this->assertSame(CrmFollowup::DILEWATI, CrmFollowup::firstOrFail()->status);
    }

    public function test_otomatis_terkirim_dari_nomor_utama_chat_tetap_close_lalu_jeda(): void
    {
        $this->setel(['mode' => FollowupService::MODE_OTOMATIS]);
        $c = $this->chatDilepas();
        $this->chatDilepas('6281234500102');
        $this->jawabAi(true);
        $this->jawabAi(true);

        $this->artisan('crm:followup')->assertSuccessful();

        $this->assertSame(1, CrmFollowup::where('status', CrmFollowup::TERKIRIM)->count(), 'Satu pesan per jalan.');
        $terkirim = CrmFollowup::where('status', CrmFollowup::TERKIRIM)->firstOrFail();
        $this->assertSame(1, CrmMessage::where('conversation_id', $terkirim->conversation_id)->where('source', CrmMessage::SOURCE_AI)->count());
        $this->assertFalse($terkirim->conversation->terbuka(), 'Follow-up tidak membuka chat.');

        $this->artisan('crm:followup')->assertSuccessful();
        $this->assertSame(1, CrmFollowup::where('status', CrmFollowup::TERKIRIM)->count(), 'Masih dalam jeda acak.');

        $this->travel(16)->minutes();
        $this->artisan('crm:followup')->assertSuccessful();
        $this->assertSame(2, CrmFollowup::where('status', CrmFollowup::TERKIRIM)->count());
    }

    public function test_luar_jam_kirim_dan_minggu_tidak_mengirim(): void
    {
        $this->setel(['mode' => FollowupService::MODE_OTOMATIS]);
        $this->chatDilepas();
        $this->jawabAi(true);

        $this->travelTo(now()->setTime(15, 30));
        $this->artisan('crm:followup')->assertSuccessful();
        $this->travelTo(now()->next('Sunday')->setTime(10, 0));
        $this->artisan('crm:followup')->assertSuccessful();

        $this->assertSame(CrmFollowup::SIAP, CrmFollowup::firstOrFail()->status);
    }

    public function test_batas_harian(): void
    {
        $this->setel(['mode' => FollowupService::MODE_OTOMATIS]);
        $c = $this->chatDilepas();
        CrmFollowup::where('conversation_id', $c->id)->delete();
        for ($i = 0; $i < FollowupService::MAKS_PER_HARI; $i++) {
            CrmFollowup::create(['conversation_id' => $c->id, 'status' => CrmFollowup::TERKIRIM, 'dikirim_at' => now()->subHour()]);
        }
        CrmFollowup::create(['conversation_id' => $c->id, 'status' => CrmFollowup::SIAP, 'teks' => 'kak jadi?', 'jadwal_at' => now()->subHour()]);

        $this->artisan('crm:followup')->assertSuccessful();

        $this->assertSame(1, CrmFollowup::where('status', CrmFollowup::SIAP)->count());
    }

    public function test_pembeli_menulis_lagi_follow_up_batal(): void
    {
        $this->setel(['mode' => FollowupService::MODE_OTOMATIS]);
        $c = $this->chatDilepas();
        $this->travel(1)->minutes();
        CrmMessage::create(['conversation_id' => $c->id, 'direction' => CrmMessage::MASUK, 'message_type' => 'text',
            'content' => 'kak jadi ya', 'sent_at' => now()]);

        $this->artisan('crm:followup')->assertSuccessful();

        $this->assertSame(CrmFollowup::BATAL, CrmFollowup::firstOrFail()->status);
        $this->assertSame([], $this->claude->diterima, 'Tidak perlu bertanya ke AI.');
    }

    public function test_kirim_gagal_menarik_rem_48_jam_dan_alarm(): void
    {
        $this->setel(['mode' => FollowupService::MODE_OTOMATIS]);
        $this->chatDilepas();
        $this->chatDilepas('6281234500103');
        $this->jawabAi(true);
        $this->jawabAi(true);
        $this->mock(CrmReplyService::class)->shouldReceive('balas')->once()->andReturn(['success' => false, 'error' => 'HTTP 463']);
        $this->mock(TelegramNotifier::class)->shouldReceive('notifyApprovers')->once()
            ->withArgs(fn ($teks) => str_contains($teks, '463') && str_contains($teks, 'JANGAN restart'));

        $this->artisan('crm:followup')->assertSuccessful();
        $this->travel(20)->minutes();
        $this->artisan('crm:followup')->assertSuccessful();

        $this->assertSame(1, CrmFollowup::where('status', CrmFollowup::GAGAL)->count());
        $this->assertSame(1, CrmFollowup::where('status', CrmFollowup::SIAP)->count(), 'Rem: yang lain menunggu.');
        $this->assertNotNull(app(FollowupService::class)->remSampai());
    }

    public function test_follow_up_ke2_dijadwalkan_bila_dinyalakan(): void
    {
        $this->setel(['mode' => FollowupService::MODE_OTOMATIS, 'ke2' => true]);
        $c = $this->chatDilepas();
        $this->jawabAi(true);

        $this->artisan('crm:followup')->assertSuccessful();

        $ke2 = CrmFollowup::where('conversation_id', $c->id)->where('ke', 2)->firstOrFail();
        $this->assertSame(CrmFollowup::ANTRE, $ke2->status);
        $this->assertTrue($ke2->jadwal_at->isSameDay(now()->addDays(4)));
    }

    public function test_nonaktif_tidak_menjadwalkan(): void
    {
        $this->setel([], false);
        $this->chatDilepas();

        $this->assertSame(0, CrmFollowup::count());
    }

    public function test_layar_follow_up_tampil_dan_simpan(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $this->chatDilepas();

        $this->actingAs($admin)->get(route('crm.agen.followup.index'))->assertOk()->assertSee('Follow-up AI');
        $this->actingAs($admin)->post(route('crm.agen.followup.simpan'), ['aktif' => 1, 'mode' => 'otomatis', 'ke2' => 0])->assertRedirect();

        $this->assertSame(FollowupService::MODE_OTOMATIS, app(FollowupService::class)->mode());
    }
}
