<?php

namespace App\Console\Commands;

use App\Modules\Analysis\Services\HargaMassalService;
use Illuminate\Console\Command;

/**
 * Tahap 2 peralihan harga (17 Des 2026): beri setiap toko marketplace harga khususnya sendiri.
 *
 * Tanpa --jalankan hanya menampilkan rencana — tidak menulis apa pun. Jalankan dulu untuk satu
 * SKU (--sku=...) dan cek di tokonya, baru semua produk.
 *
 *   php artisan harga:kanal-massal                       # rencana saja
 *   php artisan harga:kanal-massal --sku=KS-K1-M3 --jalankan
 *   php artisan harga:kanal-massal --jalankan --csv=storage/app/harga/kanal.csv
 */
class HargaKanalMassal extends Command
{
    protected $signature = 'harga:kanal-massal
        {--jalankan : simpan & kirim ke toko (tanpa ini hanya rencana)}
        {--timpa : harga kanal lama yang lebih tinggi dari rumus ikut diganti}
        {--sku=* : hanya SKU ini}
        {--kecuali= : awalan SKU yang dilewati, dipisah koma (bawaan CS,AS-,LBR-)}
        {--csv= : tulis rencana ke berkas CSV}
        {--jeda=300 : jeda antar-produk saat mengirim (milidetik)}';

    protected $description = 'Isi & kirim harga khusus tiap toko marketplace (Shopee tetap, kanal lain dari rumus)';

    public function handle(HargaMassalService $svc): int
    {
        $kecuali = $this->option('kecuali') !== null
            ? array_filter(array_map('trim', explode(',', (string) $this->option('kecuali'))))
            : HargaMassalService::KECUALI_BAWAAN;
        $produk = $svc->produk($kecuali, $this->option('sku') ?: null);
        $jalan  = (bool) $this->option('jalankan');

        $this->info(($jalan ? 'MENJALANKAN' : 'RENCANA (belum ada yang ditulis)') . ' — ' . $produk->count() . ' produk.');

        $csv = $this->option('csv') ? fopen($this->option('csv'), 'w') : null;
        $csv && fputcsv($csv, ['sku', 'nama', 'kanal', 'harga_lama', 'harga_baru', 'status', 'catatan'], ',', '"', '');

        $hitung = ['berubah' => 0, 'perlu_kirim' => 0, 'ok' => 0, 'gagal' => 0];
        $gagal  = [];

        foreach ($produk as $p) {
            $rencana = $svc->rencanaKanal($p, (bool) $this->option('timpa'));
            $hasil   = $jalan ? $svc->jalankanKanal($p, $rencana) : [];

            foreach ($rencana as $key => $r) {
                $berubah = $r['lama'] === null || round($r['lama']) !== round($r['baru']);
                $hitung['berubah'] += (int) $berubah;
                $hitung['perlu_kirim'] += (int) $r['perlu_kirim'];
                $status = $hasil[$key] ?? ($r['terkirim'] ? 'sudah' : ($r['perlu_kirim'] ? 'akan dikirim' : 'tidak dikirim'));
                if ($status === 'ok') {
                    $hitung['ok']++;
                } elseif ($jalan && !in_array($status, ['sudah', 'lewat'], true)) {
                    $hitung['gagal']++;
                    $gagal[] = "{$p->sku} {$r['label']}: {$status}";
                }
                $csv && fputcsv($csv, [$p->sku, $p->name, $r['label'], $r['lama'], $r['baru'], $status, $r['catatan']], ',', '"', '');
            }

            if ($this->output->isVerbose() || $produk->count() <= 10) {
                $this->line(sprintf('%-22s %s', $p->sku, collect($rencana)->map(fn ($r) => $r['label'] . ' ' . number_format($r['baru'], 0, ',', '.'))->implode(' · ')));
            }
            if ($jalan && collect($rencana)->contains('perlu_kirim', true)) {
                usleep((int) $this->option('jeda') * 1000);
            }
        }

        $csv && fclose($csv);

        $this->newLine();
        $this->info("Harga kanal berubah: {$hitung['berubah']} · perlu dikirim: {$hitung['perlu_kirim']}"
            . ($jalan ? " · terkirim: {$hitung['ok']} · gagal: {$hitung['gagal']}" : ''));
        foreach ($gagal as $g) {
            $this->warn('  ' . $g);
        }

        return $hitung['gagal'] ? self::FAILURE : self::SUCCESS;
    }
}
