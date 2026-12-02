<?php

namespace Tests\Feature\CRM;

use App\Models\CrmSetting;
use App\Models\TelegramSetting;
use App\Models\User;
use App\Modules\CRM\Models\CrmConversation;
use App\Modules\CRM\Models\CrmMessage;
use App\Modules\CRM\Services\WahaHealthService;
use App\Modules\CRM\Support\CrmRuntimeConfig;
use App\Modules\CRM\Support\PeranWaha;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Alarm "nomor utama tuli" — sesi WORKING tapi pesan masuk berhenti (1–2 Des 2026).
 * Status sesi saja tidak pernah menangkapnya; gejalanya hanya sepi di jam kerja.
 */
class WahaTuliTest extends TestCase
{
    use RefreshDatabase;

    private CrmConversation $chat;

    protected function setUp(): void
    {
        parent::setUp();

        CrmRuntimeConfig::forget();
        Http::preventStrayRequests();
        config(['crm.dry_run' => false, 'crm.store_open_hour' => 8, 'crm.store_close_hour' => 16, 'crm.waha.tuli_menit' => 150]);

        CrmSetting::for('waha')->forceFill([
            'is_enabled' => true,
            'api_key'    => 'kunci-waha',
            'base_url'   => 'http://127.0.0.1:3000',
            'config'     => ['sesi' => [
                'utama'      => ['session' => 'utama', 'last_status' => 'WORKING', 'pernah_tertaut' => true],
                'notifikasi' => ['session' => 'notifikasi'],
            ]],
        ])->save();

        TelegramSetting::create(['bot_token' => 'token-uji', 'admin_chat_id' => '111', 'is_active' => true]);

        $this->chat = CrmConversation::create([
            'channel'     => CrmConversation::KANAL_CERMIN,
            'contact_key' => '628111111111',
            'status'      => CrmConversation::STATUS_AKTIF,
        ]);

        Http::fake([
            '*/api/sessions/utama' => Http::response(['status' => 'WORKING']),
            'api.telegram.org/*'   => Http::response(['ok' => true]),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pesanMasuk(string $waktu, ?CrmConversation $chat = null): void
    {
        Carbon::setTestNow($waktu);
        CrmMessage::create([
            'conversation_id' => ($chat ?? $this->chat)->id, 'direction' => CrmMessage::MASUK,
            'message_type' => 'text', 'content' => 'halo', 'sent_at' => now(),
        ]);
    }

    private function periksaPada(string $waktu): void
    {
        Carbon::setTestNow($waktu);
        app(WahaHealthService::class)->periksa(PeranWaha::UTAMA);
    }

    private function jumlahTelegram(string $kata): int
    {
        return Http::recorded(fn ($r) => str_contains($r->url(), 'sendMessage')
            && str_contains((string) ($r['text'] ?? ''), $kata))->count();
    }

    public function test_sepi_lewat_ambang_di_jam_kerja_memperingatkan_sekali(): void
    {
        $this->pesanMasuk('2026-12-01 08:00:00'); // Selasa

        $this->periksaPada('2026-12-01 10:00:00'); // 120 menit — belum
        $this->assertSame(0, $this->jumlahTelegram('tuli'));

        $this->periksaPada('2026-12-01 10:40:00'); // 160 menit
        $this->periksaPada('2026-12-01 11:40:00'); // masih sepi — jangan diulang
        $this->assertSame(1, $this->jumlahTelegram('tuli'));
    }

    public function test_pesan_masuk_lagi_dikabarkan_dan_alarm_bisa_berbunyi_lagi(): void
    {
        $this->pesanMasuk('2026-12-01 08:00:00');
        $this->periksaPada('2026-12-01 10:40:00');

        $this->pesanMasuk('2026-12-01 11:00:00');
        $this->periksaPada('2026-12-01 11:05:00');
        $this->assertSame(1, $this->jumlahTelegram('mengalir lagi'));
        $this->assertNull(CrmSetting::for('waha')->sesi('utama')['tuli_dikabari_at'] ?? null);

        $this->periksaPada('2026-12-01 13:40:00'); // sepi lagi 160 menit
        $this->assertSame(2, $this->jumlahTelegram('tuli'));
    }

    /** Sabtu 15:00 → Senin 08:30: hanya 60 + 30 menit jam kerja; malam & Minggu tidak dihitung. */
    public function test_jam_tutup_dan_minggu_tidak_dihitung(): void
    {
        $this->pesanMasuk('2026-11-28 15:00:00');
        $this->periksaPada('2026-11-30 08:30:00');

        $this->assertSame(0, $this->jumlahTelegram('tuli'));
        $this->assertSame(90, WahaHealthService::menitJamKerja(
            Carbon::parse('2026-11-28 15:00:00'), Carbon::parse('2026-11-30 08:30:00')));
    }

    /** Hanya thread cermin WAHA yang dihitung — pesan Shopee/WA resmi tidak membuktikan WAHA hidup. */
    public function test_pesan_kanal_lain_tidak_menutupi_sepi(): void
    {
        $this->pesanMasuk('2026-12-01 08:00:00');

        $lain = CrmConversation::create([
            'channel' => 'shopee', 'contact_key' => 'pembeli1', 'status' => CrmConversation::STATUS_AKTIF,
        ]);
        $this->pesanMasuk('2026-12-01 10:30:00', $lain);

        $this->periksaPada('2026-12-01 10:40:00');
        $this->assertSame(1, $this->jumlahTelegram('tuli'));
    }

    public function test_ambang_nol_mematikan_alarm(): void
    {
        config(['crm.waha.tuli_menit' => 0]);
        $this->pesanMasuk('2026-12-01 08:00:00');
        $this->periksaPada('2026-12-01 15:00:00');

        $this->assertSame(0, $this->jumlahTelegram('tuli'));
    }
}
