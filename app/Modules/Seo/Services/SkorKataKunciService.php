<?php

namespace App\Modules\Seo\Services;

use App\Modules\Seo\Models\SeoKataKunci;
use Illuminate\Support\Facades\DB;

/**
 * Skor 0–100 tiap kata kunci aktif & peran per jenis produk:
 *
 *   Search Console tayang (relatif ke kata terkuat di jenisnya, skala log)  0–40
 *   Muncul di Google Autocomplete (bukti sering diketik)                    25
 *   Taksiran riset AI: tinggi 15 · sedang 8 · rendah 2                       0–15
 *   Niat: beli/custom 10 · lokal 5 · belum diisi 3 · info 0                 0–10
 *   Ringkas: ≤3 kata 10 · 4 kata 5                                          0–10
 *
 * Per jenis: UTAMA_PER_JENIS skor teratas (niat bukan "info") = Utama, PENDUKUNG_PER_JENIS
 * berikutnya = Pendukung. Peran yang dipilih orang (peran_manual) tidak digeser dan ikut
 * mengisi jatahnya.
 */
class SkorKataKunciService
{
    public const UTAMA_PER_JENIS = 2;
    public const PENDUKUNG_PER_JENIS = 8;

    /** @return array{dinilai: int, utama: int, pendukung: int} */
    public function hitung(): array
    {
        $semua = SeoKataKunci::query()->get(['id', 'seo_jenis_id', 'kata', 'niat', 'perkiraan', 'aktif', 'gsc_tayang',
            'autocomplete_at', 'skor', 'peran', 'peran_manual']);

        $ubah = [];
        $utama = $pendukung = 0;

        foreach ($semua->groupBy(fn ($k) => (int) $k->seo_jenis_id) as $jenisId => $kata) {
            $aktif = $kata->filter(fn ($k) => $k->aktif && $jenisId);
            $maks = (int) $aktif->max('gsc_tayang');

            $skor = [];
            foreach ($kata as $k) {
                $skor[$k->id] = ($k->aktif && $jenisId) ? $this->skor($k, $maks) : null;
            }

            // Peran: kata manual dikunci; sisa jatah diisi skor tertinggi.
            $peran = [];
            foreach ($kata as $k) {
                if ($k->peran_manual) $peran[$k->id] = $k->peran;
            }
            $sisaUtama = self::UTAMA_PER_JENIS - count(array_keys($peran, 'utama', true));
            $sisaPendukung = self::PENDUKUNG_PER_JENIS - count(array_keys($peran, 'pendukung', true));
            $urut = $aktif->reject(fn ($k) => $k->peran_manual)->sortByDesc(fn ($k) => $skor[$k->id])->values();
            foreach ($urut as $k) {
                if ($sisaUtama > 0 && $k->niat !== 'info') {
                    $peran[$k->id] = 'utama';
                    $sisaUtama--;
                } elseif ($sisaPendukung > 0) {
                    $peran[$k->id] = 'pendukung';
                    $sisaPendukung--;
                } else {
                    $peran[$k->id] = null;
                }
            }

            foreach ($kata as $k) {
                $p = $k->peran_manual ? $k->peran : ($peran[$k->id] ?? null);
                if ($p === 'utama') $utama++;
                if ($p === 'pendukung') $pendukung++;
                if ($k->skor !== $skor[$k->id] || $k->peran !== $p) {
                    $ubah[] = ['id' => $k->id, 'skor' => $skor[$k->id], 'peran' => $p];
                }
            }
        }

        DB::transaction(function () use ($ubah) {
            foreach ($ubah as $u) {
                DB::table('seo_kata_kunci')->where('id', $u['id'])->update(['skor' => $u['skor'], 'peran' => $u['peran']]);
            }
        });

        return ['dinilai' => $semua->where('aktif', true)->count(), 'utama' => $utama, 'pendukung' => $pendukung];
    }

    public function skor(SeoKataKunci $k, int $maksTayang): int
    {
        $n = 0;
        if ($k->gsc_tayang && $maksTayang > 0) {
            $n += 40 * log(1 + $k->gsc_tayang) / log(1 + $maksTayang);
        }
        if ($k->autocomplete_at) $n += 25;
        $n += ['tinggi' => 15, 'sedang' => 8, 'rendah' => 2][$k->perkiraan] ?? 0;
        $n += ['beli' => 10, 'custom' => 10, 'lokal' => 5, 'info' => 0][$k->niat] ?? 3;
        $kata = count(preg_split('/\s+/u', trim($k->kata)));
        $n += $kata <= 3 ? 10 : ($kata === 4 ? 5 : 0);

        return (int) min(100, round($n));
    }
}
