<?php

namespace Tests\Feature\CRM;

use App\Core\Inventory\Product;
use App\Models\User;
use App\Modules\Assistant\Services\ClaudeClient;
use App\Modules\Assistant\Services\FakeClaudeClient;
use App\Modules\CRM\Agents\AgenPrompt;
use App\Modules\CRM\Agents\AgenTools;
use App\Modules\SDM\Models\NationalHoliday;
use App\Modules\Tasks\MejaKerja\Models\MejaKerjaPeran;
use Carbon\Carbon;
use App\Modules\CRM\Models\CrmAgent;
use App\Modules\CRM\Models\CrmAgentRun;
use App\Modules\CRM\Models\CrmAttachment;
use App\Modules\CRM\Models\CrmConversation;
use App\Modules\CRM\Models\CrmMessage;
use App\Modules\CRM\Models\CrmSaranAi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Karyawan virtual CS Shopee, mode saran: saran dibuat untuk chat Shopee yang belum dibalas,
 * tidak mengirim apa pun, dan Pakai / Abaikan admin tercatat untuk evaluasi.
 */
class SaranAiTest extends TestCase
{
    use RefreshDatabase;

    private FakeClaudeClient $claude;

    protected function setUp(): void
    {
        parent::setUp();
        $this->claude = new FakeClaudeClient();
        $this->app->instance(ClaudeClient::class, $this->claude);
        config(['crm.agen.saran_aktif' => true, 'crm.dry_run' => true]);
    }

    private function chat(string $isi = 'kak buka jam berapa?'): CrmConversation
    {
        $c = CrmConversation::findOrCreateFor('777', CrmConversation::KANAL_SHOPEE, '101');
        $this->pesan($c, CrmMessage::MASUK, $isi, now()->subMinutes(2));
        // Balasan otomatis Shopee sesudahnya bukan jawaban manusia.
        $this->pesan($c, CrmMessage::KELUAR, 'Selamat datang di Noud Acrylic Shop…', now()->subMinutes(2)->addSecond(), CrmMessage::SOURCE_SHOPEE_OTOMATIS);
        $c->forceFill(['last_inbound_at' => now()->subMinutes(2), 'last_outbound_at' => null])->save();

        return $c;
    }

    private function pesan(CrmConversation $c, string $arah, string $isi, $waktu, ?string $sumber = null): CrmMessage
    {
        return CrmMessage::create(['conversation_id' => $c->id, 'direction' => $arah, 'message_type' => 'text',
            'content' => $isi, 'source' => $sumber, 'sent_at' => $waktu]);
    }

    private function usul(string $butir, string $teks, string $lempar = 'tidak'): array
    {
        return FakeClaudeClient::panggilAlat('usulkan_balasan', ['butir' => $butir, 'teks' => $teks, 'lempar_ke' => $lempar, 'alasan' => 'uji']);
    }

    public function test_saran_dibuat_sekali_untuk_chat_shopee_yang_belum_dibalas(): void
    {
        $c = $this->chat();
        $this->claude->antrekan($this->usul('A7', 'Kami buka Senin–Sabtu jam 08.00–16.00 kak 🙏'));

        $this->artisan('crm:saran-ai')->assertSuccessful();

        $s = CrmSaranAi::firstOrFail();
        $this->assertSame([$c->id, 'A7', CrmSaranAi::BARU, null], [$s->conversation_id, $s->butir, $s->status, $s->lempar_ke]);
        $this->assertSame(CrmAgentRun::MODE_SARAN, $s->run->mode);
        $this->assertSame(0, CrmMessage::where('direction', CrmMessage::KELUAR)->whereNull('source')->count(), 'Saran tidak mengirim apa pun.');

        $muatan = $this->claude->diterima[0];
        $this->assertCount(1, $this->claude->diterima, 'Alat usulkan_balasan menutup giliran — tanpa putaran tambahan.');
        $this->assertSame('claude-haiku-5-5', $muatan['model']);
        $this->assertSame(['effort' => 'low'], $muatan['output_config']);
        $this->assertSame(['cek_stok', 'info_pesanan', 'deskripsi_produk', 'hitung_harga_custom', 'usulkan_balasan'], array_column($muatan['tools'], 'name'));
        $this->assertStringContainsString('Jl. Suren Raya No.25A', $muatan['system'][0]['text'], 'Pengetahuan = daftar tanya-jawab.');

        $this->artisan('crm:saran-ai')->assertSuccessful();
        $this->assertSame(1, CrmSaranAi::count(), 'Satu saran per pesan.');
        $this->assertCount(1, $this->claude->diterima);
    }

    public function test_tanpa_saklar_atau_sudah_dibalas_tidak_membuat_saran(): void
    {
        $c = $this->chat();
        config(['crm.agen.saran_aktif' => false]);
        $this->artisan('crm:saran-ai')->assertSuccessful();
        $this->assertSame(0, CrmSaranAi::count());

        config(['crm.agen.saran_aktif' => true]);
        $c->forceFill(['last_outbound_at' => now()->subMinute()])->save();
        $this->artisan('crm:saran-ai')->assertSuccessful();
        $this->assertSame(0, CrmSaranAi::count(), 'Sudah dibalas manusia.');
        $this->assertCount(0, $this->claude->diterima);
    }

    public function test_info_pesanan_membaca_pesanan_pembeli_dan_produk_desain(): void
    {
        $c = $this->chat('kak kapan dikirim?');
        $p = Product::create(['sku' => 'KS-K1-M1', 'name' => 'Kotak Saran', 'sale_type' => 'ready', 'base_unit' => 'pcs', 'base_price' => 1, 'is_active' => true, 'is_sellable' => true]);
        $o = DB::table('shopee_orders')->insertGetId(['env' => 'live', 'shop_id' => 101, 'order_sn' => '261031ABCDEFGH', 'buyer_user_id' => 777,
            'status' => 'READY_TO_SHIP', 'dibuat_shopee_at' => now()->subHour(), 'raw' => json_encode(['pay_time' => now()->subHour()->timestamp]),
            'created_at' => now(), 'updated_at' => now()]);
        DB::table('shopee_order_items')->insert(['shopee_order_id' => $o, 'item_id' => 1, 'sku' => 'KS-K1-M1', 'nama' => 'Kotak Saran', 'qty' => 1,
            'product_id' => $p->id, 'created_at' => now(), 'updated_at' => now()]);

        $this->claude->antrekan(FakeClaudeClient::panggilAlat('info_pesanan', []))
            ->antrekan($this->usul('A1', 'Pesanan kakak dikirim setelah desainnya disetujui ya kak.'));
        $this->artisan('crm:saran-ai')->assertSuccessful();

        $hasil = CrmSaranAi::firstOrFail()->run->jejak[0]['hasil'];
        $this->assertStringContainsString('261031ABCDEFGH', $hasil);
        $this->assertStringContainsString('butuh desain', $hasil);
        $this->assertStringContainsString('ready', $hasil);
    }

    /** Hasil alat info_pesanan untuk satu pesanan yang dibuat pada $dibuat. */
    private function infoPesanan(array $raw, string $status, $dibuat): string
    {
        $this->chat('kak kapan dikirim?');
        DB::table('shopee_orders')->insert(['env' => 'live', 'shop_id' => 101, 'order_sn' => '261105AAAAAAAA', 'buyer_user_id' => 777,
            'status' => $status, 'dibuat_shopee_at' => $dibuat, 'raw' => json_encode($raw), 'created_at' => now(), 'updated_at' => now()]);
        $this->claude->antrekan(FakeClaudeClient::panggilAlat('info_pesanan', []))->antrekan($this->usul('A1', 'baik kak'));
        $this->artisan('crm:saran-ai')->assertSuccessful();

        return CrmSaranAi::firstOrFail()->run->jejak[0]['hasil'];
    }

    public function test_info_pesanan_menandai_jam_12_dan_cod_bukan_belum_dibayar(): void
    {
        $this->travelTo(now()->setTime(13, 0));
        $hasil = $this->infoPesanan(['cod' => true], 'READY_TO_SHIP', now()->setTime(11, 9));

        $this->assertStringContainsString('dibuat ' . now()->format('d/m') . ' 11:09 (sebelum jam 12.00 hari ini)', $hasil);
        $this->assertStringContainsString('pembayaran COD', $hasil);
        $this->assertStringNotContainsString('belum dibayar', $hasil);
    }

    public function test_info_pesanan_setelah_jam_12_hari_sebelumnya_dan_belum_bayar(): void
    {
        $this->travelTo(now()->setTime(15, 0));
        $this->assertStringContainsString('setelah jam 12.00 hari ini', $this->infoPesanan(['pay_time' => now()->timestamp], 'READY_TO_SHIP', now()->setTime(12, 0)));

        CrmSaranAi::query()->delete();
        DB::table('shopee_orders')->delete();
        $this->assertStringContainsString('(hari sebelumnya) | pembayaran belum dibayar', $this->infoPesanan([], 'UNPAID', now()->subDay()));
    }

    public function test_tujuan_tersamar_tidak_dibaca_sebagai_luar_jawa(): void
    {
        $this->shopTokoLive();
        Http::fake(['*get_order_detail*' => Http::response(['response' => ['order_list' => [
            ['order_sn' => '261105AAAAAAAA', 'recipient_address' => ['state' => '****']],
        ]]])]);

        $hasil = $this->infoPesanan(['cod' => true], 'READY_TO_SHIP', now());

        $this->assertStringNotContainsString('LUAR JAWA', $hasil);
        $this->assertStringNotContainsString('tujuan', $hasil);
    }

    public function test_keterangan_menyebut_kapan_admin_aktif_melewati_minggu_dan_tanggal_merah(): void
    {
        // Sabtu 7 Nov 2026 setelah tutup → Minggu libur, Senin 9 Nov tanggal merah → Selasa 10 Nov.
        NationalHoliday::create(['tanggal' => '2026-11-09', 'nama' => 'Libur uji']);
        $this->travelTo(Carbon::parse('2026-11-07 17:00'));
        $teks = AgenPrompt::keterangan(null);
        $this->assertStringContainsString('Admin aktif lagi: ' . Carbon::parse('2026-11-10')->translatedFormat('l, d M') . ' jam 08.00', $teks);
        $this->assertStringNotContainsString('toko libur', $teks);

        // Minggu pagi di jam buka: tetap libur.
        $this->travelTo(Carbon::parse('2026-11-08 10:00'));
        $teks = AgenPrompt::keterangan(null);
        $this->assertStringContainsString('Hari ini toko libur', $teks);
        $this->assertStringContainsString('Admin aktif lagi: ' . Carbon::parse('2026-11-10')->translatedFormat('l, d M'), $teks);

        // Sebelum buka di hari kerja: hari yang sama.
        $this->travelTo(Carbon::parse('2026-11-10 06:00'));
        $this->assertStringContainsString('Admin aktif lagi: ' . Carbon::parse('2026-11-10')->translatedFormat('l, d M'), AgenPrompt::keterangan(null));

        // Jam kerja: admin aktif, tanpa jadwal.
        $this->travelTo(Carbon::parse('2026-11-10 10:00'));
        $teks = AgenPrompt::keterangan(null);
        $this->assertStringContainsString('Admin sedang aktif sekarang', $teks);
        $this->assertStringNotContainsString('Admin aktif lagi', $teks);
    }

    public function test_saran_hilang_setelah_dibalas_dari_seller_centre(): void
    {
        $c = $this->chat();
        $m = $c->messages()->where('direction', CrmMessage::MASUK)->firstOrFail();
        $s = CrmSaranAi::create(['conversation_id' => $c->id, 'untuk_message_id' => $m->id, 'teks' => 'baik kak', 'status' => CrmSaranAi::BARU]);
        $layanan = app(\App\Modules\CRM\Services\SaranAiService::class);

        $this->assertTrue($layanan->berlaku($c)->is($s), 'Belum dibalas: tetap tampil.');

        $c->forceFill(['last_outbound_at' => now()])->save();
        $this->assertNull($layanan->berlaku($c->fresh()));
        $this->assertSame(CrmSaranAi::KEDALUWARSA, $s->fresh()->status);
    }

    public function test_pakai_saran_dari_erp_tetap_tercatat_walau_balasan_sudah_terkirim(): void
    {
        $c = $this->chat();
        $m = $c->messages()->where('direction', CrmMessage::MASUK)->firstOrFail();
        $s = CrmSaranAi::create(['conversation_id' => $c->id, 'untuk_message_id' => $m->id, 'teks' => 'baik kak', 'status' => CrmSaranAi::BARU]);
        $c->forceFill(['last_outbound_at' => now()])->save();

        app(\App\Modules\CRM\Services\SaranAiService::class)->catatBalasan($c->fresh(), $s->id, 'baik kak', null);

        $this->assertSame(CrmSaranAi::DIPAKAI, $s->fresh()->status);
    }

    private function modeKirim(string $mode): void
    {
        CrmAgent::where('kode', CrmAgent::CS_SHOPEE)->update(['kirim_otomatis' => $mode]);
    }

    private function pesanAi(): \Illuminate\Support\Collection
    {
        return CrmMessage::where('source', CrmMessage::SOURCE_AI)->get();
    }

    public function test_luar_jam_mode_otomatis_jawaban_dikirim_sendiri(): void
    {
        $this->travelTo(Carbon::parse('2026-11-10 20:00')); // Selasa malam
        $this->modeKirim(CrmAgent::KIRIM_OTOMATIS);
        $c = $this->chat();
        $this->claude->antrekan($this->usul('A7', 'Kami buka Senin–Sabtu jam 08.00–16.00 kak 🙏'));

        $this->artisan('crm:saran-ai')->assertSuccessful();

        $s = CrmSaranAi::firstOrFail();
        $this->assertSame([CrmSaranAi::DIPAKAI, CrmSaranAi::OTO_TERKIRIM, false], [$s->status, $s->otomatis, $s->diubah]);
        $this->assertSame(['Kami buka Senin–Sabtu jam 08.00–16.00 kak 🙏'], $this->pesanAi()->pluck('content')->all());
        $this->assertSame(0, (int) $c->fresh()->unread_count, 'Sudah terjawab AI.');
        $this->assertNull(app(\App\Modules\CRM\Services\SaranAiService::class)->berlaku($c->fresh()), 'Saran tidak tampil lagi.');
    }

    public function test_luar_jam_lemparan_tanpa_teks_diberi_kabar_admin_aktif_dan_tetap_belum_dibaca(): void
    {
        NationalHoliday::create(['tanggal' => '2026-11-09', 'nama' => 'Libur uji']);
        $this->travelTo(Carbon::parse('2026-11-08 10:00')); // Minggu, besoknya tanggal merah
        $this->modeKirim(CrmAgent::KIRIM_OTOMATIS);
        $c = $this->chat('kak barangnya pecah');
        $this->claude->antrekan($this->usul('G1', '', 'admin'));

        $this->artisan('crm:saran-ai')->assertSuccessful();

        $teks = $this->pesanAi()->first()?->content;
        $this->assertStringContainsString('admin aktif lagi ' . Carbon::parse('2026-11-10')->translatedFormat('l, d M') . ' jam 08.00', (string) $teks);
        $this->assertSame(CrmSaranAi::OTO_TERKIRIM, CrmSaranAi::firstOrFail()->otomatis);
        $this->assertNotNull($c->fresh()->menunggu_admin_at, 'Lemparan masih menunggu admin.');
        $this->assertTrue($c->fresh()->perluDibaca());
    }

    public function test_tanda_menunggu_admin_bertahan_sampai_dibalas_orang(): void
    {
        $this->travelTo(Carbon::parse('2026-11-17 20:10')); // Selasa malam
        $this->modeKirim(CrmAgent::KIRIM_OTOMATIS);
        $admin = User::factory()->create();
        $c = $this->chat('rencananya 20 box jika ada');
        $c->forceFill(['owner_user_id' => $admin->id])->save();
        $this->claude->antrekan($this->usul('B4', 'untuk 20 pcs saya teruskan ke admin gudang ya kak', 'admin'));
        $this->artisan('crm:saran-ai')->assertSuccessful();
        $this->assertNotNull($c->fresh()->menunggu_admin_at);

        // Pembeli menulis lagi — chat milik manusia: kabar offline sudah sekali, AI diam (2 Des 2026).
        $this->travelTo(now()->addMinutes(18));
        $this->pesan($c, CrmMessage::MASUK, 'Baik ka terima kasih', now()->subMinute());
        $c->forceFill(['last_inbound_at' => now()->subMinute()])->save();
        $this->claude->antrekan($this->usul('I1', 'sama-sama kak 🙏'));
        $this->artisan('crm:saran-ai')->assertSuccessful();
        $this->assertCount(1, $this->pesanAi());
        $c->refresh();
        $this->assertNotNull($c->menunggu_admin_at, 'Tetap menunggu admin.');
        $this->assertSame(1, \App\Modules\CRM\Support\BelumDibaca::untuk($admin), 'Tetap terhitung di lencana pemegang.');

        // Admin membalas dari ERP → tanda hilang.
        $this->travelTo(Carbon::parse('2026-11-18 08:05'));
        $hasil = app(\App\Modules\CRM\Services\CrmReplyService::class)->balas($c, 'stok 20 ready kak', $admin->id);
        $this->assertTrue($hasil['success'], (string) ($hasil['error'] ?? ''));
        $this->assertNull($c->fresh()->menunggu_admin_at);
        $this->assertSame(0, \App\Modules\CRM\Support\BelumDibaca::untuk($admin));
    }

    public function test_kabar_admin_aktif_cukup_sekali_semalam(): void
    {
        $this->travelTo(Carbon::parse('2026-11-14 22:00')); // Sabtu malam, besok Minggu
        $this->modeKirim(CrmAgent::KIRIM_OTOMATIS);
        $c = $this->chat('🙋 Pembeli memilih: Chat dengan Penjual');
        $this->claude->antrekan($this->usul('A8', '', 'admin'));
        $this->artisan('crm:saran-ai')->assertSuccessful();
        $this->assertCount(1, $this->pesanAi());

        // Pembeli mengetik lagi Minggu pagi — masih "malam" yang sama sejak Sabtu 16.00.
        $this->travelTo(Carbon::parse('2026-11-15 07:00'));
        $this->assertStringContainsString('SUDAH kami sampaikan', \App\Modules\CRM\Agents\AgenPrompt::keterangan($c->fresh()));
        $this->pesan($c, CrmMessage::MASUK, 'halo kak?', now()->subMinutes(2));
        $c->forceFill(['last_inbound_at' => now()->subMinutes(2)])->save();
        $this->claude->antrekan($this->usul('A8', 'Pesan kakak sudah kami terima 🙏 admin aktif lagi Senin', 'admin'));
        $this->artisan('crm:saran-ai')->assertSuccessful();
        $this->assertCount(1, $this->pesanAi(), 'Kabar admin aktif tidak dikirim dua kali.');

        // Malam berikutnya (setelah hari kerja) kabar boleh dikirim lagi.
        $this->travelTo(Carbon::parse('2026-11-16 17:00'));
        $this->assertStringNotContainsString('SUDAH kami sampaikan', \App\Modules\CRM\Agents\AgenPrompt::keterangan($c->fresh()));
    }

    public function test_mode_penuh_membalas_di_jam_kerja(): void
    {
        $this->travelTo(Carbon::parse('2026-11-10 10:00')); // Selasa jam kerja
        $this->modeKirim(CrmAgent::KIRIM_PENUH);
        $this->chat();
        $this->claude->antrekan($this->usul('A7', 'buka jam 8 kak'));
        $this->artisan('crm:saran-ai')->assertSuccessful();

        $this->assertSame(['buka jam 8 kak'], $this->pesanAi()->pluck('content')->all());
        $this->assertSame(CrmSaranAi::OTO_TERKIRIM, CrmSaranAi::firstOrFail()->otomatis);
    }

    public function test_mode_penuh_mundur_bila_manusia_membalas_dua_jam_terakhir(): void
    {
        $this->travelTo(Carbon::parse('2026-11-10 10:00'));
        $this->modeKirim(CrmAgent::KIRIM_PENUH);
        $c = CrmConversation::findOrCreateFor('777', CrmConversation::KANAL_SHOPEE, '101');
        $this->pesan($c, CrmMessage::KELUAR, 'desainnya begini ya kak', now()->subMinutes(90), CrmMessage::SOURCE_SELLER_CENTRE);
        $this->pesan($c, CrmMessage::MASUK, 'kak buka jam berapa?', now()->subMinutes(2));
        $c->forceFill(['last_inbound_at' => now()->subMinutes(2), 'last_outbound_at' => now()->subMinutes(90)])->save();
        $this->claude->antrekan($this->usul('A7', 'buka jam 8 kak'));
        $this->artisan('crm:saran-ai')->assertSuccessful();

        $this->assertCount(0, $this->pesanAi(), 'Admin sedang memegang chat ini.');
        $this->assertSame([CrmSaranAi::BARU, null], [CrmSaranAi::firstOrFail()->status, CrmSaranAi::firstOrFail()->otomatis]);
    }

    /**
     * Serahkan ke AI (keputusan owner 3 Des 2026): admin mengoper chat ke AI di jam kerja, kanal
     * bermode Otomatis. Pesan yang menumpuk dijawab walau balasan admin baru 20 menit lalu dan
     * pesannya sudah lewat 1 jam; begitu dioper lagi ke orang, AI kembali diam.
     */
    public function test_chat_diserahkan_ke_ai_dibalas_di_jam_kerja_sampai_dioper_lagi(): void
    {
        $this->travelTo(Carbon::parse('2026-11-10 10:00')); // Selasa jam kerja
        $this->modeKirim(CrmAgent::KIRIM_OTOMATIS);
        $admin = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $c = CrmConversation::findOrCreateFor('777', CrmConversation::KANAL_SHOPEE, '101');
        $this->pesan($c, CrmMessage::KELUAR, 'iya kak ukurannya sama', now()->subMinutes(90), CrmMessage::SOURCE_SELLER_CENTRE);
        $this->pesan($c, CrmMessage::MASUK, 'kalau packing double bubble wrap bisa kak?', now()->subMinutes(80));
        $c->forceFill(['owner_user_id' => $admin->id, 'last_inbound_at' => now()->subMinutes(80),
            'last_outbound_at' => now()->subMinutes(90)])->save();
        $this->claude->antrekan($this->usul('F1', 'bisa kak'));
        $this->artisan('crm:saran-ai')->assertSuccessful();
        $this->assertCount(0, $this->pesanAi(), 'Chat milik admin di jam kerja: AI diam.');

        $this->travelTo(now()->addMinutes(5));
        $this->actingAs($admin)->post(route('crm.inbox.oper', $c->id), ['owner_user_id' => ''])->assertRedirect();
        $c->refresh();
        $this->assertNull($c->owner_user_id);
        $this->assertNotNull($c->ai_diserahkan_at);
        $this->assertNull(CrmSaranAi::firstOrFail()->untuk_message_id, 'Saran lama dilepas supaya dibuat ulang.');

        $this->claude->antrekan($this->usul('F1', 'bisa kak, sudah kami catat double bubble wrap ya 🙏'));
        $this->artisan('crm:saran-ai')->assertSuccessful();
        $this->assertSame(['bisa kak, sudah kami catat double bubble wrap ya 🙏'], $this->pesanAi()->pluck('content')->all());

        // Pesan berikutnya di jam kerja tetap dijawab AI.
        $this->travelTo(now()->addMinutes(10));
        $this->pesan($c, CrmMessage::MASUK, 'makasih kak', now()->subMinute());
        $c->forceFill(['last_inbound_at' => now()->subMinute(), 'last_outbound_at' => now()->subMinutes(9)])->save();
        $this->claude->antrekan($this->usul('I1', 'sama-sama kak 🙏'));
        $this->artisan('crm:saran-ai')->assertSuccessful();
        $this->assertCount(2, $this->pesanAi());

        // Dioper lagi ke admin → penyerahan gugur, AI diam lagi.
        $this->actingAs($admin)->post(route('crm.inbox.oper', $c->id), ['owner_user_id' => $admin->id]);
        $this->assertNull($c->fresh()->ai_diserahkan_at);
        $this->travelTo(now()->addMinutes(10));
        $this->pesan($c, CrmMessage::MASUK, 'kak satu lagi', now()->subMinute());
        $c->forceFill(['last_inbound_at' => now()->subMinute()])->save();
        $this->claude->antrekan($this->usul('A7', 'iya kak?'));
        $this->artisan('crm:saran-ai')->assertSuccessful();
        $this->assertCount(2, $this->pesanAi());
    }

    public function test_luar_jam_balasan_sore_tidak_menghalangi_ai(): void
    {
        $this->travelTo(Carbon::parse('2026-11-10 16:20')); // Selasa, toko tutup 16.00
        $this->modeKirim(CrmAgent::KIRIM_OTOMATIS);
        $c = CrmConversation::findOrCreateFor('777', CrmConversation::KANAL_SHOPEE, '101');
        $this->pesan($c, CrmMessage::KELUAR, 'baik kak saya cek', now()->subMinutes(50), CrmMessage::SOURCE_SELLER_CENTRE);
        $this->pesan($c, CrmMessage::MASUK, 'kak buka jam berapa?', now()->subMinutes(2));
        $c->forceFill(['last_inbound_at' => now()->subMinutes(2), 'last_outbound_at' => now()->subMinutes(50)])->save();
        $this->claude->antrekan($this->usul('A7', 'buka jam 8 kak'));
        $this->artisan('crm:saran-ai')->assertSuccessful();

        $this->assertSame(['buka jam 8 kak'], $this->pesanAi()->pluck('content')->all(), 'Balasan 15.30 dari jam kerja.');
    }

    public function test_luar_jam_ai_mundur_satu_jam_bila_orang_membalas_malam_itu(): void
    {
        $this->travelTo(Carbon::parse('2026-11-10 20:00'));
        $this->modeKirim(CrmAgent::KIRIM_OTOMATIS);
        $c = CrmConversation::findOrCreateFor('777', CrmConversation::KANAL_SHOPEE, '101');
        $this->pesan($c, CrmMessage::KELUAR, 'iya kak', now()->subMinutes(30), CrmMessage::SOURCE_SELLER_CENTRE);
        $this->pesan($c, CrmMessage::MASUK, 'kak buka jam berapa?', now()->subMinutes(2));
        $c->forceFill(['last_inbound_at' => now()->subMinutes(2), 'last_outbound_at' => now()->subMinutes(30)])->save();
        $this->claude->antrekan($this->usul('A7', 'buka jam 8 kak'));
        $this->artisan('crm:saran-ai')->assertSuccessful();
        $this->assertCount(0, $this->pesanAi(), 'Owner sedang membalas malam ini.');

        $this->travelTo(now()->addMinutes(40)); // balasan orang kini 70 menit lalu
        $this->pesan($c, CrmMessage::MASUK, 'halo kak?', now()->subMinutes(2));
        $c->forceFill(['last_inbound_at' => now()->subMinutes(2)])->save();
        $this->claude->antrekan($this->usul('A7', 'buka jam 8 kak'));
        $this->artisan('crm:saran-ai')->assertSuccessful();
        $this->assertCount(1, $this->pesanAi(), 'Lewat 1 jam: AI mengambil alih.');
    }

    public function test_luar_jam_chat_dipegang_lemparan_cukup_info_sekali_jawaban_tetap_dijawab(): void
    {
        $this->travelTo(Carbon::parse('2026-11-10 20:00'));
        $this->modeKirim(CrmAgent::KIRIM_OTOMATIS);
        $owner = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        MejaKerjaPeran::create(['peran' => 'owner', 'user_id' => $owner->id, 'urutan' => 1]);
        $c = $this->chat('jadi berapa kak yang 20x30?');
        $c->forceFill(['owner_user_id' => $owner->id])->save();
        $this->claude->antrekan($this->usul('D1', 'saya teruskan ke admin produksi ya kak', 'owner'));
        $this->artisan('crm:saran-ai')->assertSuccessful();

        $kirim = $this->pesanAi()->pluck('content')->all();
        $this->assertCount(1, $kirim);
        $this->assertStringContainsString('admin aktif lagi', $kirim[0]);
        $this->assertStringNotContainsString('teruskan', $kirim[0], 'Tidak dilempar lagi.');
        $this->assertNotNull($c->fresh()->menunggu_admin_at);
        $this->assertSame($owner->id, (int) $c->fresh()->owner_user_id);

        $this->travelTo(now()->addMinutes(10));
        $this->pesan($c, CrmMessage::MASUK, 'kak?', now()->subMinutes(2));
        $c->forceFill(['last_inbound_at' => now()->subMinutes(2)])->save();
        $this->claude->antrekan($this->usul('D1', 'saya teruskan ya kak', 'owner'));
        $this->artisan('crm:saran-ai')->assertSuccessful();
        $this->assertCount(1, $this->pesanAi(), 'Info cukup sekali semalam.');

        $this->travelTo(now()->addMinutes(10));
        $this->pesan($c, CrmMessage::MASUK, 'alamatnya dimana kak?', now()->subMinutes(2));
        $c->forceFill(['last_inbound_at' => now()->subMinutes(2)])->save();
        $this->claude->antrekan($this->usul('A6', 'di Semarang kak'));
        $this->artisan('crm:saran-ai')->assertSuccessful();
        $this->assertCount(1, $this->pesanAi(), 'Chat milik manusia: AI tidak menjawab, cukup kabar sekali (2 Des 2026).');
    }

    public function test_luar_jam_custom_chat_milik_manusia_hanya_kabar_offline(): void
    {
        $this->travelTo(Carbon::parse('2026-11-10 20:00'));
        $this->modeKirim(CrmAgent::KIRIM_OTOMATIS);
        $owner = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $c = $this->chat('bisa buat wadah plakat kak?');
        $c->forceFill(['owner_user_id' => $owner->id])->save();
        $this->claude->antrekan($this->usul('D1', 'bisa dicek kak, boleh kirim gambar contohnya? ukuran & tebalnya berapa kak?', 'owner'));
        $this->artisan('crm:saran-ai')->assertSuccessful();

        $kirim = $this->pesanAi()->pluck('content')->all();
        $this->assertCount(1, $kirim);
        $this->assertStringContainsString('sedang offline', $kirim[0], 'Profiling custom hanya untuk chat milik AI.');

        $this->travelTo(now()->addMinutes(10));
        $this->pesan($c, CrmMessage::MASUK, '30x15 cm, 3mm', now()->subMinutes(2));
        $c->forceFill(['last_inbound_at' => now()->subMinutes(2)])->save();
        $this->claude->antrekan($this->usul('D1', 'jumlahnya berapa kak?', 'owner'));
        $this->artisan('crm:saran-ai')->assertSuccessful();
        $this->assertCount(1, $this->pesanAi(), 'Kabar tidak diulang, AI tidak bertanya.');
    }

    public function test_jam_kerja_lemparan_ke_chat_dipegang_tidak_jadi_saran(): void
    {
        $this->travelTo(Carbon::parse('2026-11-10 10:00'));
        $admin = User::factory()->create();
        $c = $this->chat('bisa custom kak?');
        $c->forceFill(['owner_user_id' => $admin->id])->save();
        $this->claude->antrekan($this->usul('D1', 'saya teruskan ke admin produksi ya kak', 'owner'));
        $this->artisan('crm:saran-ai')->assertSuccessful();

        $this->assertSame(CrmSaranAi::TAK_PERLU, CrmSaranAi::firstOrFail()->status);
        $this->assertNull(app(\App\Modules\CRM\Services\SaranAiService::class)->berlaku($c->fresh()));
    }

    public function test_mode_penuh_lemparan_jam_kerja_kalimat_penahan_sekali(): void
    {
        $this->travelTo(Carbon::parse('2026-11-10 10:00'));
        $this->modeKirim(CrmAgent::KIRIM_PENUH);
        $c = $this->chat('kak barangnya pecah');
        $this->claude->antrekan($this->usul('G1', '', 'admin'));
        $this->artisan('crm:saran-ai')->assertSuccessful();
        $this->assertSame(['saya teruskan ke admin yang menangani ya kak, ditunggu sebentar 🙏'], $this->pesanAi()->pluck('content')->all());
        $this->assertNotNull($c->fresh()->menunggu_admin_at, 'Masih menunggu admin.');

        $this->travelTo(now()->addMinutes(5));
        $this->pesan($c, CrmMessage::MASUK, 'halo kak?', now()->subMinutes(2));
        $c->forceFill(['last_inbound_at' => now()->subMinutes(2)])->save();
        $this->claude->antrekan($this->usul('G1', 'sudah saya teruskan ya kak 🙏', 'admin'));
        $this->artisan('crm:saran-ai')->assertSuccessful();
        $this->assertCount(1, $this->pesanAi(), 'Kalimat penahan tidak diulang.');
    }

    public function test_lemparan_tanpa_jam_tidak_dihitung_kabar(): void
    {
        $this->travelTo(Carbon::parse('2026-11-16 05:19')); // Senin subuh
        $this->modeKirim(CrmAgent::KIRIM_OTOMATIS);
        $c = $this->chat('saya mau beli 30 kak');
        $this->claude->antrekan($this->usul('B4', 'baik kak, untuk 30 pcs kami cek dulu ya', 'admin'));
        $this->artisan('crm:saran-ai')->assertSuccessful();
        $this->assertFalse(\App\Modules\CRM\Agents\AgenPrompt::kabarJamSudahDisampaikan($c->id), 'Belum menyebut jam.');

        CrmSaranAi::query()->update(['teks_terkirim' => 'saya teruskan ke admin gudang ya kak, mulai kerja Senin, 16 Nov jam 08.00 🙏']);
        $this->assertTrue(\App\Modules\CRM\Agents\AgenPrompt::kabarJamSudahDisampaikan($c->id));
    }

    public function test_pengetahuan_menyebut_admin_per_bagian_tanpa_segera(): void
    {
        $isi = file_get_contents(resource_path('agen/cs-shopee-pengetahuan.md'));
        foreach (['admin gudang', 'admin produksi', 'admin desain', 'admin keuangan'] as $bagian) {
            $this->assertStringContainsString($bagian, $isi);
        }
        $this->assertStringNotContainsString('admin segera membalas 🙏"', $isi);
    }

    public function test_awal_luar_jam_melewati_hari_libur(): void
    {
        $p = \App\Modules\CRM\Agents\AgenPrompt::class;
        $this->assertSame('2026-11-14 16:00', $p::awalLuarJam(Carbon::parse('2026-11-14 22:00'))->format('Y-m-d H:i'));
        $this->assertSame('2026-11-14 16:00', $p::awalLuarJam(Carbon::parse('2026-11-15 12:00'))->format('Y-m-d H:i'));
        $this->assertSame('2026-11-14 16:00', $p::awalLuarJam(Carbon::parse('2026-11-16 06:00'))->format('Y-m-d H:i'));
        $this->assertSame('2026-11-16 16:00', $p::awalLuarJam(Carbon::parse('2026-11-17 05:00'))->format('Y-m-d H:i'));
    }

    public function test_jam_kerja_dan_istirahat_siang_tidak_dikirim_otomatis(): void
    {
        $this->modeKirim(CrmAgent::KIRIM_OTOMATIS);
        foreach (['2026-11-10 09:00', '2026-11-10 12:00', '2026-11-10 15:59'] as $i => $saat) {
            $this->travelTo(Carbon::parse($saat));
            CrmMessage::query()->delete();
            $c = $this->chat('tanya ' . $i);
            $this->claude->antrekan($this->usul('A7', 'buka jam 8 kak'));
            $this->artisan('crm:saran-ai')->assertSuccessful();
            $this->assertCount(0, $this->pesanAi(), "Jam kerja ($saat): admin yang membalas.");
            $this->assertSame(CrmSaranAi::BARU, CrmSaranAi::where('conversation_id', $c->id)->latest('id')->first()->status);
        }
    }

    public function test_mode_bayangan_menandai_tanpa_mengirim_dan_mode_mati_diam(): void
    {
        $this->travelTo(Carbon::parse('2026-11-10 21:00'));
        $this->modeKirim(CrmAgent::KIRIM_BAYANGAN);
        $c = $this->chat();
        $this->claude->antrekan($this->usul('A7', 'buka jam 8 kak'));
        $this->artisan('crm:saran-ai')->assertSuccessful();
        $s = CrmSaranAi::firstOrFail();
        $this->assertSame([CrmSaranAi::BARU, CrmSaranAi::OTO_BAYANGAN], [$s->status, $s->otomatis]);
        $this->assertCount(0, $this->pesanAi());

        CrmSaranAi::query()->delete();
        $this->modeKirim(CrmAgent::KIRIM_MATI);
        $this->claude->antrekan($this->usul('A7', 'buka jam 8 kak'));
        $this->artisan('crm:saran-ai')->assertSuccessful();
        $this->assertNull(CrmSaranAi::firstOrFail()->otomatis);
        $this->assertCount(0, $this->pesanAi());
    }

    public function test_pesan_basi_tidak_dijawab_otomatis(): void
    {
        $this->travelTo(Carbon::parse('2026-11-10 22:00'));
        $this->modeKirim(CrmAgent::KIRIM_OTOMATIS);
        $c = $this->chat();
        $c->messages()->update(['sent_at' => now()->subMinutes(90)]);
        $c->forceFill(['last_inbound_at' => now()->subMinutes(90)])->save();
        $this->claude->antrekan($this->usul('A7', 'buka jam 8 kak'));

        $this->artisan('crm:saran-ai')->assertSuccessful();

        $this->assertSame(CrmSaranAi::BARU, CrmSaranAi::firstOrFail()->status, 'Tetap jadi saran untuk admin.');
        $this->assertCount(0, $this->pesanAi());
    }

    /** @return array{0:User,1:User} [admin layanan, admin desain] */
    private function duaMeja(): array
    {
        $layanan = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $desain  = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        MejaKerjaPeran::create(['peran' => 'layanan', 'user_id' => $layanan->id, 'urutan' => 1]);
        MejaKerjaPeran::create(['peran' => 'desain', 'user_id' => $desain->id, 'urutan' => 1]);

        return [$layanan, $desain];
    }

    public function test_masalah_desain_pindah_ke_admin_desain_masalah_lain_ke_admin_layanan(): void
    {
        [$layanan, $desain] = $this->duaMeja();
        $c = $this->chat('tulisannya mau diganti kak');
        $c->forceFill(['owner_user_id' => $layanan->id])->save();

        $this->claude->antrekan($this->usul('C1', 'baik kak', 'desain'));
        $this->artisan('crm:saran-ai')->assertSuccessful();
        $this->assertSame($desain->id, (int) $c->fresh()->owner_user_id);
        $this->assertGreaterThanOrEqual(1, $c->fresh()->unread_count);

        $this->pesan($c, CrmMessage::MASUK, 'barang saya pecah kak', now()->subMinute());
        $c->forceFill(['last_inbound_at' => now()->subMinute()])->save();
        $this->claude->antrekan($this->usul('G1', 'mohon maaf kak', 'admin'));
        $this->artisan('crm:saran-ai')->assertSuccessful();
        $this->assertSame($layanan->id, (int) $c->fresh()->owner_user_id);
    }

    public function test_produk_custom_pindah_ke_owner_dan_tetap_di_owner(): void
    {
        [$layanan] = $this->duaMeja();
        $owner = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        MejaKerjaPeran::create(['peran' => 'owner', 'user_id' => $owner->id, 'urutan' => 1]);
        $c = $this->chat('bisa ukuran 20x30 kak?');
        $c->forceFill(['owner_user_id' => $layanan->id])->save();

        $this->claude->antrekan($this->usul('D1', 'kami tanyakan dulu ya kak', 'owner'));
        $this->artisan('crm:saran-ai')->assertSuccessful();
        $this->assertSame($owner->id, (int) $c->fresh()->owner_user_id);

        $this->pesan($c, CrmMessage::MASUK, 'kapan dikirim kak', now()->subMinute());
        $c->forceFill(['last_inbound_at' => now()->subMinute()])->save();
        $this->claude->antrekan($this->usul('-', 'bentar ya kak', 'admin'));
        $this->artisan('crm:saran-ai')->assertSuccessful();
        $this->assertSame($owner->id, (int) $c->fresh()->owner_user_id, 'Chat yang dipegang owner dioper manual oleh owner.');
    }

    public function test_jawaban_ai_tanpa_lempar_dan_chat_owner_tidak_digeser(): void
    {
        [$layanan] = $this->duaMeja();
        $owner = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $c = $this->chat('tulisannya mau diganti kak');
        $c->forceFill(['owner_user_id' => $owner->id])->save();

        $this->claude->antrekan($this->usul('C1', 'baik kak', 'desain'));
        $this->artisan('crm:saran-ai')->assertSuccessful();
        $this->assertSame($owner->id, (int) $c->fresh()->owner_user_id, 'Dipegang di luar meja: tidak digeser.');

        $c2 = CrmConversation::findOrCreateFor('779', CrmConversation::KANAL_SHOPEE, '101');
        $this->pesan($c2, CrmMessage::MASUK, 'buka jam berapa?', now()->subMinutes(2));
        $c2->forceFill(['last_inbound_at' => now()->subMinutes(2), 'owner_user_id' => $layanan->id])->save();
        $this->claude->antrekan($this->usul('A7', 'jam 8 kak'));
        $this->artisan('crm:saran-ai')->assertSuccessful();
        $this->assertSame($layanan->id, (int) $c2->fresh()->owner_user_id, 'Bisa dijawab AI: tetap.');
    }

    public function test_meja_desain_kosong_chat_tetap_di_pemegang(): void
    {
        $layanan = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        MejaKerjaPeran::create(['peran' => 'layanan', 'user_id' => $layanan->id, 'urutan' => 1]);
        $c = $this->chat('tulisannya mau diganti kak');
        $c->forceFill(['owner_user_id' => $layanan->id])->save();

        $this->claude->antrekan($this->usul('C1', 'baik kak', 'desain'));
        $this->artisan('crm:saran-ai')->assertSuccessful();

        $this->assertSame($layanan->id, (int) $c->fresh()->owner_user_id);
        $this->assertSame('desain', CrmSaranAi::firstOrFail()->lempar_ke);
    }

    public function test_admin_desain_bisa_mengambil_chat_milik_admin_layanan(): void
    {
        [$layanan, $desain] = $this->duaMeja();
        $c = $this->chat();
        $c->forceFill(['owner_user_id' => $layanan->id])->save();

        $this->actingAs($desain)->get(route('crm.inbox.show', $c))->assertOk()->assertSee('Ambil chat ini');
        $this->actingAs($desain)->post(route('crm.inbox.oper', $c), ['owner_user_id' => $desain->id]);
        $this->assertSame($desain->id, (int) $c->fresh()->owner_user_id);
    }

    public function test_beli_offline_dijawab_bila_pembeli_bertanya(): void
    {
        $isi = file_get_contents(resource_path('agen/cs-shopee-pengetahuan.md'));

        $this->assertStringContainsString('## Siapa menangani bila tidak bisa dijawab AI', $isi);
        $this->assertStringContainsString('### A6b. Beli langsung / ambil offline di toko', $isi);
        $this->assertStringContainsString('istirahat 11.30–12.30', $isi);
        $this->assertStringContainsString('Pembeli yang bertanya sendiri soal beli langsung di toko: pakai A6b', $isi);
    }

    public function test_aturan_kirim_sebelum_jam_12_tertulis_di_pengetahuan(): void
    {
        $isi = file_get_contents(resource_path('agen/cs-shopee-pengetahuan.md'));

        $this->assertStringContainsString('tetap dikirim hari ini karena aturan Shopee', $isi);
        $this->assertStringContainsString('Memberi tahu admin aktif', $isi);

        $this->assertStringContainsString('pengiriman hari ini kak, untuk sampainya sesuai estimasi kurir pilihan ya kak', $isi);
        $this->assertStringContainsString('Ada produk pre-order: lempar ke admin', $isi);
    }

    public function test_jam_pesanan_shopee_tersimpan_dalam_zona_aplikasi(): void
    {
        $shop = $this->shopTokoLive();
        $ts = now()->setTime(11, 9, 0)->timestamp;

        $order = app(\App\Modules\Marketplace\Shopee\Services\ShopeePesananService::class)->simpan($shop,
            ['order_sn' => '261105BBBBBBBB', 'order_status' => 'READY_TO_SHIP', 'create_time' => $ts, 'update_time' => $ts]);

        $this->assertSame('11:09', $order->fresh()->dibuat_shopee_at->format('H:i'));
    }

    public function test_migrasi_meluruskan_jam_pesanan_lama_dan_aman_diulang(): void
    {
        $ts = now()->setTime(11, 9, 0)->timestamp;
        $id = DB::table('shopee_orders')->insertGetId(['env' => 'live', 'shop_id' => 101, 'order_sn' => '261105CCCCCCCC', 'status' => 'READY_TO_SHIP',
            'dibuat_shopee_at' => now()->setTime(4, 9, 0), 'raw' => json_encode(['create_time' => $ts, 'update_time' => $ts]), 'created_at' => now(), 'updated_at' => now()]);
        $migrasi = require database_path('migrations/2026_11_05_120000_perbaiki_jam_shopee_orders.php');

        $migrasi->up();
        $migrasi->up();

        $this->assertStringContainsString(' 11:09:00', (string) DB::table('shopee_orders')->where('id', $id)->value('dibuat_shopee_at'));
    }

    private function shopTokoLive(): \App\Modules\Marketplace\Shopee\Models\ShopeeShop
    {
        config(['services.shopee' => ['partner_id' => '1000001', 'partner_key' => 'kunci-uji', 'env' => 'live']]);

        return \App\Modules\Marketplace\Shopee\Models\ShopeeShop::create(['shop_id' => 101, 'env' => 'live', 'access_token' => 'a', 'refresh_token' => 'r',
            'access_expires_at' => now()->addHours(3), 'refresh_expires_at' => now()->addDays(20), 'terhubung_at' => now()]);
    }

    public function test_pesan_tak_perlu_dibalas_tidak_ditampilkan(): void
    {
        $c = $this->chat('oke kak makasih');
        $this->claude->antrekan($this->usul('I', ''));
        $this->artisan('crm:saran-ai')->assertSuccessful();

        $this->assertSame(CrmSaranAi::TAK_PERLU, CrmSaranAi::firstOrFail()->status);
        $admin = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $this->actingAs($admin)->getJson(route('crm.inbox.saran-ai', $c->id))->assertOk()->assertJson(['saran' => null]);
        $c->forceFill(['owner_user_id' => $admin->id])->save();   // kotak ketik hanya untuk chat berpemegang
        $this->actingAs($admin)->get(route('crm.inbox.show', $c->id))->assertOk()->assertSee('saranAiCrm', false)->assertSee('name="saran_ai"', false);
    }

    public function test_pakai_utuh_diubah_dan_abaikan_tercatat(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $c = $this->chat();
        $c->forceFill(['owner_user_id' => $admin->id])->save();
        $buat = fn () => CrmSaranAi::create(['conversation_id' => $c->id, 'butir' => 'A7', 'teks' => 'Kami buka jam 8 kak', 'status' => CrmSaranAi::BARU]);

        $s = $buat();
        $this->actingAs($admin)->getJson(route('crm.inbox.saran-ai', $c->id))->assertOk()->assertJsonPath('saran.id', $s->id);
        $this->actingAs($admin)->postJson(route('crm.inbox.balas', $c->id), ['teks' => 'Kami buka jam 8 kak', 'saran_ai' => $s->id])->assertOk();
        $s->refresh();
        $this->assertSame([CrmSaranAi::DIPAKAI, false, $admin->id], [$s->status, $s->diubah, $s->diputus_oleh]);

        $s = $buat();
        $this->actingAs($admin)->postJson(route('crm.inbox.balas', $c->id), ['teks' => 'Kami buka jam 8 pagi kak', 'saran_ai' => $s->id])->assertOk();
        $this->assertTrue($s->fresh()->diubah, 'Dipakai tapi disunting.');

        $s = $buat();
        $this->actingAs($admin)->postJson(route('crm.inbox.balas', $c->id), ['teks' => 'Buka jam 8 ya'])->assertOk();
        $s->refresh();
        $this->assertSame([CrmSaranAi::DIABAIKAN, 'Buka jam 8 ya'], [$s->status, $s->teks_terkirim], 'Balasan admin sendiri = bahan evaluasi.');

        $s = $buat();
        $this->actingAs($admin)->postJson(route('crm.inbox.saran-ai.abaikan', [$c->id, $s->id]), ['catatan' => 'salah butir'])->assertOk();
        $this->assertSame([CrmSaranAi::DIABAIKAN, 'salah butir'], [$s->fresh()->status, $s->fresh()->catatan]);
    }
    public function test_pengetahuan_dimuat_ulang_dari_berkas_hanya_bila_berubah(): void
    {
        $agen = \App\Modules\CRM\Models\CrmAgent::kode('cs-shopee');
        $this->assertStringContainsString('BC-4x4', $agen->pengetahuanAktif()->isi, 'Tabel ukuran stiker BC ikut.');

        $agen->pengetahuanAktif()->update(['isi' => 'lama']);
        $this->artisan('crm:muat-pengetahuan')->assertSuccessful();
        $this->assertSame(2, $agen->pengetahuanAktif()->versi);
        $this->artisan('crm:muat-pengetahuan')->assertSuccessful();
        $this->assertSame(2, $agen->fresh()->pengetahuanAktif()->versi, 'Isi sama — tidak ada versi baru.');
    }
    public function test_cek_stok_memberi_link_shopee_tanpa_harga(): void
    {
        $this->chat('kotak saran 3 kotak tanpa koin ada?');
        $cari = \Mockery::mock(\App\Modules\CRM\Services\PencarianProdukService::class);
        $cari->shouldReceive('untukAgen')->andReturn([['nama' => 'Kotak Saran 3 Kotak Tanpa Koin', 'sku' => 'KS-K3-M2', 'stok' => 7.0,
            'harga' => 99000, 'harga_coret' => null, 'promo' => null, 'preorder' => false, 'custom' => false, 'url' => 'https://noudacrylic.com/x']]);
        $this->app->instance(\App\Modules\CRM\Services\PencarianProdukService::class, $cari);
        DB::table('shopee_items')->insert(['env' => app(\App\Modules\Marketplace\Shopee\Services\ShopeeClient::class)->env(), 'shop_id' => 101,
            'item_id' => 555, 'model_id' => 1, 'model_sku' => 'KS-K3-M2', 'nama' => 'Kotak Saran', 'status' => 'NORMAL', 'created_at' => now(), 'updated_at' => now()]);

        $this->claude->antrekan(FakeClaudeClient::panggilAlat('cek_stok', ['kata_kunci' => 'kotak saran 3 kotak tanpa koin']))
            ->antrekan($this->usul('B1', 'Ready kak'));
        $this->artisan('crm:saran-ai')->assertSuccessful();

        $hasil = CrmSaranAi::firstOrFail()->run->jejak[0]['hasil'];
        $this->assertStringContainsString('https://shopee.co.id/product/101/555', $hasil);
        $this->assertStringContainsString('stok 7', $hasil);
        $this->assertStringNotContainsString('99', $hasil, 'Harga tidak disebut.');
        $this->assertStringNotContainsString('noudacrylic.com', $hasil, 'Tautan luar Shopee tidak dibawa.');
    }
    /** Halaman web dengan dua varian; draft tidak boleh dipakai. */
    private function halamanWeb(string $status = 'published', string $sku = 'BC-2x2'): void
    {
        $kategori = DB::table('store_categories')->insertGetId(['name' => 'Kat ' . $sku, 'slug' => 'kat-' . $sku, 'created_at' => now(), 'updated_at' => now()]);
        $halaman = DB::table('store_products')->insertGetId(['store_category_id' => $kategori, 'slug' => 'hal-' . $sku, 'name' => 'Charging Station 4 Kotak',
            'status' => $status, 'created_at' => now(), 'updated_at' => now(),
            'description' => "📱 Deskripsi\nLoker pengisian daya HP. Hubungi kami lewat WhatsApp untuk konsultasi.\n● Ukuran per kotak: 20 × 15 × 15 cm\nKunjungi www.contoh.com sekarang.\nChat 081234567890 ya.\nBahan akrilik 2 mm."]);
        foreach ([[$sku, '2x2'], [$sku . 'B', '1x4']] as [$s, $label]) {
            $p = Product::create(['sku' => $s, 'name' => 'Produk ' . $s, 'sale_type' => 'bundle', 'base_unit' => 'pcs', 'base_price' => 1000, 'is_active' => true, 'is_sellable' => true]);
            DB::table('store_product_variants')->insert(['store_product_id' => $halaman, 'product_id' => $p->id, 'variant_label' => $label, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** Pertanyaan ukuran dijawab dari deskripsi web, tanpa ajakan keluar dari chat Shopee. */
    public function test_deskripsi_produk_dari_web_dibersihkan_untuk_shopee(): void
    {
        $this->halamanWeb();
        $hasil = app(AgenTools::class)->jalankan('deskripsi_produk', ['kata_kunci' => 'BC-2x2'], null)['content'];

        $this->assertStringContainsString('Charging Station 4 Kotak', $hasil);
        $this->assertStringContainsString('2x2 = BC-2x2', $hasil);
        $this->assertStringContainsString('1x4 = BC-2x2B', $hasil);
        $this->assertStringContainsString('Ukuran per kotak: 20 × 15 × 15 cm', $hasil);
        $this->assertStringContainsString('Loker pengisian daya HP.', $hasil, 'Kalimat lain di baris yang sama tetap ada.');
        $this->assertStringContainsString('Bahan akrilik 2 mm.', $hasil);
        foreach (['WhatsApp', 'www.contoh.com', '081234567890'] as $terlarang) {
            $this->assertStringNotContainsString($terlarang, $hasil);
        }
    }

    public function test_deskripsi_produk_draft_atau_tak_dikenal_tidak_mengarang(): void
    {
        $this->halamanWeb('draft', 'KS-DRAFT');
        foreach (['KS-DRAFT', 'barang-tidak-ada'] as $kata) {
            $hasil = app(AgenTools::class)->jalankan('deskripsi_produk', ['kata_kunci' => $kata], null)['content'];
            $this->assertStringContainsString('lempar ke admin', $hasil, $kata);
            $this->assertStringNotContainsString('Ukuran per kotak', $hasil, $kata);
        }
    }

    /** Sebutan pembeli yang hanya ada di nama listing Shopee tetap menemukan barang & deskripsinya. */
    public function test_sebutan_pembeli_ketemu_lewat_nama_listing_shopee(): void
    {
        $this->halamanWeb();
        DB::table('shopee_items')->insert(['env' => app(\App\Modules\Marketplace\Shopee\Services\ShopeeClient::class)->env(), 'shop_id' => 101, 'item_id' => 777, 'model_id' => 0, 'item_sku' => 'BC-2x2',
            'nama' => 'Box Charger HP Akrilik 4 Kotak Loker Murah', 'stok' => 4, 'status' => 'NORMAL', 'created_at' => now(), 'updated_at' => now()]);
        $alat = app(AgenTools::class);

        // Urutan kata boleh beda & tidak bersambung; semua katanya harus ada.
        foreach (['box charger 4 kotak', '4 kotak LOKER'] as $sebutan) {
            $this->assertStringContainsString('SKU BC-2x2', $alat->jalankan('cek_stok', ['kata_kunci' => $sebutan], null)['content'], $sebutan);
            $this->assertStringContainsString('Ukuran per kotak', $alat->jalankan('deskripsi_produk', ['kata_kunci' => $sebutan], null)['content'], $sebutan);
        }
        $this->assertStringContainsString('Tidak ada barang', $alat->jalankan('cek_stok', ['kata_kunci' => 'box charger pigura'], null)['content']);
    }

    /** Keluhan owner 24 Nov: "akrilik box 30x40x6 gantungan landscape" = Box Mahar 40x30x6 (ukuran terbalik). */
    public function test_ukuran_terbalik_cocok_sebagian_dan_wajib_konfirmasi(): void
    {
        $env = app(\App\Modules\Marketplace\Shopee\Services\ShopeeClient::class)->env();
        foreach ([['AM-40x30x6-L', 'Box Mahar Akrilik 40 x 30 x 6 Frame Seserahan Landscape'], ['AM-30x20x6', 'Box Mahar Akrilik 30x20x6 Frame Seserahan']] as $i => [$sku, $nama]) {
            $p = Product::create(['sku' => $sku, 'name' => $nama, 'sale_type' => 'ready', 'base_unit' => 'pcs', 'base_price' => 1000, 'is_active' => true, 'is_sellable' => true]);
            // cek_stok membaca barang lewat halaman web-nya.
            $kat = DB::table('store_categories')->insertGetId(['name' => "K $sku", 'slug' => "k-$sku", 'created_at' => now(), 'updated_at' => now()]);
            $hal = DB::table('store_products')->insertGetId(['store_category_id' => $kat, 'slug' => "h-$sku", 'name' => "Halaman $i", 'status' => 'published',
                'description' => 'Deskripsi', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('store_product_variants')->insert(['store_product_id' => $hal, 'product_id' => $p->id, 'variant_label' => 'V', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('shopee_items')->insert(['env' => $env, 'shop_id' => 101, 'item_id' => 900 + $i, 'model_id' => 0, 'item_sku' => $sku,
                'nama' => $nama, 'stok' => 3, 'status' => 'NORMAL', 'created_at' => now(), 'updated_at' => now()]);
        }
        $alat = app(AgenTools::class);

        $utuh = $alat->jalankan('cek_stok', ['kata_kunci' => 'mahar 30 x 40'], null)['content'];
        $this->assertStringContainsString('AM-40x30x6-L', $utuh, 'Semua kata cocok walau P×L terbalik.');
        $this->assertStringContainsString('Cocok SEBAGIAN', $utuh, 'Ukuran terbalik tetap dikonfirmasi dengan link (owner 24 Nov).');

        $sebagian = $alat->jalankan('cek_stok', ['kata_kunci' => 'akrilik box 30x40x6 gantungan landscape'], null)['content'];
        $this->assertStringContainsString('AM-40x30x6-L', $sebagian);
        $this->assertStringNotContainsString('AM-30x20x6', $sebagian, 'Ukuran lain bukan produk yang dimaksud.');
        $this->assertStringContainsString('apakah produk yang dimaksud yang ini kak?', $sebagian);

        $this->assertStringContainsString('Tidak ada barang', $alat->jalankan('cek_stok', ['kata_kunci' => 'box 50x40 gantungan'], null)['content']);

        // 4 Des 2026: kata tanya ikut di kata kunci → diulang tanpa kata umum; semua ukuran diringkas.
        $lain = $alat->jalankan('cek_stok', ['kata_kunci' => 'mahar akrilik ukuran lebih besar AM'], null)['content'];
        $this->assertStringContainsString('Ukuran yang tersedia (lengkap, walau daftar di atas terpotong): 30x20x6, 40x30x6', $lain);
    }

    /** Varian paling cocok dengan kata pembeli di atas; label web salah ketik ditolong nama ERP. */
    public function test_varian_diurutkan_sesuai_kata_pembeli(): void
    {
        $kat = DB::table('store_categories')->insertGetId(['name' => 'Mahar', 'slug' => 'mahar', 'created_at' => now(), 'updated_at' => now()]);
        $hal = DB::table('store_products')->insertGetId(['store_category_id' => $kat, 'slug' => 'box-mahar-40x30x6', 'name' => 'Box Mahar Akrilik 40x30x6',
            'status' => 'published', 'description' => 'Deskripsi', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([['AM-40x30x6', 'Frame Mahar Akrilik 40x30x6 Instant', 'Tanpa Gantungan / Buble Only'],
                  ['AM-40x30x6-P', 'Frame Mahar Akrilik 40x30x6 Potrait Instant', 'Gantungan Potrait / Buble Only'],
                  ['AM-40x30x6-L', 'Frame Mahar Akrilik 40x30x6 Landscape Instant', 'Gantungan Landcsape / Buble Only']] as $i => [$sku, $nama, $label]) {
            $p = Product::create(['sku' => $sku, 'name' => $nama, 'sale_type' => 'ready', 'base_unit' => 'pcs', 'base_price' => 1000, 'is_active' => true, 'is_sellable' => true]);
            DB::table('store_product_variants')->insert(['store_product_id' => $hal, 'product_id' => $p->id, 'variant_label' => $label, 'sort_order' => $i,
                'created_at' => now(), 'updated_at' => now()]);
        }

        $isi = app(AgenTools::class)->jalankan('cek_stok', ['kata_kunci' => '40x30x6 gantungan landscape'], null, CrmAgent::kode(CrmAgent::CS_WHATSAPP))['content'];

        $this->assertLessThan(strpos($isi, 'SKU AM-40x30x6 '), strpos($isi, 'SKU AM-40x30x6-L '), 'Landscape di atas Tanpa Gantungan.');
        $this->assertLessThan(strpos($isi, 'SKU AM-40x30x6-P '), strpos($isi, 'SKU AM-40x30x6-L '), 'Landscape di atas Potrait.');
        $this->assertStringContainsString('urut dari yang paling cocok', $isi);
        $this->assertStringNotContainsString('Cocok SEBAGIAN', $isi, 'Ukuran persis tak perlu konfirmasi.');
    }

    /** Kata umum tak dipotong batas kecil, dan deskripsi mendahulukan nama yang berawalan kata itu. */
    public function test_kata_umum_mencakup_produk_utama_dan_deskripsi_tepat(): void
    {
        $halaman = function (string $nama, string $sku, int $varian) {
            $kat = DB::table('store_categories')->insertGetId(['name' => "K $sku", 'slug' => "k-$sku", 'created_at' => now(), 'updated_at' => now()]);
            $id = DB::table('store_products')->insertGetId(['store_category_id' => $kat, 'slug' => "h-$sku", 'name' => $nama, 'status' => 'published',
                'description' => "Deskripsi $nama", 'created_at' => now(), 'updated_at' => now()]);
            for ($i = 1; $i <= $varian; $i++) {
                $p = Product::create(['sku' => "$sku-$i", 'name' => "$nama $i", 'sale_type' => 'bundle', 'base_unit' => 'pcs', 'base_price' => 1000, 'is_active' => true, 'is_sellable' => true]);
                DB::table('store_product_variants')->insert(['store_product_id' => $id, 'product_id' => $p->id, 'variant_label' => "V$i", 'created_at' => now(), 'updated_at' => now()]);
            }
        };
        $halaman('Koin Akrilik Kotak Saran', 'KOIN', 4);
        $halaman('Kotak Saran Akrilik 1 Kotak', 'KS-K1', 3);
        $halaman('Kotak Saran Akrilik 2 Kotak', 'KS-K2', 3);
        $halaman('Kotak Saran Akrilik 3 Kotak', 'KS-K3', 6);

        $alat = app(AgenTools::class);
        $stok = $alat->jalankan('cek_stok', ['kata_kunci' => 'kotak saran'], null)['content'];
        foreach (['KS-K1-1', 'KS-K2-1', 'KS-K3-6', 'KOIN-1'] as $sku) {
            $this->assertStringContainsString($sku, $stok, 'Batas pencarian tak memotong: ' . $sku);
        }

        $des = $alat->jalankan('deskripsi_produk', ['kata_kunci' => 'kotak saran'], null)['content'];
        $this->assertStringContainsString('Deskripsi Kotak Saran Akrilik 1 Kotak', $des);
        $this->assertStringContainsString('Deskripsi Kotak Saran Akrilik 2 Kotak', $des);
        $this->assertStringNotContainsString('Deskripsi Koin', $des, 'Koin bukan yang pertama dibaca.');
        $this->assertStringContainsString('Koin Akrilik Kotak Saran: V1 = KOIN-1', $des, 'Yang lain disebut namanya, bisa dipanggil lagi.');
        $this->assertStringContainsString('Deskripsi Kotak Saran Akrilik 1 Kotak', $alat->jalankan('deskripsi_produk', ['kata_kunci' => 'KS-K1-2'], null)['content']);
    }

    /** Kasus server: "box charger 4 kotak" sempat membaca halaman 12 Kotak & 16 Kotak (ukuran salah). */
    public function test_angka_dalam_sebutan_harus_utuh_dan_mendahulukan_halaman_itu(): void
    {
        $halaman = function (string $nama, string $sku, string $meta = '') {
            $kat = DB::table('store_categories')->insertGetId(['name' => "K $sku", 'slug' => "k-$sku", 'created_at' => now(), 'updated_at' => now()]);
            $id = DB::table('store_products')->insertGetId(['store_category_id' => $kat, 'slug' => "h-$sku", 'name' => $nama, 'status' => 'published',
                'description' => "Deskripsi $nama", 'meta_description' => $meta, 'created_at' => now(), 'updated_at' => now()]);
            $p = Product::create(['sku' => $sku, 'name' => $nama, 'sale_type' => 'bundle', 'base_unit' => 'pcs', 'base_price' => 1000, 'is_active' => true, 'is_sellable' => true]);
            DB::table('store_product_variants')->insert(['store_product_id' => $id, 'product_id' => $p->id, 'variant_label' => 'V', 'created_at' => now(), 'updated_at' => now()]);
        };
        // Nama halaman 4 Kotak tidak memuat "box charger"; halaman lain memuatnya, dan menyebut "4" di SEO.
        $halaman('Box Charger HP 12 Kotak', 'BC-3x4', 'box charger isi 3 x 4 kotak');
        $halaman('Box Charger HP 14 Kotak', 'BC-2x7');
        $halaman('Charging Station Akrilik 4 Kotak', 'BC-2x2', 'box charger 4 kotak terlaris');

        $alat = app(AgenTools::class);
        $des = $alat->jalankan('deskripsi_produk', ['kata_kunci' => 'box charger 4 kotak'], null)['content'];

        $this->assertStringContainsString('Deskripsi Charging Station Akrilik 4 Kotak', $des);
        $this->assertSame(0, strpos(trim(str_replace('Deskripsi produk (SKU hanya untukmu, jangan disebut ke pembeli):', '', $des)), 'Charging Station Akrilik 4 Kotak'), 'Halaman 4 Kotak dibaca pertama.');
        $this->assertStringNotContainsString('14 Kotak', $des, '"4" tidak cocok dengan "14".');
        $stok = $alat->jalankan('cek_stok', ['kata_kunci' => 'box charger 4 kotak'], null)['content'];
        $this->assertStringContainsString('BC-2x2', $stok);
        $this->assertStringNotContainsString('BC-2x7', $stok);
    }

    /** Lampiran gambar tersimpan; isinya PNG walau kolom mime berkata jpeg, seperti lampiran Shopee. */
    private function lampiranGambar(CrmMessage $m, string $nama = 'a.png', ?int $sisi = 2): CrmAttachment
    {
        $path = 'crm/' . $nama;
        ob_start();
        imagepng(imagecreatetruecolor($sisi, $sisi));
        Storage::disk('local')->put($path, ob_get_clean());

        return CrmAttachment::create(['message_id' => $m->id, 'disk' => 'local', 'path' => $path,
            'mime' => 'image/jpeg', 'downloaded_at' => now()]);
    }

    public function test_gambar_pembeli_ikut_terbaca_dengan_jenis_asli_berkas(): void
    {
        Storage::fake('local');
        $c = $this->chat('ini logonya kak');
        $this->lampiranGambar($c->messages()->where('direction', CrmMessage::MASUK)->firstOrFail());
        $this->claude->antrekan($this->usul('C2', 'baik kak'));

        $this->artisan('crm:saran-ai')->assertSuccessful();

        $pesan = $this->claude->diterima[0]['messages'][0];
        $this->assertSame('user', $pesan['role']);
        $this->assertSame('image', $pesan['content'][0]['type']);
        $this->assertSame('image/png', $pesan['content'][0]['source']['media_type'], 'Dibaca dari isi berkas, bukan kolom mime.');
        $this->assertSame(['type' => 'text', 'text' => 'ini logonya kak'], $pesan['content'][1]);
        $this->assertStringNotContainsString($pesan['content'][0]['source']['data'], (string) CrmAgentRun::firstOrFail()->masukan);
    }

    public function test_hanya_tiga_gambar_terbaru_dan_berkas_rusak_dilewati(): void
    {
        Storage::fake('local');
        $c = $this->chat('kak');
        $m = $c->messages()->where('direction', CrmMessage::MASUK)->firstOrFail();
        foreach (['1', '2', '3', '4'] as $n) {
            $this->lampiranGambar($m, "g{$n}.png");
        }
        Storage::disk('local')->put('crm/rusak.jpg', 'bukan gambar');
        CrmAttachment::create(['message_id' => $m->id, 'disk' => 'local', 'path' => 'crm/rusak.jpg', 'mime' => 'image/jpeg', 'downloaded_at' => now()]);
        $this->claude->antrekan($this->usul('-', 'baik kak'));

        $this->artisan('crm:saran-ai')->assertSuccessful();

        $blok = $this->claude->diterima[0]['messages'][0]['content'];
        $this->assertCount(3, array_filter($blok, fn ($b) => $b['type'] === 'image'));
    }

    public function test_tanpa_saklar_gambar_hanya_jadi_keterangan_dan_saran_tetap_jalan(): void
    {
        Storage::fake('local');
        config(['crm.agen.baca_gambar.cs-shopee' => false]);
        $c = CrmConversation::findOrCreateFor('778', CrmConversation::KANAL_SHOPEE, '101');
        $m = $this->pesan($c, CrmMessage::MASUK, '', now()->subMinutes(2));
        $this->lampiranGambar($m);
        $c->forceFill(['last_inbound_at' => now()->subMinutes(2), 'last_outbound_at' => null])->save();
        $this->claude->antrekan($this->usul('-', 'baik kak'));

        $this->artisan('crm:saran-ai')->assertSuccessful();

        $this->assertSame('[pelanggan mengirim 1 lampiran — isinya tidak terlihat olehmu; jangan mengaku sudah melihatnya]', $this->claude->diterima[0]['messages'][0]['content']);
    }

    public function test_saran_menunggu_lampiran_yang_masih_diunduh_maksimal_lima_menit(): void
    {
        $c = $this->chat('ini logonya');
        $m = $c->messages()->where('direction', CrmMessage::MASUK)->firstOrFail();
        CrmAttachment::create(['message_id' => $m->id, 'source_url' => 'https://cf.shopee.co.id/file/x', 'mime' => 'image/jpeg']);

        $this->artisan('crm:saran-ai')->assertSuccessful();
        $this->assertSame(0, CrmSaranAi::count(), 'Gambarnya belum terunduh.');

        $m->forceFill(['sent_at' => now()->subMinutes(6)])->save();
        $c->forceFill(['last_inbound_at' => now()->subMinutes(6)])->save();
        $this->claude->antrekan($this->usul('-', 'baik kak'));
        $this->artisan('crm:saran-ai')->assertSuccessful();
        $this->assertSame(1, CrmSaranAi::count(), 'Unduhan macet tidak menahan saran.');
    }

    /** Chat 16349: foto dikirim, lalu teks "yg sprti ini" — saran teks itu ikut menunggu fotonya. */
    public function test_saran_menunggu_gambar_di_pesan_sebelumnya_yang_masih_diunduh(): void
    {
        $c = $this->chat('Yg sprti ini');
        $teks = $c->messages()->where('direction', CrmMessage::MASUK)->firstOrFail();
        $foto = $this->pesan($c, CrmMessage::MASUK, '', $teks->sent_at->copy()->subSeconds(9));
        $lampiran = CrmAttachment::create(['message_id' => $foto->id, 'source_url' => 'http://localhost:3000/api/files/x.jpeg', 'mime' => 'image/jpeg']);

        $this->artisan('crm:saran-ai')->assertSuccessful();
        $this->assertSame(0, CrmSaranAi::count(), 'Foto di pesan sebelumnya belum terunduh.');

        $lampiran->forceFill(['download_error' => 'gagal'])->save();
        $this->claude->antrekan($this->usul('-', 'baik kak'));
        $this->artisan('crm:saran-ai')->assertSuccessful();
        $this->assertSame(1, CrmSaranAi::count(), 'Unduhan gagal tidak menahan saran.');
    }

    public function test_penanda_awal_chat_hilang_hanya_bila_diawali_balasan_seller_centre(): void
    {
        $hilang = CrmConversation::findOrCreateFor('781', CrmConversation::KANAL_SHOPEE, '101');
        $this->pesan($hilang, CrmMessage::KELUAR, 'Selamat datang', now()->subHours(2), CrmMessage::SOURCE_SHOPEE_OTOMATIS);
        $this->pesan($hilang, CrmMessage::KELUAR, 'baik kak', now()->subHour(), CrmMessage::SOURCE_SELLER_CENTRE);
        $this->assertTrue($hilang->awalChatHilang());

        $lengkap = CrmConversation::findOrCreateFor('782', CrmConversation::KANAL_SHOPEE, '101');
        $this->pesan($lengkap, CrmMessage::MASUK, 'halo', now()->subHours(2));
        $this->pesan($lengkap, CrmMessage::KELUAR, 'iya kak', now()->subHour(), CrmMessage::SOURCE_SELLER_CENTRE);
        $this->assertFalse($lengkap->awalChatHilang());

        $sapa = CrmConversation::findOrCreateFor('783', CrmConversation::KANAL_SHOPEE, '101');
        $this->pesan($sapa, CrmMessage::KELUAR, 'halo kak', now()->subHour(), CrmMessage::SOURCE_ERP);
        $this->assertFalse($sapa->awalChatHilang(), 'Toko menyapa duluan dari ERP: tidak ada yang hilang.');

        $wa = CrmConversation::findOrCreateFor('6281200000000', CrmConversation::KANAL_RESMI, '101');
        $this->pesan($wa, CrmMessage::KELUAR, 'halo', now()->subHour(), CrmMessage::SOURCE_SELLER_CENTRE);
        $this->assertFalse($wa->awalChatHilang());

        $u = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->actingAs($u)->get(route('crm.inbox.show', $hilang))->assertOk()->assertSee('Awal chat ini tidak ada di ERP');
        $this->actingAs($u)->get(route('crm.inbox.show', $lengkap))->assertOk()->assertDontSee('Awal chat ini tidak ada di ERP');
    }

    public function test_pengetahuan_meminta_balasan_singkat_gaya_admin(): void
    {
        $isi = file_get_contents(resource_path('agen/cs-shopee-pengetahuan.md'));

        $this->assertStringContainsString('## Gaya balasan: singkat seperti admin', $isi);
        $this->assertStringNotContainsString('tapi isinya jangan diubah', $isi);
    }

    public function test_ucapan_penutup_wajib_dibalas_menurut_pengetahuan(): void
    {
        $isi = file_get_contents(resource_path('agen/cs-shopee-pengetahuan.md'));

        $this->assertStringContainsString('### I1. Ucapan penutup WAJIB dibalas', $isi);
        $this->assertStringNotContainsString('stiker saja → tidak perlu dibalas', $isi);
    }

    public function test_sebutan_pembeli_tertulis_di_pengetahuan(): void
    {
        $isi = file_get_contents(resource_path('agen/cs-shopee-pengetahuan.md'));
        foreach (['kotak infaq = HANYA Kotak Saran 1 kotak', 'Kotak surat BUKAN produk kita', '`TH-A5`', '"Box akrilik"', '"Papan akrilik": jangan menebak'] as $aturan) {
            $this->assertStringContainsString($aturan, $isi);
        }
    }

    public function test_alat_deskripsi_hanya_ditawarkan_ke_cs_shopee(): void
    {
        $nama = fn (string $kode) => array_column(app(AgenTools::class)->skema(CrmAgent::kode($kode)), 'name');

        $this->assertContains('deskripsi_produk', $nama(CrmAgent::CS_SHOPEE));
        $this->assertSame(array_search('usulkan_balasan', $nama(CrmAgent::CS_SHOPEE)), count($nama(CrmAgent::CS_SHOPEE)) - 1);
        $this->assertNotContains('deskripsi_produk', $nama(CrmAgent::PENYAMBUTAN));
    }

    public function test_fokus_produk_dari_kartu_produk_pembeli(): void
    {
        $c = $this->chat('ukuran stikernya berapa kak?');
        CrmMessage::create(['conversation_id' => $c->id, 'direction' => CrmMessage::MASUK, 'message_type' => 'text',
            'content' => '🛍️ Produk: Kotak Saran 3 Kotak', 'sent_at' => now()->subMinutes(3), 'raw' => ['message_type' => 'item', 'content' => ['item_id' => 555]]]);
        foreach ([[1, 'Tanpa Koin', 'KS-K3-M2'], [2, 'Puas, Tidak Puas', 'KS-K3-M1']] as [$m, $nama, $sku]) {
            DB::table('shopee_items')->insert(['env' => 'live', 'shop_id' => 101, 'item_id' => 555, 'model_id' => $m, 'model_sku' => $sku,
                'nama' => 'Kotak Saran 3 Kotak', 'nama_model' => $nama, 'stok' => 4, 'status' => 'NORMAL', 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->claude->antrekan($this->usul('C4', 'Untuk kotak saran ini …'));
        $this->artisan('crm:saran-ai')->assertSuccessful();

        $pesan = json_encode($this->claude->diterima[0]['messages'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('Produk yang sedang dibahas', $pesan);
        $this->assertStringContainsString('https://shopee.co.id/product/101/555', $pesan);
        $this->assertStringContainsString('Tanpa Koin (SKU KS-K3-M2', $pesan);
    }
}
