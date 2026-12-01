<?php

namespace Tests\Feature\Assistant;

use App\Core\Accounting\Account;
use App\Core\Journal\JournalLine;
use App\Models\User;
use App\Modules\Assistant\Services\AiAccountantService;
use App\Modules\SDM\Models\Karyawan;
use App\Modules\SDM\Models\PayrollSetting;
use App\Modules\SDM\Models\PeriodePenggajian;
use App\Modules\SDM\Models\SalaryPayment;
use App\Modules\SDM\Models\SlipGaji;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Bot Telegram: bukti transfer gaji → dicocokkan ke slip → Bayar Gaji diposting.
 * Claude dipalsukan — yang diuji penjagaan ERP-nya (cocok slip, anti dobel, /batal).
 */
class BotBayarGajiTest extends TestCase
{
    use RefreshDatabase;

    private const CHAT = '5002';

    private User $owner;
    private Account $kas;
    private Account $bebanGaji;
    private Karyawan $budi;
    private SlipGaji $slip;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.anthropic.key' => 'KUNCI-UJI', 'services.telegram.token' => 'TOKEN-UJI']);
        $this->owner = User::factory()->create(['role' => 'super_admin', 'is_active' => true, 'telegram_chat_id' => self::CHAT]);
        Auth::login($this->owner);

        \App\Core\Period\AccountingPeriod::firstOrCreate(
            ['year' => (int) now()->year, 'month' => (int) now()->month],
            ['start_date' => now()->startOfMonth()->toDateString(), 'end_date' => now()->endOfMonth()->toDateString(), 'status' => 'open']
        );

        $this->kas = Account::firstOrCreate(['code' => '1199'], ['name' => 'Bank BCA Uji', 'type' => 'asset', 'normal_balance' => 'debit', 'is_active' => true]);
        $this->kas->forceFill(['is_cash_account' => true, 'account_category' => 'cash'])->save();
        $this->bebanGaji = Account::firstOrCreate(['code' => '5398'], ['name' => 'Beban Gaji Uji', 'type' => 'expense', 'normal_balance' => 'debit', 'is_active' => true]);
        // singleton() mencari id=1; auto-increment DB uji tak di-reset antar-tes, jadi id dipaksa.
        PayrollSetting::query()->forceCreate(['id' => 1, 'expense_salary_account_id' => $this->bebanGaji->id]);

        $this->budi = Karyawan::create([
            'staf_code' => 'BDI', 'name' => 'Budi', 'is_active' => true,
            'bank_name' => 'BCA', 'bank_account_number' => '1234567', 'bank_account_holder' => 'BUDI SANTOSO',
        ]);
        $this->slip = $this->slipUntuk($this->budi, 3_907_009);
    }

    private function slipUntuk(Karyawan $k, float $nett, int $bulan = 11, int $tahun = 2026): SlipGaji
    {
        $periode = PeriodePenggajian::firstOrCreate(['bulan' => $bulan, 'tahun' => $tahun], [
            'code' => "PG-{$tahun}-{$bulan}", 'label' => "{$bulan}/{$tahun}",
            'start_date' => "{$tahun}-{$bulan}-01", 'end_date' => "{$tahun}-{$bulan}-28", 'status' => 'open',
        ]);

        return SlipGaji::create([
            'periode_id' => $periode->id, 'karyawan_id' => $k->id, 'code' => "SG-{$k->staf_code}-{$bulan}",
            'subtotal' => $nett, 'total_komponen_earning' => 0, 'total_gaji' => $nett,
        ]);
    }

    /** @param array<int, array> $jawaban isi `content` tiap balasan Claude, berurutan */
    private function claude(array ...$jawaban): void
    {
        $urutan = Http::sequence();
        foreach ($jawaban as $isi) {
            $pakaiTool = collect($isi)->contains('type', 'tool_use');
            $urutan->push(['content' => $isi, 'stop_reason' => $pakaiTool ? 'tool_use' : 'end_turn']);
        }
        Http::fake(['api.anthropic.com/*' => $urutan, 'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
    }

    private function bot(string $teks, ?array $foto = null): string
    {
        return app(AiAccountantService::class)->handle($this->owner, self::CHAT, $teks, $foto);
    }

    private function tool(string $nama, array $input): array
    {
        return [['type' => 'tool_use', 'id' => 'toolu_' . uniqid(), 'name' => $nama, 'input' => $input]];
    }

    private function teks(string $t): array
    {
        return [['type' => 'text', 'text' => $t]];
    }

    /** Hasil tool yang dikirim balik ke Claude pada permintaan ke-$i. */
    private function hasilTool(int $i): string
    {
        $data = Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'anthropic'))[$i][0]->data();

        return (string) (end($data['messages'])['content'][0]['content'] ?? '');
    }

    private function bayar(float $nominal, array $tambahan = []): array
    {
        return $this->tool('catat_bayar_gaji', $tambahan + [
            'karyawan_id' => $this->budi->id, 'periode_bulan' => 11, 'periode_tahun' => 2026,
            'kas_account_id' => $this->kas->id, 'nominal_transfer' => $nominal, 'tanggal' => now()->toDateString(),
        ]);
    }

    public function test_bukti_transfer_dicocokkan_ke_slip_lalu_diposting_dan_bisa_dibatal(): void
    {
        $this->claude(
            $this->tool('cari_gaji', ['keyword' => 'BUDI SANTOSO']),
            $this->bayar(3_907_009),
            $this->teks('Gaji Budi November tercatat.'),
        );

        $balasan = $this->bot('', ['data' => base64_encode('png'), 'media_type' => 'image/png']);

        // Nama rekening di bukti transfer menemukan karyawan + slip yang belum dibayar.
        $cari = $this->hasilTool(1);
        $this->assertStringContainsString("karyawan_id={$this->budi->id}", $cari);
        $this->assertStringContainsString('Rp3.907.009', $cari);
        $this->assertStringContainsString('BELUM DIBAYAR', $cari);

        $sp = SalaryPayment::sole();
        $this->assertSame('posted', $sp->status);
        $this->assertEquals(3_907_009, (float) $sp->nett_dibayar);
        $this->assertSame(3_907_009.0, (float) JournalLine::where('journal_id', $sp->journal_id)->where('account_id', $this->kas->id)->sum('credit'));
        $this->assertSame(3_907_009.0, (float) JournalLine::where('journal_id', $sp->journal_id)->where('account_id', $this->bebanGaji->id)->sum('debit'));
        $this->assertStringContainsString('/batal', $balasan);

        $this->assertStringContainsString($sp->number, $this->bot('/batal'));
        $this->assertSame('void', $sp->fresh()->status);
    }

    public function test_nominal_beda_dari_slip_tidak_mencatat_apa_pun(): void
    {
        $this->claude($this->bayar(3_900_000), $this->teks('Nominalnya beda dengan slip, ini gaji siapa?'));

        $this->bot('gaji budi 3,9jt dari bca');

        $this->assertSame(0, SalaryPayment::count());
        $this->assertStringContainsString('TIDAK SAMA', $this->hasilTool(1));
        $this->assertStringContainsString('Rp7.009', $this->hasilTool(1));
    }

    public function test_gaji_yang_sudah_dibayar_tidak_dicatat_dobel(): void
    {
        // Satu antrean untuk dua putaran: Http::fake kedua tak menggantikan antrean pertama yang habis.
        $this->claude(
            $this->bayar(3_907_009), $this->teks('Tercatat.'),
            $this->tool('cari_gaji', ['keyword' => 'budi']), $this->bayar(3_907_009), $this->teks('Sudah pernah dicatat.'),
        );
        $this->bot('gaji budi dari bca');
        $this->bot('gaji budi dari bca');

        $this->assertSame(1, SalaryPayment::count());
        $this->assertStringContainsString('SUDAH DIBAYAR', $this->hasilTool(3));
        $this->assertStringContainsString('SUDAH tercatat', $this->hasilTool(4));
    }

    /** Pemetaan slip → Bayar Gaji kini satu fungsi; jalur ERP (bayar cepat & buat massal) tetap sama hasilnya. */
    public function test_jalur_erp_bayar_cepat_dan_massal_memakai_angka_slip(): void
    {
        $this->withoutMiddleware();

        $this->post(route('finance.cash-bank.salary-payments.quick-pay'), [
            'karyawan_id' => $this->budi->id, 'periode_bulan' => 11, 'periode_tahun' => 2026,
            'cash_account_id' => $this->kas->id, 'date' => now()->toDateString(),
        ])->assertSessionHas('success');

        $sari = Karyawan::create(['staf_code' => 'SRI', 'name' => 'Sari', 'is_active' => true]);
        $slipSari = $this->slipUntuk($sari, 2_500_000);
        $this->post(route('finance.cash-bank.salary-payments.bulk-from-slips'), [
            'slip_ids' => [$this->slip->id, $slipSari->id], 'cash_account_id' => $this->kas->id,
        ])->assertSessionHas('success', fn ($m) => str_contains($m, '1 draft dibuat, 1 dilewati'));

        $this->assertSame('posted', SalaryPayment::where('karyawan_id', $this->budi->id)->sole()->status);
        $this->assertEquals(2_500_000, (float) SalaryPayment::where('karyawan_id', $sari->id)->sole()->nett_dibayar);
    }

    public function test_daftar_tanpa_kata_kunci_hanya_yang_belum_dibayar_dan_biaya_admin_ikut(): void
    {
        $sari = Karyawan::create(['staf_code' => 'SRI', 'name' => 'Sari', 'is_active' => true]);
        $this->slipUntuk($sari, 2_500_000);
        $admin = Account::firstOrCreate(['code' => '5103'], ['name' => 'Beban Administrasi Bank', 'type' => 'expense', 'normal_balance' => 'debit', 'is_active' => true]);

        $this->claude(
            $this->bayar(3_907_009, ['biaya_admin' => 2_500]), $this->teks('Tercatat.'),
            $this->tool('cari_gaji', []), $this->teks('Tinggal Sari.'),
        );
        $this->bot('gaji budi dari bca admin 2500');

        $sp = SalaryPayment::sole();
        $this->assertEquals(2_500, (float) $sp->admin_fee);
        $this->assertSame(3_909_509.0, (float) JournalLine::where('journal_id', $sp->journal_id)->where('account_id', $this->kas->id)->sum('credit'));
        $this->assertSame(2_500.0, (float) JournalLine::where('journal_id', $sp->journal_id)->where('account_id', $admin->id)->sum('debit'));

        $this->bot('gaji siapa yang belum dibayar?');

        $daftar = $this->hasilTool(3);
        $this->assertStringContainsString('Sari', $daftar);
        $this->assertStringNotContainsString('Budi', $daftar);
    }
}
