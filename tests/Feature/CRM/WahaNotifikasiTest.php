<?php

namespace Tests\Feature\CRM;

use App\Models\CrmSetting;
use App\Modules\CRM\Models\CrmOutboxMessage;
use App\Modules\CRM\NotificationManager;
use App\Modules\CRM\Providers\NotifikasiResmiProvider;
use App\Modules\CRM\Providers\WahaProvider;
use App\Modules\CRM\Services\CrmOutboxSender;
use App\Modules\CRM\Support\TemplateResmi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Tahap 2 WAHA: jalur notifikasi tak resmi berdiri sejajar dengan jalur resmi.
 *
 * Yang dijaga di sini adalah hal-hal yang hanya ketahuan setelah pesan telanjur
 * sampai ke pelanggan: kalimat yang menyimpang dari template yang disetujui
 * Meta, dan antrean yang hangus diam-diam saat sesi WhatsApp sedang mati.
 */
class WahaNotifikasiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['crm.dry_run' => false, 'crm.allowed_recipients' => []]);

        CrmSetting::for('waha')->update([
            'is_enabled' => true,
            'api_key'    => 'kunci-uji',
            'base_url'   => 'http://127.0.0.1:3000',
            'config'     => ['sesi' => ['notifikasi' => ['session' => 'notifikasi']]],
        ]);
    }

    /* ------------------------------------------------------------------- teks */

    public function test_teks_waha_sama_persis_dengan_bunyi_template_meta(): void
    {
        $teks = TemplateResmi::render('pembayaran_diterima', ['Budi', '150.000', 'SO-1', 'Lunas']);

        $this->assertSame(
            'Halo Kak Budi, pembayaran sebesar Rp150.000 untuk pesanan SO-1 sudah kami terima. '
            . 'Status pembayaran saat ini: Lunas. Terima kasih atas kepercayaan Kakak.',
            $teks
        );
    }

    /**
     * Pesan teks biasa tidak punya tombol. Kalimat "lewat tombol di bawah ini"
     * karena itu WAJIB berubah jadi URL yang benar-benar bisa diklik —
     * menyuruh pelanggan menekan tombol yang tak ada adalah cacat yang baru
     * ketahuan setelah pesannya terkirim.
     */
    public function test_kalimat_tombol_diganti_url_lacak(): void
    {
        $teks = TemplateResmi::render(
            'pesanan_dikirim',
            ['Budi', 'SO-1', 'JNE', 'JX123'],
            'https://noudakrilik.com/pesanan/tok3n'
        );

        $this->assertStringNotContainsString('tombol di bawah ini', $teks);
        $this->assertStringContainsString('https://noudakrilik.com/pesanan/tok3n', $teks);
    }

    /*
     * Nomor WAHA tidak dibaca siapa pun, jadi teks WAHA tidak boleh menyuruh
     * membalas — pelanggan diarahkan ke nomor admin. Body Meta tetap utuh.
     */
    public function test_ajakan_balas_diganti_nomor_admin_di_waha(): void
    {
        config(['crm.admin_phone' => '08998844666']);

        $teks = TemplateResmi::render('pesanan_siap_diambil', ['Budi', 'SO-1', 'AMB-1', 'Senin–Sabtu 08.00–16.00']);

        $this->assertStringNotContainsString('balas pesan ini', $teks);
        $this->assertStringContainsString('silakan hubungi admin kami di 08998844666 untuk membuat janji pengambilan.', $teks);
        $this->assertStringContainsString('balas pesan ini', TemplateResmi::body('pesanan_siap_diambil'));
    }

    /** Tanpa URL, janji tombolnya dibuang seluruhnya — bukan disisakan menggantung. */
    public function test_tanpa_url_kalimat_tombol_hilang_bersih(): void
    {
        $teks = TemplateResmi::render('pesanan_dikirim', ['Budi', 'SO-1', 'JNE', 'JX123'], null);

        $this->assertSame(
            'Halo Kak Budi, pesanan SO-1 sudah kami serahkan ke JNE dengan nomor resi JX123.',
            $teks
        );
    }

    public function test_template_tak_dikenal_tidak_menghasilkan_kalimat_setengah_jadi(): void
    {
        $this->assertNull(TemplateResmi::render('template_hantu', ['Budi']));
    }

    /* ------------------------------------------------------------------ kirim */

    /** Kirim satu notifikasi lewat WAHA palsu, kembalikan teks yang dikirimkan. */
    private function kirimDapatTeks(): string
    {
        Http::fake([
            '*/api/sessions/notifikasi' => Http::response(['name' => 'notifikasi', 'status' => 'WORKING']),
            '*/api/sendText'            => Http::response(['id' => 'true_628_ABC']),
        ]);

        app(WahaProvider::class)->kirimNotifikasi([
            'to'       => '628998844666',
            'template' => 'pembayaran_diterima',
            'body'     => ['Budi', '150.000', 'SO-1', 'Lunas'],
        ]);

        $teks = '';

        Http::assertSent(function ($request) use (&$teks) {
            if (str_contains($request->url(), '/api/sendText')) {
                $teks = (string) $request['text'];
            }

            return true;
        });

        return $teks;
    }

    public function test_pengiriman_memakai_endpoint_dan_bentuk_chatid_waha(): void
    {
        Http::fake([
            '*/api/sessions/notifikasi' => Http::response(['name' => 'notifikasi', 'status' => 'WORKING']),
            '*/api/sendText'            => Http::response(['id' => 'true_628_ABC']),
        ]);

        $hasil = app(WahaProvider::class)->kirimNotifikasi([
            'to'       => '0899-8844-666',
            'template' => 'pembayaran_diterima',
            'body'     => ['Budi', '150.000', 'SO-1', 'Lunas'],
        ]);

        $this->assertTrue($hasil['success'], (string) $hasil['error']);
        $this->assertSame('true_628_ABC', $hasil['message_id']);

        Http::assertSent(function ($request) {
            if (! str_contains($request->url(), '/api/sendText')) {
                return false;
            }

            return $request['session'] === 'notifikasi'
                && $request['chatId'] === '628998844666@c.us'
                && str_contains($request['text'], 'Halo Kak Budi')
                && $request->header('X-Api-Key')[0] === 'kunci-uji';
        });
    }

    /**
     * Tiap pesan WAHA memperkenalkan diri lebih dulu.
     *
     * Nomor WAHA tak punya centang hijau maupun nama bisnis terverifikasi.
     * Pesan "pesanan Anda belum dibayar, klik tautan ini" dari nomor asing
     * adalah bentuk penipuan yang paling lazim — pelanggan yang berhati-hati
     * justru benar kalau mengabaikannya. Kepala suratnya yang membedakan.
     */
    public function test_pesan_waha_selalu_memperkenalkan_diri(): void
    {
        $teks = $this->kirimDapatTeks();

        // Perkenalan diselipkan setelah sapaan, bukan kop surat di atasnya.
        $this->assertStringStartsWith(
            'Halo Kak Budi, kami dari tim marketing Noud Acrylic Shop. Pembayaran sebesar Rp150.000',
            $teks
        );
        $this->assertStringNotContainsString('Pesan resmi dari', $teks);
    }

    /** Badan yang sudah memperkenalkan diri tidak diberi perkenalan dobel. */
    public function test_perkenalan_tidak_dobel(): void
    {
        $teks = \App\Modules\CRM\Support\TemplateResmi::perkenalkanDiri((string) \App\Modules\CRM\Support\TemplateResmi::render(
            'tagihan_pembayaran',
            ['Budi', 'SO-1', '500.000', 'https://x/pay', '7 Oktober 2026', '08998844666']
        ));

        $this->assertSame(1, substr_count($teks, 'tim marketing Noud Acrylic Shop'));
    }

    public function test_perkenalan_siap_diambil_sesuai_usulan(): void
    {
        config(['crm.admin_phone' => '08998844666']);

        $teks = \App\Modules\CRM\Support\TemplateResmi::perkenalkanDiri((string) \App\Modules\CRM\Support\TemplateResmi::render(
            'pesanan_siap_diambil',
            ['Alfira', 'SO/2026/09/00018', '0161', 'Senin–Sabtu 08.00–16.00']
        ));

        $this->assertSame(
            'Halo Kak Alfira, kami dari tim marketing Noud Acrylic Shop. Pesanan SO/2026/09/00018 sudah selesai dan siap diambil di toko kami. '
            . 'Tunjukkan kode pengambilan 0161 kepada petugas. Kami buka Senin–Sabtu 08.00–16.00. '
            . 'Di luar jam tersebut, silakan hubungi admin kami di 08998844666 untuk membuat janji pengambilan.',
            $teks
        );
    }

    /**
     * Jalur RESMI tidak memakai kepala surat itu: identitas kita sudah dijamin
     * Meta, dan menambah teks ke template yang sudah disetujui bukan urusan
     * kode kita — template itu akan ditolak karena tidak cocok.
     */
    public function test_jalur_resmi_tidak_ikut_memakai_kepala_surat(): void
    {
        $this->assertStringNotContainsString(
            'tim marketing',
            (string) \App\Modules\CRM\Support\TemplateResmi::render('pembayaran_diterima', ['Budi', '150.000', 'SO-1', 'Lunas'])
        );
    }

    /**
     * Sesi mati = TERTAHAN, bukan gagal. Ini pembeda paling penting di seluruh
     * tahap ini: sesi WhatsApp putus itu lumrah dan pulihnya butuh manusia
     * menscan QR — kalau barisnya ditandai gagal, ia keluar dari antrean
     * selamanya dan pelanggan tak pernah dapat kabar meski sesi pulih semenit
     * kemudian.
     */
    public function test_sesi_belum_siap_ditahan_bukan_digagalkan(): void
    {
        Http::fake([
            '*/api/sessions/notifikasi' => Http::response(['name' => 'notifikasi', 'status' => 'SCAN_QR_CODE']),
            '*/api/sendText'            => Http::response(['id' => 'jangan-sampai-kesini']),
        ]);

        $hasil = app(WahaProvider::class)->kirimNotifikasi([
            'to'       => '628998844666',
            'template' => 'pembayaran_diterima',
            'body'     => ['Budi', '150.000', 'SO-1', 'Lunas'],
        ]);

        $this->assertFalse($hasil['success']);
        $this->assertTrue($hasil['tahan']);
        $this->assertStringContainsString('SCAN_QR_CODE', $hasil['error']);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/api/sendText'));
    }

    /** Container mati/restart juga sementara — antreannya harus utuh. */
    public function test_waha_tak_terjangkau_ditahan(): void
    {
        Http::fake(['*' => Http::response(['message' => 'boom'], 503)]);

        $hasil = app(WahaProvider::class)->kirimNotifikasi([
            'to'       => '628998844666',
            'template' => 'pembayaran_diterima',
            'body'     => ['Budi', '150.000', 'SO-1', 'Lunas'],
        ]);

        $this->assertTrue($hasil['tahan']);
    }

    /** Nomor di luar daftar putih ditolak SEBELUM menyentuh jaringan. */
    public function test_daftar_putih_menahan_nomor_asing(): void
    {
        config(['crm.allowed_recipients' => ['628111111111']]);
        Http::fake();

        $hasil = app(WahaProvider::class)->kirimNotifikasi([
            'to'       => '628998844666',
            'template' => 'pembayaran_diterima',
            'body'     => ['Budi', '150.000', 'SO-1', 'Lunas'],
        ]);

        $this->assertFalse($hasil['success']);
        $this->assertFalse($hasil['tahan'], 'Nomor terlarang bukan keadaan sementara.');
        Http::assertNothingSent();
    }

    /* --------------------------------------------------------------- manager */

    public function test_saklar_jangan_kirim_menukar_waha_dengan_driver_palsu(): void
    {
        config(['crm.dry_run' => true, 'crm.notifikasi.driver' => 'waha']);
        Http::fake();

        $manager = app(NotificationManager::class);
        $manager->provider()->kirimNotifikasi([
            'to'       => '628998844666',
            'template' => 'pembayaran_diterima',
            'body'     => ['Budi', '150.000', 'SO-1', 'Lunas'],
        ]);

        Http::assertNothingSent();
        $this->assertCount(1, $manager->fake()->terkirim);
        $this->assertStringContainsString('Halo Kak Budi', $manager->fake()->terkirim[0]['teks']);
    }

    public function test_driver_bawaan_tetap_jalur_resmi(): void
    {
        $this->assertSame('resmi', app(NotificationManager::class)->provider()->key());
    }

    /** Jalur resmi memotong URL jadi isi tombol; jalur WAHA memakai URL penuh. */
    public function test_jalur_resmi_memotong_url_jadi_isi_tombol(): void
    {
        $this->assertSame('tok3n', NotifikasiResmiProvider::potonganUrl('https://noudakrilik.com/pesanan/tok3n'));
        $this->assertNull(NotifikasiResmiProvider::potonganUrl(null));
    }

    /* ---------------------------------------------------------------- outbox */

    /**
     * Keputusan owner 1 Des 2026: "Siap Diambil" berangkat dari nomor UTAMA (bisa dipantau di
     * chat toko). Notifikasi lain tetap dari nomor notifikasi — pengecualiannya sempit.
     */
    public function test_siap_diambil_lewat_nomor_utama_notifikasi_lain_tetap_nomor_notifikasi(): void
    {
        config(['crm.notifikasi.driver' => 'waha']);
        CrmSetting::for('waha')->update(['config' => ['sesi' => [
            'utama' => ['session' => 'utama'], 'notifikasi' => ['session' => 'notifikasi'],
        ]]]);
        Http::fake([
            '*/api/sessions/*' => Http::response(['status' => 'WORKING']),
            '*/api/sendText'   => Http::response(['id' => 'true_628_X']),
        ]);

        $siap = CrmOutboxMessage::antrekan('uji:siap', [
            'event'         => CrmOutboxMessage::EVENT_SIAP_AMBIL,
            'recipient'     => '628998844666',
            'template_name' => 'pesanan_siap_diambil',
            'template_body' => ['Budi', 'SO-1', 'AMB-1', 'Senin–Sabtu 08.00–16.00', '', 'Jl. Uji', 'https://g.co/x'],
            'status'        => CrmOutboxMessage::STATUS_MENUNGGU,
        ]);
        $bayar = CrmOutboxMessage::antrekan('uji:bayar', [
            'event'         => CrmOutboxMessage::EVENT_PEMBAYARAN,
            'recipient'     => '628998844666',
            'template_name' => 'pembayaran_diterima',
            'template_body' => ['Budi', '150.000', 'SO-1', 'Lunas'],
            'status'        => CrmOutboxMessage::STATUS_MENUNGGU,
        ]);

        $this->assertSame(['terkirim' => 2, 'gagal' => 0, 'tertahan' => 0], app(CrmOutboxSender::class)->kirimYangJatuhTempo());

        $sesiKirim = collect(Http::recorded())
            ->filter(fn ($r) => str_contains($r[0]->url(), '/api/sendText'))
            ->mapWithKeys(fn ($r) => [str_contains($r[0]['text'], 'AMB-1') ? 'siap' : 'bayar' => $r[0]['session']]);
        $this->assertSame('utama', $sesiKirim['siap']);
        $this->assertSame('notifikasi', $sesiKirim['bayar']);

        // Template lain lewat nomor utama tetap ditolak di adapter.
        $tolak = (new WahaProvider(null, \App\Modules\CRM\Support\PeranWaha::UTAMA))->kirimNotifikasi([
            'to' => '628998844666', 'template' => 'pembayaran_diterima', 'body' => ['Budi', '1', 'SO-1', 'Lunas'],
        ]);
        $this->assertFalse($tolak['success']);
    }

    public function test_baris_tertahan_tetap_di_antrean_dan_dijadwal_ulang(): void
    {
        config(['crm.dry_run' => true, 'crm.notifikasi.driver' => 'waha', 'crm.notifikasi.tahan_jeda_menit' => 10]);

        $manager = app(NotificationManager::class);
        $manager->fake()->tahan = true;

        $baris = CrmOutboxMessage::antrekan('uji:tahan', [
            'event'         => CrmOutboxMessage::EVENT_PEMBAYARAN,
            'recipient'     => '628998844666',
            'template_name' => 'pembayaran_diterima',
            'template_body' => ['Budi', '150.000', 'SO-1', 'Lunas'],
            'status'        => CrmOutboxMessage::STATUS_MENUNGGU,
        ]);

        $hasil = app(CrmOutboxSender::class)->kirimYangJatuhTempo();

        $this->assertSame(['terkirim' => 0, 'gagal' => 0, 'tertahan' => 1], $hasil);

        $baris->refresh();
        $this->assertSame(CrmOutboxMessage::STATUS_MENUNGGU, $baris->status, 'Yang tertahan tidak boleh keluar dari antrean.');
        $this->assertSame(1, $baris->attempts);
        $this->assertNotNull($baris->scheduled_at);
        $this->assertTrue($baris->scheduled_at->greaterThan(now()), 'Percobaan ulang harus dijadwalkan ke depan.');
        $this->assertNull($baris->sent_at);
    }
}
