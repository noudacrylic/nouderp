<?php

namespace App\Console\Commands;

use App\Modules\Marketplace\Shopee\Models\ShopeeShop;
use App\Modules\Marketplace\Shopee\Services\ShopeeClient;
use App\Modules\Marketplace\Shopee\Services\ShopeeException;
use App\Modules\Marketplace\Shopee\Services\ShopeeRiwayatService;
use Illuminate\Console\Command;

/**
 * Tarik riwayat penjualan Shopee sejak toko berdiri ke shopee_riwayat_penjualan — bahan analisa
 * prakiraan & rencana produksi. BACA SAJA: tidak menulis SO, stok, jurnal, atau ke Shopee.
 * Aman diulang: jendela yang sudah final dilewati.
 */
class ShopeeTarikRiwayat extends Command
{
    protected $signature = 'shopee:tarik-riwayat
                            {--dari=2019-01-01 : Tanggal awal (Y-m-d)}
                            {--sampai= : Tanggal akhir (Y-m-d), bawaan hari ini}';

    protected $description = 'Tarik riwayat penjualan Shopee (analisa saja, tanpa pembukuan)';

    public function handle(ShopeeClient $client, ShopeeRiwayatService $riwayat): int
    {
        if (!$client->siap() || !($shop = ShopeeShop::aktif())) {
            $this->line('Kunci Shopee / toko belum terhubung — dilewati.');
            return self::SUCCESS;
        }

        $dari   = now()->parse($this->option('dari'))->startOfDay();
        $sampai = $this->option('sampai') ? now()->parse($this->option('sampai'))->endOfDay() : now();

        try {
            $h = $riwayat->tarik($shop, $dari, $sampai, fn (string $baris) => $this->line($baris));
        } catch (ShopeeException $e) {
            $this->error('Berhenti: ' . $e->getMessage() . ' — jalankan ulang untuk melanjutkan.');
            return self::FAILURE;
        }

        $this->info("Selesai: {$h['jendela']} jendela ditarik, {$h['dilewati']} dilewati, {$h['pesanan']} pesanan, {$h['baris']} baris.");
        return self::SUCCESS;
    }
}
