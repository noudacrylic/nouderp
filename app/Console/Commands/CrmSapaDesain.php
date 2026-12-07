<?php

namespace App\Console\Commands;

use App\Modules\CRM\Services\SapaDesainService;
use Illuminate\Console\Command;

/** Sapaan request nama instansi pesanan Shopee KS/BC + stiker standar lewat batas. Tiap 5 menit. */
class CrmSapaDesain extends Command
{
    protected $signature = 'crm:sapa-desain';
    protected $description = 'Sapa pembeli Shopee KS/BC soal request nama instansi; tanpa balasan sampai batas → stiker standar';

    public function handle(SapaDesainService $svc): int
    {
        $h = $svc->jalankan();
        $this->info("Disapa: {$h['disapa']}, dibalas: {$h['dibalas']}, stiker standar: {$h['standar']}.");

        return self::SUCCESS;
    }
}
