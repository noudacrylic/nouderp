<?php

namespace App\Console\Commands;

use App\Models\PaymentSetting;
use App\Modules\Finance\Services\BankEmailMutasiService;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Baca email mutasi BRI lalu ingatkan owner lewat Telegram untuk mutasi yang
 * 2 jam kemudian belum dicatat. Tiap jam; juga tombol "Tarik Sekarang" di
 * Pengaturan → Pembayaran. Aman diulang.
 */
class BankMutasiEmail extends Command
{
    protected $signature = 'bank:mutasi-email
                            {--sejak= : Baca email sejak tanggal ini (YYYY-MM-DD); tak pernah sebelum Tanggal Mulai}
                            {--paksa  : Jalan walau sakelar di pengaturan mati}';

    protected $description = 'Pengingat mutasi bank (BRI) dari email ke Telegram owner';

    public function handle(BankEmailMutasiService $mutasi): int
    {
        if (! $this->option('paksa') && ! PaymentSetting::first()?->mutasi_email_aktif) {
            return self::SUCCESS;
        }

        $r = $mutasi->tarik($this->option('sejak') ? Carbon::parse($this->option('sejak')) : null);
        $this->line($r['pesan']);

        return $r['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
