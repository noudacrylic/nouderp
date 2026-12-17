<?php

namespace App\Console\Commands;

use App\Core\Inventory\Product;
use App\Modules\Analysis\Services\HargaMassalService;
use Illuminate\Console\Command;

/**
 * Tahap 3 peralihan harga (17 Des 2026): turunkan harga dasar ±15% menjadi harga pembeli
 * langsung (web, ERP, Kasir, WA).
 *
 * Produk yang harga kanal marketplace-nya belum terkirim DITOLAK — kalau tidak, cron
 * jubelio:push-prices meneruskan harga dasar baru ke toko itu dan marketplace ikut turun.
 * Setiap kali dijalankan, harga lama disimpan ke CSV; --pulihkan=berkas.csv mengembalikannya.
 *
 *   php artisan harga:turunkan-dasar                      # rencana saja
 *   php artisan harga:turunkan-dasar --sku=KS-K1-M3 --jalankan
 *   php artisan harga:turunkan-dasar --pulihkan=storage/app/harga/dasar-20261218-0900.csv
 */
class HargaTurunkanDasar extends Command
{
    protected $signature = 'harga:turunkan-dasar
        {--jalankan : tulis harga dasar baru (tanpa ini hanya rencana)}
        {--persen= : persen turun (bawaan config harga_kanal.web_lebih_murah_persen)}
        {--sku=* : hanya SKU ini}
        {--kecuali= : awalan SKU yang dilewati, dipisah koma (bawaan CS,AS-,LBR-)}
        {--pulihkan= : kembalikan harga dasar dari CSV cadangan}';

    protected $description = 'Turunkan harga dasar ke harga pembeli langsung (menolak produk yang harga kanalnya belum terkirim)';

    public function handle(HargaMassalService $svc): int
    {
        if ($berkas = $this->option('pulihkan')) {
            return $this->pulihkan($svc, $berkas);
        }

        $kecuali = $this->option('kecuali') !== null
            ? array_filter(array_map('trim', explode(',', (string) $this->option('kecuali'))))
            : HargaMassalService::KECUALI_BAWAAN;
        $persen = $this->option('persen') !== null ? (float) $this->option('persen') : null;
        $produk = $svc->produk($kecuali, $this->option('sku') ?: null);
        $jalan  = (bool) $this->option('jalankan');

        $this->info(($jalan ? 'MENJALANKAN' : 'RENCANA (belum ada yang ditulis)') . ' — ' . $produk->count() . ' produk.');

        $aman = [];
        $tolak = [];
        foreach ($produk as $p) {
            $r = $svc->rencanaDasar($p, $persen);
            $r['aman'] ? $aman[] = [$p, $r] : $tolak[] = "{$p->sku}: {$r['alasan']}";
        }

        $cadangan = null;
        if ($jalan && $aman) {
            $dir = storage_path('app/harga');
            is_dir($dir) || mkdir($dir, 0775, true);
            $cadangan = $dir . '/dasar-' . now()->format('Ymd-His') . '.csv';
            $f = fopen($cadangan, 'w');
            fputcsv($f, ['product_id', 'sku', 'nama', 'harga_lama', 'harga_baru'], ',', '"', '');
            foreach ($aman as [$p, $r]) {
                fputcsv($f, [$p->id, $p->sku, $p->name, $r['lama'], $r['baru']], ',', '"', '');
            }
            fclose($f);

            foreach ($aman as [$p, $r]) {
                $svc->pasangDasar($p, $r['baru']);
            }
        }

        foreach (array_slice($aman, 0, $this->output->isVerbose() ? PHP_INT_MAX : 10) as [$p, $r]) {
            $this->line(sprintf('%-22s %10s → %10s', $p->sku, number_format($r['lama'], 0, ',', '.'), number_format($r['baru'], 0, ',', '.')));
        }
        if (count($aman) > 10 && !$this->output->isVerbose()) {
            $this->line('… (pakai -v untuk semua)');
        }

        $this->newLine();
        $this->info(($jalan ? 'Diturunkan: ' : 'Siap diturunkan: ') . count($aman) . ' · ditolak: ' . count($tolak));
        foreach ($tolak as $t) {
            $this->warn('  ' . $t);
        }
        if ($cadangan) {
            $this->info("Harga lama tersimpan di {$cadangan} (pulihkan dengan --pulihkan=).");
            $this->info('Cron jubelio:push-prices mengirim harga dasar baru ke Jubelio dalam ±15 menit.');
        }

        return self::SUCCESS;
    }

    private function pulihkan(HargaMassalService $svc, string $berkas): int
    {
        if (!is_readable($berkas)) {
            $this->error("Berkas {$berkas} tidak terbaca.");
            return self::FAILURE;
        }
        $f = fopen($berkas, 'r');
        $kepala = fgetcsv($f, 0, ',', '"', '');
        $n = 0;
        while (($baris = fgetcsv($f, 0, ',', '"', '')) !== false) {
            $data = array_combine($kepala, $baris);
            $p = Product::find((int) $data['product_id']);
            if ($p && (float) $data['harga_lama'] > 0) {
                $svc->pasangDasar($p, (float) $data['harga_lama']);
                $n++;
            }
        }
        fclose($f);
        $this->info("{$n} harga dasar dikembalikan ke harga lama.");

        return self::SUCCESS;
    }
}
