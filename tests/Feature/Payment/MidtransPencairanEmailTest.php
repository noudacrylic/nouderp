<?php

namespace Tests\Feature\Payment;

use App\Core\Accounting\Account;
use App\Core\Journal\Journal;
use App\Models\MidtransPayout;
use App\Models\MidtransSetting;
use App\Models\User;
use App\Modules\Finance\Models\BankTransfer;
use App\Modules\Finance\Services\BankTransferService;
use App\Modules\Notifications\Services\TelegramNotifier;
use App\Modules\Payment\Services\MidtransPayoutMailbox;
use App\Modules\Payment\Services\MidtransPayoutService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Pencairan Midtrans dicatat dari email "Payout Request" (Sep–Nov 2026 tak tercatat
 * sama sekali: 71 transfer, Rp115,8 jt). Yang dijaga: nominal = Net Payout Amount,
 * satu email/nomor payout tak pernah jadi dua transfer, catatan tangan ditautkan,
 * email asing & tak terbaca tidak pernah dibukukan.
 */
class MidtransPencairanEmailTest extends TestCase
{
    use RefreshDatabase;

    private Account $midtrans;
    private Account $bca;
    private array $kabar = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-15 10:00:00');

        $this->midtrans = Account::firstOrCreate(['code' => '1111'], ['name' => 'Saldo Midtrans', 'type' => 'asset', 'normal_balance' => 'debit', 'is_cash_account' => 1]);
        $this->bca = Account::firstOrCreate(['code' => '1102'], ['name' => 'Bank BCA', 'type' => 'asset', 'normal_balance' => 'debit', 'is_cash_account' => 1]);
        Account::firstOrCreate(['code' => '6100'], ['name' => 'Beban Admin Bank', 'type' => 'expense', 'normal_balance' => 'debit']);

        MidtransSetting::singleton()->forceFill([
            'cash_account_id'        => $this->midtrans->id,
            'payout_bank_account_id' => $this->bca->id,
            'payout_gmail'           => 'toko@gmail.com',
            'payout_sandi'           => 'abcdefghijklmnop',
            'payout_email_aktif'     => true,
        ])->save();

        $this->mock(TelegramNotifier::class, function ($m) {
            $m->shouldReceive('notifyOwners')->andReturnUsing(function ($teks) {
                $this->kabar[] = $teks;

                return 1;
            });
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Potongan isi email asli 14 Des 2026 (tabel HTML Midtrans). */
    private function html(string $payout = 'P788597990', string $bersih = '496.500,00', string $rekening = '1234567890'): string
    {
        return <<<HTML
        <p>Hi Noud Acrylic Shop,</p>
        <p>Your payout <b>{$payout}</b> has been processed successfully. The funds will be transferred to your registered bank account.</p>
        <table>
          <tr><th>Payout Summary</th></tr>
          <tr><td>Gross payout amount</td><td>Rp 500.000,00</td></tr>
          <tr><td>MDR</td><td>-Rp 3.500,00</td></tr>
          <tr><td>Transaction fee</td><td>Rp 0,00</td></tr>
          <tr><td>Refund</td><td>Rp 0,00</td></tr>
          <tr><td>Transfer fee</td><td>Rp 0,00</td></tr>
          <tr><td><b>Net (Rounded) Payout Amount</b></td><td>Rp&nbsp;{$bersih}</td></tr>
        </table>
        <table>
          <tr><td>Account No</td><td>{$rekening}</td></tr>
          <tr><td>Account Name</td><td>PEMILIK TOKO</td></tr>
          <tr><td>Bank Name</td><td>PT. BANK CENTRAL ASIA TBK.</td></tr>
        </table>
        HTML;
    }

    private function email(string $id, string $tanggal = '2026-12-14 04:55:00', array $ubah = []): array
    {
        return array_merge([
            'message_id' => $id,
            'email_at'   => Carbon::parse($tanggal),
            'subject'    => 'Payout Request',
            'from'       => 'midtrans <noreply@midtrans.com>',
            'html'       => $this->html(),
        ], $ubah);
    }

    /** Kotak surat palsu: tarik() tidak pernah menyentuh Gmail sungguhan di tes. */
    private function kotakSurat(array $email): void
    {
        $this->app->instance(MidtransPayoutMailbox::class, new class($email) extends MidtransPayoutMailbox {
            public ?Carbon $sejakDiminta = null;

            public function __construct(private array $email) {}

            public function ambil(string $gmail, string $sandi, Carbon $sejak): array
            {
                $this->sejakDiminta = $sejak;

                return $this->email;
            }
        });
    }

    public function test_gmail_gagal_sesaat_tidak_alarm_gagal_enam_jam_baru_dikabari(): void
    {
        $this->app->instance(MidtransPayoutMailbox::class, new class extends MidtransPayoutMailbox {
            public function __construct() {}

            public function ambil(string $gmail, string $sandi, Carbon $sejak): array
            {
                throw new \RuntimeException('connection timed out');
            }
        });
        $svc = app(MidtransPayoutService::class);

        $this->assertFalse($svc->tarik()['ok']);
        Carbon::setTestNow('2026-12-15 13:00:00');
        $svc->tarik();
        $this->assertCount(0, $this->kabar, 'Gangguan < 6 jam: diam');

        Carbon::setTestNow('2026-12-15 16:30:00');
        $svc->tarik();
        $svc->tarik();
        $this->assertCount(1, $this->kabar, 'Gagal terus ≥ 6 jam: dikabari sekali');
        $this->assertStringContainsString('sejak 15/12 10:00', $this->kabar[0]);
    }

    public function test_isi_email_terbaca_nominal_bersih_bukan_bruto(): void
    {
        $isi = MidtransPayoutService::baca($this->html());

        $this->assertSame('P788597990', $isi['payout_id']);
        $this->assertSame(496500.0, $isi['net']);
        $this->assertSame(500000.0, $isi['gross']);
        $this->assertSame(3500.0, $isi['mdr']);
        $this->assertSame('1234567890', $isi['rekening']);

        $this->assertNull(MidtransPayoutService::baca('<p>Your payment link has expired</p>'), 'Email lain → null, jangan menebak');
        $this->assertNull(MidtransPayoutService::baca('<p>Your payout P123456 failed.</p>'), 'Tanpa nominal bersih → null');
    }

    public function test_email_jadi_transfer_saldo_midtrans_ke_bca_yang_diposting(): void
    {
        $baris = app(MidtransPayoutService::class)->catat($this->email('<a@midtrans>'));

        $this->assertSame(MidtransPayout::DICATAT, $baris->status);
        $bt = BankTransfer::findOrFail($baris->bank_transfer_id);
        $this->assertSame('posted', $bt->status);
        $this->assertSame('2026-12-14', Carbon::parse($bt->date)->toDateString());
        $this->assertEquals(496500, (float) $bt->amount);
        $this->assertSame($this->midtrans->id, (int) $bt->from_account_id);
        $this->assertSame($this->bca->id, (int) $bt->to_account_id);
        $this->assertStringContainsString('P788597990', $bt->reference);

        $jurnal = Journal::where('reference_type', 'bank_transfer')->where('reference_id', $bt->id)->firstOrFail();
        $baris1111 = DB::table('journal_lines')->where('journal_id', $jurnal->id)->where('account_id', $this->midtrans->id)->first();
        $barisBca = DB::table('journal_lines')->where('journal_id', $jurnal->id)->where('account_id', $this->bca->id)->first();
        $this->assertEquals(496500, (float) $baris1111->credit);
        $this->assertEquals(496500, (float) $barisBca->debit);
    }

    public function test_email_terbaca_ulang_atau_kembar_tidak_menggandakan_transfer(): void
    {
        $svc = app(MidtransPayoutService::class);
        $svc->catat($this->email('<a@midtrans>'));
        $svc->catat($this->email('<a@midtrans>'));
        $kembar = $svc->catat($this->email('<diteruskan@gmail>')); // nomor payout sama, email lain

        $this->assertSame(1, BankTransfer::count());
        $this->assertSame(MidtransPayout::SUDAH_ADA, $kembar->status);
    }

    public function test_pencairan_yang_sudah_dicatat_tangan_ditautkan_bukan_dibuat_lagi(): void
    {
        $svc = app(BankTransferService::class);
        $manual = $svc->createDraft(['date' => '2026-12-14', 'from_account_id' => $this->midtrans->id,
            'to_account_id' => $this->bca->id, 'amount' => 496500, 'admin_fee' => 0]);
        $svc->post($manual);

        $baris = app(MidtransPayoutService::class)->catat($this->email('<a@midtrans>'));

        $this->assertSame(MidtransPayout::SUDAH_ADA, $baris->status);
        $this->assertSame($manual->id, $baris->bank_transfer_id);
        $this->assertSame(1, BankTransfer::count());
    }

    public function test_email_tak_terbaca_gagal_dan_owner_dikabari_sekali(): void
    {
        $svc = app(MidtransPayoutService::class);
        $rusak = $this->email('<b@midtrans>', ubah: ['html' => '<p>Format baru Midtrans</p>']);
        $svc->catat($rusak);
        $svc->catat($rusak); // jam berikutnya: masih gagal, tapi tidak dikabari ulang

        $this->assertSame(MidtransPayout::GAGAL, MidtransPayout::where('message_id', '<b@midtrans>')->value('status'));
        $this->assertSame(0, BankTransfer::count());
        $this->assertCount(1, $this->kabar);
    }

    public function test_tarik_mengabaikan_pengirim_lain_dan_email_sebelum_tanggal_mulai(): void
    {
        MidtransSetting::singleton()->forceFill(['payout_mulai' => '2026-12-01'])->save();
        $this->kotakSurat([
            $this->email('<lama@midtrans>', '2026-11-30 04:55:00', ['html' => $this->html('P111111')]),
            $this->email('<palsu@x>', ubah: ['from' => 'penipu <noreply@midtrans.com.evil.id>', 'html' => $this->html('P222222')]),
            $this->email('<baru@midtrans>', '2026-12-02 04:55:00', ['html' => $this->html('P333333')]),
        ]);

        $r = app(MidtransPayoutService::class)->tarik();

        $this->assertTrue($r['ok']);
        $this->assertSame(1, $r['dicatat']);
        $this->assertSame(['P333333'], BankTransfer::pluck('reference')->map(fn ($x) => str_replace('Pencairan Midtrans ', '', $x))->all());
        $this->assertSame('2026-12-01', app(MidtransPayoutMailbox::class)->sejakDiminta->toDateString(), 'Jendela 35 hari dipangkas ke tanggal mulai');
        $this->assertNotNull(MidtransSetting::singleton()->payout_cek_at);
    }

    public function test_perintah_terjadwal_diam_bila_sakelar_mati(): void
    {
        MidtransSetting::singleton()->forceFill(['payout_email_aktif' => false])->save();
        $this->kotakSurat([$this->email('<a@midtrans>')]);

        $this->artisan('midtrans:catat-pencairan')->assertSuccessful();
        $this->assertSame(0, BankTransfer::count());

        $this->artisan('midtrans:catat-pencairan --paksa')->assertSuccessful();
        $this->assertSame(1, BankTransfer::count());
    }

    public function test_sandi_aplikasi_disimpan_terenkripsi_tanpa_spasi_dan_tak_terhapus_bila_kosong(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $beban = Account::firstOrCreate(['code' => '5290'], ['name' => 'Beban Midtrans', 'type' => 'expense']);
        $isian = fn (array $x) => array_merge([
            'link_expiry_days' => 7, 'qris_expiry_minutes' => 30, 'va_fee' => 4000, 'qris_fee_percent' => 0.7,
            'customer_fee_threshold' => 0, 'customer_fee_amount' => 0, 'active_channels' => ['qris'],
            'cash_account_id' => $this->midtrans->id, 'fee_account_id' => $beban->id,
            'payout_email_aktif' => 1, 'payout_gmail' => 'toko@gmail.com', 'payout_bank_account_id' => $this->bca->id,
        ], $x);

        $this->actingAs($admin)->post(route('settings.midtrans.update'), $isian(['payout_sandi' => 'wxyz abcd efgh ijkl']))
            ->assertSessionHasNoErrors();
        $this->assertSame('wxyzabcdefghijkl', MidtransSetting::singleton()->payout_sandi);
        $mentah = DB::table('midtrans_settings')->value('payout_sandi');
        $this->assertStringNotContainsString('wxyz', $mentah, 'Sandi di basis data harus terenkripsi');

        $this->actingAs($admin)->post(route('settings.midtrans.update'), $isian(['payout_sandi' => '']))
            ->assertSessionHasNoErrors();
        $this->assertSame('wxyzabcdefghijkl', MidtransSetting::singleton()->fresh()->payout_sandi, 'Kolom kosong = sandi lama dipertahankan');

        app(MidtransPayoutService::class)->catat($this->email('<a@midtrans>'));
        $this->actingAs($admin)->get(route('settings.midtrans.edit'))
            ->assertOk()->assertSee('Pencairan ke Bank')->assertSee('P788597990')->assertDontSee('wxyzabcdefghijkl');
    }
}
