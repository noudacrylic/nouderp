<?php

namespace App\Console\Commands;

use App\Modules\CRM\Services\FollowupService;
use Illuminate\Console\Command;

/**
 * Follow-up penawaran oleh AI: nilai antrean, lalu kirim paling banyak satu pesan per jalan
 * (jeda acak, batas harian, jam kirim & rem dijaga FollowupService). Tiap 5 menit.
 */
class CrmFollowup extends Command
{
    protected $signature = 'crm:followup';
    protected $description = 'Nilai & kirim follow-up penawaran AI (WhatsApp nomor utama)';

    public function handle(FollowupService $followup): int
    {
        $hasil = $followup->jalankan();
        $this->info("Follow-up dinilai: {$hasil['dinilai']}, dikirim: {$hasil['dikirim']}.");

        return self::SUCCESS;
    }
}
