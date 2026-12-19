<?php

namespace Tests\Feature\Finance;

use App\Core\Accounting\Account;
use App\Models\User;
use App\Modules\Finance\Models\CashDisbursement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Kas tunai tidak punya rekening koran, jadi foto nota satu-satunya bukti:
 * pengeluaran dari Kas (1101) tidak boleh diposting dari layar tanpa nota.
 * Akun bank tetap bebas (ada koran pembanding).
 */
class NotaWajibKasTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Account $kas;
    private Account $bank;
    private Account $beban;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->admin = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $this->kas   = Account::firstOrCreate(['code' => '1101'], ['name' => 'Kas', 'type' => 'asset']);
        $this->kas->update(['is_cash_account' => true]);
        $this->bank  = Account::firstOrCreate(['code' => '1102'], ['name' => 'Bank BCA', 'type' => 'asset']);
        $this->bank->update(['is_cash_account' => true]);
        $this->beban = Account::firstOrCreate(['code' => '6101'], ['name' => 'Beban Lain', 'type' => 'expense']);
    }

    private function formData(Account $akun, array $extra = []): array
    {
        return array_merge([
            'date' => now()->toDateString(),
            'type' => 'general',
            'cash_account_id' => $akun->id,
            'payee' => 'Toko Lem',
            'lines' => [['account_id' => $this->beban->id, 'amount' => 25000, 'description' => 'Lem']],
        ], $extra);
    }

    public function test_simpan_dan_posting_kas_tanpa_nota_jadi_draft(): void
    {
        $this->actingAs($this->admin)
            ->post(route('finance.cash-bank.disbursements.store'), $this->formData($this->kas, ['_after_save' => 'post']))
            ->assertSessionHas('error');

        $cd = CashDisbursement::where('payee', 'Toko Lem')->sole();
        $this->assertSame('draft', $cd->status);
    }

    public function test_simpan_dan_posting_kas_dengan_nota_berhasil(): void
    {
        $this->actingAs($this->admin)
            ->post(route('finance.cash-bank.disbursements.store'), $this->formData($this->kas, [
                '_after_save' => 'post',
                'nota' => [UploadedFile::fake()->image('nota.jpg')],
            ]))
            ->assertSessionHas('success');

        $this->assertSame('posted', CashDisbursement::where('payee', 'Toko Lem')->sole()->status);
    }

    public function test_tombol_posting_draft_kas_tanpa_nota_ditolak(): void
    {
        $this->actingAs($this->admin)->post(route('finance.cash-bank.disbursements.store'), $this->formData($this->kas));
        $cd = CashDisbursement::where('payee', 'Toko Lem')->sole();

        $this->actingAs($this->admin)
            ->post(route('finance.cash-bank.disbursements.post', $cd->id))
            ->assertSessionHas('error');
        $this->assertSame('draft', $cd->fresh()->status);
    }

    public function test_pengeluaran_bank_tanpa_nota_tetap_bisa_diposting(): void
    {
        $this->actingAs($this->admin)
            ->post(route('finance.cash-bank.disbursements.store'), $this->formData($this->bank, ['_after_save' => 'post']))
            ->assertSessionHas('success');

        $this->assertSame('posted', CashDisbursement::where('payee', 'Toko Lem')->sole()->status);
    }

    public function test_tambah_cepat_dari_rekonsiliasi_untuk_kas_ditolak(): void
    {
        $this->actingAs($this->admin)
            ->postJson(route('finance.cash-bank.disbursements.quick-store'), [
                'date' => now()->toDateString(),
                'cash_account_id' => $this->kas->id,
                'expense_account_id' => $this->beban->id,
                'amount' => 25000,
            ])
            ->assertStatus(422)->assertJson(['success' => false]);

        $this->assertSame(0, CashDisbursement::count());
    }
}
