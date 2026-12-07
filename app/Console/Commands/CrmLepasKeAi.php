<?php

namespace App\Console\Commands;

use App\Modules\CRM\Services\LepasKeAiService;
use Illuminate\Console\Command;

/**
 * Lepas ke AI chat yang sepi 3 hari, pesan terakhirnya dari toko & tanpa pesanan berjalan.
 * Tiap jam, seperti crm:tutup-otomatis. --simulasi hanya menghitung.
 */
class CrmLepasKeAi extends Command
{
    protected $signature = 'crm:lepas-ke-ai {--simulasi : Hanya hitung, tidak mengubah apa pun}';
    protected $description = 'Lepas ke AI chat yang sepi 3 hari tanpa pesanan berjalan (pesan terakhir dari toko)';

    public function handle(LepasKeAiService $lepas): int
    {
        $simulasi = (bool) $this->option('simulasi');
        $hasil    = $lepas->jalankan($simulasi);

        $rincian = collect($hasil)->map(fn ($n, $kanal) => "$kanal $n")->implode(', ') ?: '0';
        $this->info(($simulasi ? 'Akan dilepas ke AI: ' : 'Dilepas ke AI: ') . $rincian . '.');

        return self::SUCCESS;
    }
}
