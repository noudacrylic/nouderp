<?php

namespace App\Console\Commands;

use App\Models\MidtransSetting;
use App\Modules\Payment\Services\MidtransPayoutService;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Catat pencairan Midtrans dari email "Payout Request" di Gmail.
 *
 * Dijadwalkan tiap jam (email datang ±04.55); juga dipanggil tombol
 * "Tarik Pencairan Sekarang" di Pengaturan → Midtrans. Aman diulang.
 */
class MidtransCatatPencairan extends Command
{
    protected $signature = 'midtrans:catat-pencairan
                            {--sejak= : Baca email sejak tanggal ini (YYYY-MM-DD); bawaan 35 hari, tak pernah sebelum Tanggal Mulai}
                            {--paksa  : Jalan walau sakelar otomatis di pengaturan mati}';

    protected $description = 'Catat pencairan Midtrans ke bank dari email Payout Request';

    public function handle(MidtransPayoutService $payout): int
    {
        if (! $this->option('paksa') && ! MidtransSetting::singleton()->payout_email_aktif) {
            return self::SUCCESS;
        }

        $sejak = $this->option('sejak') ? Carbon::parse($this->option('sejak')) : null;
        $r = $payout->tarik($sejak);
        $this->line($r['pesan']);

        return $r['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
