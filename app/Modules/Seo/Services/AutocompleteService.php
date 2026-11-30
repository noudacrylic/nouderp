<?php

namespace App\Modules\Seo\Services;

use App\Modules\Seo\Models\SeoJenis;
use App\Modules\Seo\Models\SeoKataKunci;
use Illuminate\Support\Facades\Http;

/**
 * Google Autocomplete → bank kata kunci (gratis): saran yang muncul saat orang mengetik di Google
 * hanya untuk istilah yang memang sering dicari, jadi ini bukti permintaan nyata (bukan taksiran).
 *
 * Per jenis: kata dasar (nama jenis + alias + kata terkuat yang sudah ada) dicoba dengan beberapa
 * awalan/akhiran ("harga …", "… " untuk lanjutan). Bahasa & wilayah Indonesia (hl=id, gl=id).
 * Endpoint tidak resmi — permintaan dibatasi & dijeda supaya tidak diblokir.
 */
class AutocompleteService
{
    private const URL = 'https://suggestqueries.google.com/complete/search';
    private const MAKS_PERMINTAAN = 30;
    private const JEDA_MS = 300;
    private const POLA = ['%s', '%s ', 'harga %s', 'jual %s', '%s untuk'];

    /** Saran Google untuk satu ketikan. @return string[] */
    public function saran(string $q): array
    {
        $resp = Http::timeout(10)->withHeaders(['User-Agent' => 'Mozilla/5.0 (NoudERP SEO)'])
            ->get(self::URL, ['client' => 'firefox', 'hl' => 'id', 'gl' => 'id', 'q' => $q]);
        if (!$resp->successful()) return [];
        $json = json_decode($resp->body(), true);
        return is_array($json[1] ?? null) ? array_values(array_filter($json[1], 'is_string')) : [];
    }

    /** @return array{permintaan: int, baru: int, terlihat: int} */
    public function jalankan(SeoJenis $jenis): array
    {
        $dasar = collect([mb_strtolower($jenis->nama)])
            ->merge(explode('/', mb_strtolower($jenis->nama)))
            ->merge(SearchConsoleService::ALIAS[$jenis->nama] ?? [])
            ->merge($jenis->kataKunci()->where('aktif', true)->orderByDesc('gsc_tayang')->limit(3)->pluck('kata'))
            ->map(fn ($k) => trim($k))->filter(fn ($k) => mb_strlen($k) >= 3)
            // Kata dasar tanpa "akrilik" ("nama meja", "display") menarik saran perabot/lain → dipertegas.
            ->map(fn ($k) => preg_match('/akrilik|acrylic/u', $k) ? $k : "$k akrilik")
            ->unique()->values();

        $semua = [];
        $permintaan = 0;
        foreach ($dasar as $d) {
            foreach (self::POLA as $p) {
                if ($permintaan >= self::MAKS_PERMINTAAN) break 2;
                if ($permintaan) usleep(self::JEDA_MS * 1000);
                $permintaan++;
                foreach ($this->saran(sprintf($p, $d)) as $s) $semua[SeoKataKunci::baku($s)] = true;
            }
        }

        $baru = $terlihat = 0;
        foreach (array_keys($semua) as $kata) {
            if ($kata === '' || mb_strlen($kata) > 150) continue;
            $row = SeoKataKunci::where('kata', $kata)->first();
            if ($row) {
                $row->update(['autocomplete_at' => now()]);
                $terlihat++;
                continue;
            }
            SeoKataKunci::create([
                // jenis_oleh 'alias' = tebakan kasar → diperiksa ulang KelompokKataKunciService
                // (yang bukan produk kita dinonaktifkan).
                'kata' => $kata, 'sumber' => 'auto', 'seo_jenis_id' => $jenis->id, 'jenis_oleh' => 'alias',
                'niat' => $this->niat($kata), 'autocomplete_at' => now(),
            ]);
            $baru++;
        }

        $jenis->update(['autocomplete_at' => now(), 'autocomplete_ringkasan' => "$baru kata baru, $terlihat sudah ada · $permintaan ketikan"]);
        return ['permintaan' => $permintaan, 'baru' => $baru, 'terlihat' => $terlihat];
    }

    /** Niat kasar dari kata (yang lain biarkan kosong — bisa diisi dari halaman). */
    private function niat(string $kata): ?string
    {
        return match (true) {
            (bool) preg_match('/\b(harga|jual|murah|beli|toko)\b/u', $kata)                 => 'beli',
            (bool) preg_match('/\b(custom|pesan|cetak|logo|nama)\b/u', $kata)               => 'custom',
            (bool) preg_match('/\b(terdekat|semarang|jawa tengah)\b/u', $kata)               => 'lokal',
            (bool) preg_match('/\b(cara|adalah|ide|contoh|desain|tutorial)\b/u', $kata)      => 'info',
            default                                                                       => null,
        };
    }
}
