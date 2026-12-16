<?php

namespace Tests\Feature\Finance;

use App\Core\Accounting\Account;
use App\Models\BankEmailMutation;
use App\Models\MidtransSetting;
use App\Models\PaymentSetting;
use App\Models\User;
use App\Modules\Finance\Services\BankEmailMutasiService;
use App\Modules\Notifications\Services\TelegramNotifier;
use App\Support\GmailMailbox;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Pengingat mutasi BRI dari email ke Telegram owner. Yang dijaga: angka email terbaca
 * benar, email tiruan & ganda tak pernah jadi mutasi, mutasi yang sudah ada di buku
 * tidak dikirim, dan tombol mencatat tepat satu dokumen (tidak dobel).
 * Semua data rekaan.
 */
class BankEmailMutasiTest extends TestCase
{
    use RefreshDatabase;

    private Account $bri;
    private Account $bca;
    private Account $beban;
    private Account $pendapatan;
    private User $owner;
    /** @var array<int, array> email palsu di "Gmail" */
    private array $kotak = [];
    private array $terkirim = [];
    private array $diedit = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-15 20:00:00');

        $this->bri = Account::firstOrCreate(['code' => '1103'], ['name' => 'Bank BRI', 'type' => 'asset', 'normal_balance' => 'debit', 'is_cash_account' => 1, 'is_active' => 1]);
        $this->bca = Account::firstOrCreate(['code' => '1102'], ['name' => 'Bank BCA', 'type' => 'asset', 'normal_balance' => 'debit', 'is_cash_account' => 1, 'is_active' => 1]);
        $this->beban = Account::firstOrCreate(['code' => '6201'], ['name' => 'Beban Listrik', 'type' => 'expense', 'normal_balance' => 'debit', 'is_cash_account' => 0, 'is_active' => 1]);
        $this->pendapatan = Account::firstOrCreate(['code' => '4020'], ['name' => 'Pendapatan Bunga Bank', 'type' => 'revenue', 'normal_balance' => 'credit', 'is_cash_account' => 0, 'is_active' => 1]);

        PaymentSetting::singleton()->forceFill([
            'bank_accounts' => [['bank_name' => 'BRI', 'account_number' => '0000-01-000001-23-4', 'account_holder' => 'PEMILIK TOKO', 'cash_account_id' => $this->bri->id]],
            'mutasi_email_aktif' => true,
        ])->save();
        MidtransSetting::singleton()->forceFill(['payout_gmail' => 'toko@gmail.com', 'payout_sandi' => 'abcdefghijklmnop'])->save();

        $this->owner = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $this->actingAs($this->owner);

        $uji = $this;
        $this->app->instance(GmailMailbox::class, new class($uji) extends GmailMailbox {
            public function __construct(private $uji) {}

            public function cari(string $gmail, string $sandi, string $pengirim, string $subjek, Carbon $sejak): array
            {
                return $this->uji->kotakSurat();
            }
        });

        $this->mock(TelegramNotifier::class, function ($m) {
            $m->shouldReceive('ownerChatIds')->andReturn(collect(['111']));
            $m->shouldReceive('sendAndGetMessageId')->andReturnUsing(function ($chat, $teks, $opsi = []) {
                $this->terkirim[] = ['teks' => $teks, 'tombol' => json_decode($opsi['reply_markup'] ?? '[]', true)];

                return 500 + count($this->terkirim);
            });
            $m->shouldReceive('notifyOwners')->andReturn(1);
            $m->shouldReceive('editMessageText')->andReturnUsing(function ($chat, $id, $teks) {
                $this->diedit[] = $teks;

                return true;
            });
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function kotakSurat(): array
    {
        return $this->kotak;
    }

    private function isi(string $nominal, string $arah, string $waktu, string $ket): string
    {
        $kata = $arah === 'keluar' ? 'keluar dari' : 'masuk ke';

        return "<p>Nasabah Yth,</p><p>Dana Rp {$nominal} {$kata} rekening ***1234 pada {$waktu}. Ket.: {$ket}</p>"
            . '<p>JANGAN MEMBERIKAN kode OTP kepada siapa pun.</p>';
    }

    private function email(string $id, string $isi, string $from = 'BankBRI@bri.co.id'): void
    {
        $this->kotak[] = ['message_id' => $id, 'email_at' => now(), 'subject' => 'Notification BRI', 'from' => strtolower($from), 'html' => $isi];
    }

    private function svc(): BankEmailMutasiService
    {
        return app(BankEmailMutasiService::class);
    }

    public function test_membaca_email_keluar_dan_masuk(): void
    {
        $k = BankEmailMutasiService::bacaBri($this->isi('1.000.000,00', 'keluar', '15/12/26 17:49:24', 'NBMB PEMILIK TOKO TO PENERIMA CONTOH'));
        $this->assertSame(1000000.0, $k['amount']);
        $this->assertSame('keluar', $k['arah']);
        $this->assertSame('1234', $k['rekening']);
        $this->assertSame('2026-12-15 17:49:24', $k['waktu']->format('Y-m-d H:i:s'));
        $this->assertSame('NBMB PEMILIK TOKO TO PENERIMA CONTOH', $k['keterangan']);

        $m = BankEmailMutasiService::bacaBri($this->isi('2.345,67', 'masuk', '01/12/26 08:05:00', 'BUNGA'));
        $this->assertSame(2345.67, $m['amount']);
        $this->assertSame('masuk', $m['arah']);

        $this->assertNull(BankEmailMutasiService::bacaBri('<p>Promo BRImo akhir tahun!</p>'));
    }

    public function test_kunci_membuang_nomor_acak(): void
    {
        $this->assertSame(
            BankEmailMutasiService::kunci('NBMB532659XXXXXXXX82 PEMILIK TO TOKO LISTRIK'),
            BankEmailMutasiService::kunci('NBMB998877XXXXXXXX11 PEMILIK TO TOKO LISTRIK'),
        );
        $this->assertSame('QRIS#12345', BankEmailMutasiService::kunci('QRIS3456#12345 WARUNG CONTOH REF 998877'));
    }

    public function test_tarik_menyimpan_sekali_dan_menolak_pengirim_tiruan(): void
    {
        $this->email('<a1@bri>', $this->isi('150.000,00', 'keluar', '15/12/26 10:00:00', 'NBMB PEMILIK TO TOKO LISTRIK'));
        $this->email('<a2@evil>', $this->isi('9.999.000,00', 'keluar', '15/12/26 10:05:00', 'PALSU'), 'bankbri@bri.co.id.evil.id');

        $this->svc()->tarik();
        $this->svc()->tarik(); // email yang sama terbaca lagi

        $this->assertSame(1, BankEmailMutation::count());
        $m = BankEmailMutation::first();
        $this->assertSame($this->bri->id, (int) $m->cash_account_id);
        $this->assertSame('150000.00', (string) $m->amount);
        $this->assertCount(1, $this->terkirim, 'Mutasi 10:00 sudah lewat 2 jam → dikirim, tapi hanya sekali');
    }

    public function test_menunggu_dua_jam_sebelum_mengirim(): void
    {
        $this->email('<b1@bri>', $this->isi('75.000,00', 'keluar', '15/12/26 19:00:00', 'NBMB PEMILIK TO TOKO'));
        $this->svc()->tarik();
        $this->assertCount(0, $this->terkirim);

        Carbon::setTestNow('2026-12-15 21:30:00');
        $this->svc()->ingatkan();
        $this->assertCount(1, $this->terkirim);
        $this->assertStringContainsString('Rp75.000', $this->terkirim[0]['teks']);
    }

    public function test_tidak_dikirim_bila_sudah_ada_di_buku(): void
    {
        $this->catatanTangan(150000, '2026-12-15');
        $this->email('<c1@bri>', $this->isi('150.000,00', 'keluar', '15/12/26 10:00:00', 'NBMB PEMILIK TO TOKO'));

        $this->svc()->tarik();

        $this->assertCount(0, $this->terkirim);
        $this->assertSame(BankEmailMutation::SUDAH_ADA, BankEmailMutation::first()->status);
    }

    public function test_pencairan_lazada_dicatat_otomatis(): void
    {
        $lazada = Account::firstOrCreate(['code' => '1293'], ['name' => 'Saldo Penjualan Lazada', 'type' => 'asset', 'normal_balance' => 'debit', 'is_cash_account' => 1, 'is_active' => 1]);
        $this->email('<lz1@bri>', $this->isi('222.204,00', 'masuk', '14/12/26 09:51:21', 'CN#PT ECART W#CITIIDJX#ID00XXXXXX-202612'));
        $this->email('<lz2@bri>', $this->isi('91.051,00', 'masuk', '15/12/26 09:00:00', 'PT ECART WEBPORTAL INDONESIA-CITIBANK-ID'));
        $this->catatanTransferLazada($lazada, 91051, '2026-12-15'); // yang kedua sudah dicatat tangan

        $this->svc()->tarik();
        $this->svc()->tarik();

        $this->assertCount(0, $this->terkirim, 'Tidak ada tombol yang dikirim');
        $this->assertSame(2, DB::table('bank_transfers')->count(), 'Satu catatan tangan + satu otomatis, tidak dobel');
        $m = BankEmailMutation::where('message_id', '<lz1@bri>')->first();
        $this->assertSame(BankEmailMutation::TERCATAT, $m->status);
        $bt = DB::table('bank_transfers')->find($m->dokumen_id);
        $this->assertSame($lazada->id, (int) $bt->from_account_id);
        $this->assertSame($this->bri->id, (int) $bt->to_account_id);
        $this->assertEquals(222204, $bt->amount);
        $this->assertSame(BankEmailMutation::SUDAH_ADA, BankEmailMutation::where('message_id', '<lz2@bri>')->value('status'));
    }

    private function catatanTransferLazada(Account $lazada, float $nominal, string $tgl): void
    {
        $svc = app(\App\Modules\Finance\Services\BankTransferService::class);
        $svc->post($svc->createDraft(['date' => $tgl, 'from_account_id' => $lazada->id, 'to_account_id' => $this->bri->id, 'amount' => $nominal]));
    }

    public function test_transfer_dengan_admin_dianggap_sudah_ada(): void
    {
        $bsi = Account::firstOrCreate(['code' => '1002'], ['name' => 'Bank BSI', 'type' => 'asset', 'normal_balance' => 'debit', 'is_cash_account' => 1, 'is_active' => 1]);
        $admin = Account::firstOrCreate(['code' => '5103'], ['name' => 'Beban Admin Bank', 'type' => 'expense', 'normal_balance' => 'debit', 'is_cash_account' => 0, 'is_active' => 1]);
        $svc = app(\App\Modules\Finance\Services\BankTransferService::class);
        $svc->post($svc->createDraft([
            'date' => '2026-12-15', 'from_account_id' => $this->bri->id, 'to_account_id' => $bsi->id,
            'amount' => 11000000, 'admin_fee' => 6500, 'admin_fee_account_id' => $admin->id, 'fee_borne_by' => 'source',
        ]));
        $this->email('<t1@bri>', $this->isi('11.000.000,00', 'keluar', '15/12/26 10:00:00', 'NBMB#TRFMP'));

        $this->svc()->tarik();

        $this->assertCount(0, $this->terkirim);
        $this->assertSame(BankEmailMutation::SUDAH_ADA, BankEmailMutation::first()->status);
    }

    public function test_nominal_mirip_diberi_tanda_salah_ketik(): void
    {
        $this->catatanTangan(220899, '2026-12-15');
        $this->email('<d1@bri>', $this->isi('220.890,00', 'keluar', '15/12/26 10:00:00', 'NBMB PEMILIK TO TOKO'));

        $this->svc()->tarik();

        $this->assertCount(1, $this->terkirim);
        $this->assertStringContainsString('salah ketik', $this->terkirim[0]['teks']);
    }

    public function test_tombol_akun_mencatat_pengeluaran_dan_mengingat(): void
    {
        $this->email('<e1@bri>', $this->isi('150.000,00', 'keluar', '15/12/26 10:00:00', 'NBMB111XXXXX22 PEMILIK TO TOKO LISTRIK'));
        $this->svc()->tarik();
        $m = BankEmailMutation::first();

        [$jawab] = $this->svc()->tombol("mb:a:{$m->id}:{$this->beban->id}", $this->owner, '111', 501);
        $this->assertStringStartsWith('Tercatat', $jawab);

        $m->refresh();
        $this->assertSame(BankEmailMutation::TERCATAT, $m->status);
        $this->assertSame('cash_disbursement', $m->dokumen_type);
        $this->assertSame(1, DB::table('cash_disbursements')->count());
        $this->assertEquals(150000, DB::table('journal_lines')->where('id', $m->journal_line_id)->value('credit'));

        // Klik kedua (owner lain / klik ganda) tidak membuat dokumen baru.
        [$jawab2] = $this->svc()->tombol("mb:a:{$m->id}:{$this->beban->id}", $this->owner, '111', 501);
        $this->assertSame('Sudah diproses sebelumnya.', $jawab2);
        $this->assertSame(1, DB::table('cash_disbursements')->count());

        // Mutasi berikutnya dengan keterangan serupa → akun tadi muncul sebagai saran ⭐.
        $this->email('<e2@bri>', $this->isi('160.000,00', 'keluar', '15/12/26 11:00:00', 'NBMB999XXXXX33 PEMILIK TO TOKO LISTRIK'));
        $this->svc()->tarik();
        $tombol = end($this->terkirim)['tombol']['inline_keyboard'];
        $this->assertSame('⭐ Beban Listrik', $tombol[0][0]['text']);
    }

    public function test_tombol_masuk_mencatat_pemasukan(): void
    {
        $this->email('<f1@bri>', $this->isi('2.345,00', 'masuk', '15/12/26 10:00:00', 'BUNGA'));
        $this->svc()->tarik();
        $m = BankEmailMutation::first();

        $this->svc()->tombol("mb:a:{$m->id}:{$this->pendapatan->id}", $this->owner, '111', 501);

        $this->assertSame('cash_receipt', $m->refresh()->dokumen_type);
        $this->assertEquals(2345, DB::table('journal_lines')->where('id', $m->journal_line_id)->value('debit'));
    }

    public function test_tombol_transfer_membuat_transfer_bank(): void
    {
        $this->email('<g1@bri>', $this->isi('500.000,00', 'keluar', '15/12/26 10:00:00', 'NBMB PEMILIK TO PEMILIK BCA'));
        $this->svc()->tarik();
        $m = BankEmailMutation::first();

        $this->svc()->tombol("mb:tf:{$m->id}:{$this->bca->id}:0", $this->owner, '111', 501);

        $m->refresh();
        $this->assertSame('bank_transfer', $m->dokumen_type);
        $bt = DB::table('bank_transfers')->first();
        $this->assertSame($this->bri->id, (int) $bt->from_account_id);
        $this->assertSame($this->bca->id, (int) $bt->to_account_id);
    }

    public function test_transfer_keluar_menanyakan_biaya_admin(): void
    {
        $admin = Account::firstOrCreate(['code' => '5103'], ['name' => 'Beban Administrasi Bank', 'type' => 'expense', 'normal_balance' => 'debit', 'is_cash_account' => 0, 'is_active' => 1]);
        $this->email('<tf1@bri>', $this->isi('11.000.000,00', 'keluar', '15/12/26 10:00:00', 'NBMB#TRFMP'));
        $this->svc()->tarik();
        $m = BankEmailMutation::first();

        // Pilih rekening tujuan → belum dicatat, muncul pilihan biaya.
        $this->svc()->tombol("mb:t:{$m->id}:{$this->bca->id}", $this->owner, '111', 501);
        $this->assertSame(0, DB::table('bank_transfers')->count());
        $this->assertStringContainsString('biaya admin', end($this->diedit));

        $this->svc()->tombol("mb:tf:{$m->id}:{$this->bca->id}:6500", $this->owner, '111', 501);

        $bt = DB::table('bank_transfers')->first();
        $this->assertEquals(6500, $bt->admin_fee);
        $this->assertSame($admin->id, (int) $bt->admin_fee_account_id);
        $this->assertEquals(11006500, DB::table('journal_lines')->where('journal_id', $bt->journal_id)->where('account_id', $this->bri->id)->value('credit'));
        $this->assertSame(BankEmailMutation::TERCATAT, $m->refresh()->status);

        // Biaya di luar pilihan (data tombol diutak-atik) diabaikan, bukan dibukukan.
        $this->email('<tf2@bri>', $this->isi('50.000,00', 'keluar', '15/12/26 11:00:00', 'NBMB#TRFMP'));
        $this->svc()->tarik();
        $m2 = BankEmailMutation::where('message_id', '<tf2@bri>')->first();
        $this->svc()->tombol("mb:tf:{$m2->id}:{$this->bca->id}:99999", $this->owner, '111', 502);
        $this->assertEquals(0, DB::table('bank_transfers')->orderByDesc('id')->value('admin_fee'));
    }

    public function test_dicatat_admin_sebelum_tombol_ditekan_tidak_dobel(): void
    {
        $this->email('<h1@bri>', $this->isi('150.000,00', 'keluar', '15/12/26 10:00:00', 'NBMB PEMILIK TO TOKO'));
        $this->svc()->tarik();
        $m = BankEmailMutation::first();
        $this->catatanTangan(150000, '2026-12-15'); // admin mencatat setelah pesan terkirim

        [$jawab, $alert] = $this->svc()->tombol("mb:a:{$m->id}:{$this->beban->id}", $this->owner, '111', 501);

        $this->assertTrue($alert);
        $this->assertStringContainsString('tidak dibuat lagi', $jawab);
        $this->assertSame(1, DB::table('cash_disbursements')->count());
        $this->assertSame(BankEmailMutation::SUDAH_ADA, $m->refresh()->status);
    }

    public function test_abaikan(): void
    {
        $this->email('<i1@bri>', $this->isi('10.000,00', 'keluar', '15/12/26 10:00:00', 'BIAYA ADM'));
        $this->svc()->tarik();
        $m = BankEmailMutation::first();

        $this->svc()->tombol("mb:x:{$m->id}", $this->owner, '111', 501);

        $this->assertSame(BankEmailMutation::DIABAIKAN, $m->refresh()->status);
        $this->assertSame(0, DB::table('cash_disbursements')->count());
    }

    public function test_tanggal_mulai_membatasi_mutasi_lama(): void
    {
        PaymentSetting::first()->forceFill(['mutasi_mulai' => '2026-12-10'])->save();
        $this->email('<j1@bri>', $this->isi('10.000,00', 'keluar', '05/12/26 10:00:00', 'LAMA'));
        $this->email('<j2@bri>', $this->isi('20.000,00', 'keluar', '12/12/26 10:00:00', 'BARU'));

        $this->svc()->tarik();

        $this->assertSame(['BARU'], BankEmailMutation::pluck('keterangan')->all());
    }

    public function test_halaman_pengaturan_dan_sakelar(): void
    {
        $this->get(route('settings.payment.edit'))->assertOk()->assertSee('Pengingat Mutasi Bank');

        $this->post(route('settings.payment.mutasi'), ['mutasi_mulai' => '2026-12-01'])->assertRedirect();
        $ps = PaymentSetting::first();
        $this->assertFalse($ps->mutasi_email_aktif);
        $this->assertSame('2026-12-01', $ps->mutasi_mulai->toDateString());
    }

    public function test_tombol_tarik_sekarang_berjalan_setelah_halaman_kembali(): void
    {
        $this->email('<k1@bri>', $this->isi('10.000,00', 'keluar', '15/12/26 10:00:00', 'BIAYA ADM'));

        $this->post(route('settings.payment.mutasi-tarik'))->assertRedirect()->assertSessionHas('success');

        $this->assertSame(1, BankEmailMutation::count());
        $this->assertNotNull(PaymentSetting::first()->mutasi_cek_at);
    }

    public function test_tidak_berjalan_bersamaan(): void
    {
        $kunci = \Illuminate\Support\Facades\Cache::lock('bank-mutasi-email', 600);
        $kunci->get();
        $this->email('<l1@bri>', $this->isi('10.000,00', 'keluar', '15/12/26 10:00:00', 'BIAYA ADM'));

        $r = $this->svc()->tarik();

        $this->assertStringContainsString('masih berjalan', $r['pesan']);
        $this->assertSame(0, BankEmailMutation::count());
        $kunci->release();
    }

    /** Email BCA rekaan berbentuk tabel seperti aslinya. */
    private function bca(array $baris): string
    {
        $tr = '';
        foreach ($baris as $label => $nilai) {
            $tr .= "<tr><td>{$label}</td><td>:</td><td>{$nilai}</td></tr>";
        }

        return '<p>Hai PEMILIK TOKO,</p><p>Anda baru saja melakukan transaksi dengan menggunakan fasilitas myBCA.</p>'
            . "<table>{$tr}</table><p>Mohon simpan email ini sebagai referensi transaksi Anda.</p>";
    }

    private function aturBca(): void
    {
        $ps = PaymentSetting::first();
        $ps->forceFill(['bank_accounts' => array_merge($ps->bank_accounts, [
            ['bank_name' => 'BCA', 'account_number' => '8888123456', 'account_holder' => 'PEMILIK TOKO', 'cash_account_id' => $this->bca->id],
        ])])->save();
    }

    public function test_membaca_email_bca_transfer_kartu_dan_pajak(): void
    {
        $t = BankEmailMutasiService::bacaBca($this->bca([
            'Status' => 'Berhasil', 'Tanggal Transaksi' => '01 Des 2026 11:38:27', 'Jenis Transfer' => 'Transfer ke rekening BCA',
            'Dari Rekening' => '8888xxxx56', 'Rekening Tujuan' => '1111222233', 'Nama Penerima' => 'KARYAWAN CONTOH',
            'Nominal Tujuan' => 'IDR 3,552,800.00', 'Berita' => '-', 'Nomor Referensi' => 'REF0001TRF',
        ]));
        $this->assertSame(3552800.0, $t['amount']);
        $this->assertSame('keluar', $t['arah']);
        $this->assertSame('2026-12-01 11:38:27', $t['waktu']->format('Y-m-d H:i:s'));
        $this->assertSame('8888xxxx56', $t['rekening']);
        $this->assertSame('REF0001TRF', $t['referensi']);
        $this->assertStringContainsString('KARYAWAN CONTOH', $t['keterangan']);
        $this->assertSame('TRANSFER KE REKENING BCA 1111222233', $t['kunci']);

        $k = BankEmailMutasiService::bacaBca($this->bca([
            'Status' => 'Berhasil', 'Tanggal Transaksi' => '04 Des 2026 11:17:11', 'Jenis Transaksi' => 'Kartu Kredit &amp; Paylater - BCA',
            'Sumber Dana' => '8888****56', 'No. Kartu / No. Customer' => '0000000019****78', 'Nama' => 'PEMILIK TOKO',
            'Jumlah Tagihan' => 'IDR 2,808,903.00', 'Total Bayar' => 'IDR 2,808,903.00', 'Sisa Tagihan' => 'IDR 0.00',
            'Nomor Referensi' => 'REF0002TPP',
        ]));
        $this->assertSame(2808903.0, $k['amount']);
        $this->assertStringStartsWith('Kartu Kredit & Paylater - BCA', $k['keterangan']);

        $pajak = ['Tanggal Transaksi' => '15 Des 2026 10:37:16', 'Jenis Transaksi' => 'MPN - Penerimaan Negara',
            'Sumber Dana' => '8888****56', 'Kode Billing' => '000111222333444', 'Jumlah Setoran' => 'IDR 235,090.00', 'No. Referensi' => 'REF0003TPP'];
        $this->assertNull(BankEmailMutasiService::bacaBca($this->bca(['Status' => 'Dalam Proses'] + $pajak)));
        $p = BankEmailMutasiService::bacaBca($this->bca(['Status' => 'Berhasil'] + $pajak));
        $this->assertSame(235090.0, $p['amount']);
        $this->assertSame('MPN - PENERIMAAN NEGARA', $p['kunci'], 'Kode billing berganti tiap setoran → tidak masuk kunci');
    }

    public function test_tarik_bca_masuk_buku_bca_dan_referensi_kembar_disimpan_sekali(): void
    {
        $this->aturBca();
        $isi = fn ($status) => $this->bca([
            'Status' => $status, 'Tanggal Transaksi' => '15 Des 2026 10:37:16', 'Jenis Transaksi' => 'MPN - Penerimaan Negara',
            'Sumber Dana' => '8888****56', 'Jumlah Setoran' => 'IDR 235,090.00', 'No. Referensi' => 'REF0003TPP',
        ]);
        $this->email('<bca1@bca>', $isi('Dalam Proses'), 'bca@bca.co.id');
        $this->email('<bca2@bca>', $isi('Berhasil'), 'bca@bca.co.id');
        $this->email('<bca3@bca>', $isi('Berhasil'), 'bca@bca.co.id');   // kalau BCA mengirim ulang
        $this->email('<bca4@evil>', $isi('Berhasil'), 'bca@bca.co.id.evil.id');

        $this->svc()->tarik();

        $this->assertSame(1, BankEmailMutation::count());
        $m = BankEmailMutation::first();
        $this->assertSame('bca', $m->bank);
        $this->assertSame($this->bca->id, (int) $m->cash_account_id);
        $this->assertCount(1, $this->terkirim);
        $this->assertStringContainsString('BCA keluar Rp235.090', $this->terkirim[0]['teks']);

        $this->svc()->tombol("mb:a:{$m->id}:{$this->beban->id}", $this->owner, '111', 501);
        $this->assertEquals(235090, DB::table('journal_lines')->where('id', $m->refresh()->journal_line_id)->value('credit'));
        $this->assertSame($this->bca->id, (int) DB::table('journal_lines')->where('id', $m->journal_line_id)->value('account_id'));
    }

    /** Pengeluaran tangan dari BRI lewat jalur biasa (bukan dari email). */
    private function catatanTangan(float $nominal, string $tgl): void
    {
        $svc = app(\App\Modules\Finance\Services\CashDisbursementService::class);
        $svc->post($svc->createDraft([
            'date' => $tgl, 'type' => 'general', 'cash_account_id' => $this->bri->id, 'reference' => 'manual',
            'lines' => [['account_id' => $this->beban->id, 'amount' => $nominal, 'description' => 'manual']],
        ]));
    }
}
