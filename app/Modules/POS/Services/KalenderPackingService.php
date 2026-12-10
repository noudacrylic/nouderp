<?php

namespace App\Modules\POS\Services;

use App\Modules\Analysis\Services\ProductionCalendarService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Bagian Packing di Kalender Produksi: apa yang dikerjakan tiap petugas Packing sepanjang hari,
 * disusun dari scan resi Meja Packing (packing_catatan) — tanpa tombol tambahan.
 *
 * Aturan (keputusan owner 10 Des 2026):
 *  - PACKING  = rentang scan mulai → selesai tiap paket. Paket yang bersambung (jeda ≤ GABUNG_DETIK)
 *               digambar sebagai satu blok "N paket".
 *  - PICKING  = jeda sebelum sebuah paket, milik petugas yang men-scan paket itu, HANYA di dalam
 *               rentang [resi paket itu dicetak, paket itu di-scan] dan dibatasi selesainya paket
 *               sebelumnya oleh orang yang sama (tidak dobel). Jeda > PICKING_MAKS_DETIK bukan
 *               picking ("tanpa keterangan"). Resi dicetak borongan dari ERP (label Jubelio).
 *  - POTONG KAYU = paket kayu di-scan dua tahap (pagi: barang dibungkus; setelah istirahat: kotak
 *               kayu jadi). Petugas kayu = yang men-scan tahap 1; jedanya di antara tahap 1 dan
 *               tahap 2 (≥ KAYU_MIN_DETIK) = potong kayu. Berlaku walau rekannya tidak masuk.
 *               Jeda di sela packing yang ≤ PICKING_MAKS_DETIK tetap dibaca picking (potong
 *               kayu tak diselipkan di antara paket). Potong kayu hanya dihitung SETELAH
 *               istirahat (keputusan owner 10 Des).
 *  - Istirahat selalu dari jadwal kerja karyawan, tidak diasumsikan.
 *  - Jeda sisanya di jam kerja (≥ 5 menit) tampil sebagai "tanpa keterangan" (lubang kalender).
 */
class KalenderPackingService
{
    public const GABUNG_DETIK       = 60;
    public const PICKING_MAKS_DETIK = 1800;
    public const KAYU_MIN_DETIK     = 600;

    /** Bagian siap-gambar (format departemen Kalender Produksi) atau null bila tak ada apa pun. */
    public function bagian(Carbon $date, ProductionCalendarService $kal): ?array
    {
        $dayStart = $date->copy()->startOfDay();
        $dayEnd   = $date->copy()->endOfDay();
        $now      = Carbon::now();
        $batas    = $now->lt($dayEnd) ? $now->copy() : $dayEnd->copy();

        $catatan = $this->catatan($dayStart, $dayEnd);

        $petugasPacking = DB::table('sdm_karyawan as k')
            ->join('production_departments as d', 'd.id', '=', 'k.department_id')
            ->where('d.name', MejaPackingService::DEPARTEMEN)->where('k.is_active', true)
            ->pluck('k.id')->map(fn ($v) => (int) $v)->all();
        $ids = collect($petugasPacking)->merge($catatan->pluck('karyawan_id')->filter())->unique()->values()->all();
        if (!$ids) {
            return null;
        }

        $nama   = DB::table('sdm_karyawan')->whereIn('id', $ids)->pluck('name', 'id');
        $jadwal = $kal->jadwalKaryawan($date, $ids);
        $cetak  = $this->jamCetak($catatan->pluck('sales_order_id')->filter()->unique()->all());
        [$jendelaKayu, $kayuTanpaTahap2] = $this->kayu($catatan, $dayStart, $dayEnd, $date->isSameDay($now));

        $rows = [];
        foreach (collect($ids)->sortBy(fn ($k) => $nama[$k] ?? '') as $k) {
            $milik = $catatan->where('karyawan_id', $k)->values();
            $shift = $jadwal[$k]['shift'];
            // Hari libur tapi tetap bekerja: hitung di sepanjang hari (tanpa potongan istirahat).
            $kerja = $shift['is_off'] ? [[$dayStart->copy(), $dayEnd->copy()]] : $kal->segmenKerja($shift);
            $awalHari = $shift['is_off'] ? $dayStart->copy() : $shift['start']->copy();

            $blok = $this->susunBaris($milik, $cetak, $jendelaKayu[$k] ?? [], $kerja, $awalHari, $batas);
            if (!$blok['blocks'] && !in_array($k, $petugasPacking, true)) {
                continue;
            }

            $rows[] = [
                'executor_id'    => 'pk-' . $k,
                'karyawan_id'    => $k,
                'name'           => $nama[$k] ?? ('Karyawan #' . $k),
                'is_machine'     => false,
                'is_leaf'        => true,
                'counts_as_slot' => true,
                'parent_id'      => null,
                'shift'          => $shift,
                'absence'        => $jadwal[$k]['absence'],
                'blocks'         => $blok['blocks'],
                'downtimes'      => [],
                'pendings'       => [],
                'paket'          => $milik->count(),
                'detik_jenis'    => $blok['detik'],
            ];
        }

        if (!$rows) {
            return null;
        }

        return [
            'id'              => 'packing',
            'name'            => 'Packing',
            'type'            => 'packing',
            'jenis'           => 'packing',
            'rows'            => $rows,
            'paket'           => $catatan->count(),
            'tanpa_scan'      => $catatan->isNotEmpty() ? $this->tanpaScan($date) : collect(),
            'kayu_tanpa_tahap2' => $kayuTanpaTahap2,
        ];
    }

    private function catatan(Carbon $dari, Carbon $sampai): Collection
    {
        $now = Carbon::now();

        return DB::table('packing_catatan as c')
            ->leftJoin('sales_orders as s', 's.id', '=', 'c.sales_order_id')
            ->whereIn('c.status', ['berjalan', 'selesai'])
            ->whereBetween('c.mulai_at', [$dari, $sampai])
            ->orderBy('c.mulai_at')->orderBy('c.id')
            ->get(['c.id', 'c.sales_order_id', 'c.karyawan_id', 'c.status', 'c.mulai_at', 'c.selesai_at',
                   'c.jenis_paket', 'c.resi', 'c.kode', 's.order_number'])
            ->map(function ($c) use ($now, $sampai) {
                $c->karyawan_id = $c->karyawan_id ? (int) $c->karyawan_id : null;
                $c->mulai = Carbon::parse($c->mulai_at);
                $terbuka = !$c->selesai_at;
                $akhir = $c->selesai_at ? Carbon::parse($c->selesai_at)
                    : ($c->status === 'berjalan' ? ($now->lt($sampai) ? $now->copy() : $sampai->copy()) : $c->mulai->copy());
                $c->selesai = $akhir->lt($c->mulai) ? $c->mulai->copy() : $akhir;
                $c->terbuka = $terbuka && $c->status === 'berjalan';
                $c->label = $c->order_number ?: ($c->resi ?: $c->kode);

                return $c;
            });
    }

    /** Jam resi dicetak per pesanan: label marketplace (Jubelio) atau resi Surat Jalan. */
    private function jamCetak(array $soIds): array
    {
        if (!$soIds) {
            return [];
        }

        $out = [];
        DB::table('sales_deliveries')->whereIn('sales_order_id', $soIds)->whereNotNull('resi_printed_at')
            ->groupBy('sales_order_id')->selectRaw('sales_order_id, MIN(resi_printed_at) t')->get()
            ->each(function ($r) use (&$out) { $out[(int) $r->sales_order_id] = Carbon::parse($r->t); });
        DB::table('jubelio_order_links')->whereIn('sales_order_id', $soIds)->whereNotNull('resi_printed_at')
            ->groupBy('sales_order_id')->selectRaw('sales_order_id, MIN(resi_printed_at) t')->get()
            ->each(function ($r) use (&$out) { $out[(int) $r->sales_order_id] = Carbon::parse($r->t); });

        return $out;
    }

    /**
     * Jendela potong kayu per petugas: dari selesai tahap 1 sampai mulai tahap 2 tiap pesanan kayu
     * (dipotong ke hari ini). Tahap = urutan scan pesanan itu, lintas hari.
     *
     * @return array{0: array<int,array<int,array{0:Carbon,1:Carbon,2:string}>>, 1: array<int,array>}
     */
    private function kayu(Collection $catatan, Carbon $dayStart, Carbon $dayEnd, bool $hariIni): array
    {
        $soKayu = $catatan->where('jenis_paket', 'kayu')->pluck('sales_order_id')->filter()->unique()->all();
        if (!$soKayu) {
            return [[], []];
        }

        $scan = DB::table('packing_catatan as c')->leftJoin('sales_orders as s', 's.id', '=', 'c.sales_order_id')
            ->whereIn('c.sales_order_id', $soKayu)->whereIn('c.status', ['berjalan', 'selesai'])
            ->orderBy('c.mulai_at')->orderBy('c.id')
            ->get(['c.sales_order_id', 'c.karyawan_id', 'c.mulai_at', 'c.selesai_at', 's.order_number'])
            ->groupBy('sales_order_id');

        $jendela = [];
        $tanpa   = [];
        foreach ($scan as $soId => $daftar) {
            $t1 = $daftar[0];
            $t2 = $daftar[1] ?? null;
            $selesai1 = Carbon::parse($t1->selesai_at ?? $t1->mulai_at);
            if (!$t2) {
                // Tahap 1 hari ini tanpa tahap 2: hari ini masih ditunggu, hari lewat = tidak ada.
                if ($selesai1->between($dayStart, $dayEnd)) {
                    $tanpa[] = ['order_number' => $t1->order_number, 'so_id' => (int) $soId,
                                'tahap1' => $selesai1, 'menunggu' => $hariIni];
                }
                continue;
            }
            if (!$t1->karyawan_id) {
                continue;
            }
            $a = $selesai1->gt($dayStart) ? $selesai1 : $dayStart->copy();
            $mulai2 = Carbon::parse($t2->mulai_at);
            $b = $mulai2->lt($dayEnd) ? $mulai2 : $dayEnd->copy();
            if ($b->gt($a)) {
                $jendela[(int) $t1->karyawan_id][] = [$a, $b, (string) $t1->order_number];
            }
        }

        return [$jendela, $tanpa];
    }

    /**
     * Blok packing / picking / potong kayu satu petugas.
     *
     * @return array{blocks: array<int,array>, detik: array{packing:int,picking:int,kayu:int}}
     */
    private function susunBaris(Collection $milik, array $cetak, array $kayu, array $kerja, Carbon $awalHari, Carbon $batas): array
    {
        $blocks = [];
        $detik  = ['packing' => 0, 'picking' => 0, 'kayu' => 0];

        // 1) Paket bersambung → satu blok packing.
        $grup = [];
        foreach ($milik as $c) {
            $akhir = count($grup) ? $grup[count($grup) - 1] : null;
            if ($akhir && $c->mulai->diffInSeconds($akhir['end'], false) >= -self::GABUNG_DETIK) {
                $grup[count($grup) - 1]['items'][] = $c;
                if ($c->selesai->gt($akhir['end'])) {
                    $grup[count($grup) - 1]['end'] = $c->selesai->copy();
                }
            } else {
                $grup[] = ['start' => $c->mulai->copy(), 'end' => $c->selesai->copy(), 'items' => [$c]];
            }
        }

        $jendelaKayu = array_map(fn ($w) => [$w[0], $w[1]], $kayu);
        // Potong kayu dikerjakan setelah istirahat: hanya segmen kerja sesudah istirahat pertama
        // (tanpa istirahat di jadwal → seluruh jam kerja).
        $urutKerja = collect($kerja)->sortBy(fn ($s) => $s[0]->timestamp)->values()->all();
        if (count($urutKerja) > 1) {
            $jendelaKayu = $this->potong($jendelaKayu, array_slice($urutKerja, 1));
        }
        $sebelum = null;
        foreach ($grup as $g) {
            // 2) Jeda sebelum blok ini: potong kayu atau picking.
            $a = $sebelum ?? $awalHari;
            $b = $g['start'];
            if ($b->gt($a)) {
                $jeda = $this->potongKerja([[$a->copy(), $b->copy()]], $kerja);
                $diKayu = $this->potong($jeda, $jendelaKayu);
                // Potong kayu tak mungkin diselipkan di sela packing: jeda pendek (≤ batas
                // picking) di jendela kayu tetap dibaca picking.
                if ($this->total($diKayu) >= self::KAYU_MIN_DETIK && $this->total($jeda) > self::PICKING_MAKS_DETIK) {
                    foreach ($diKayu as $s) {
                        $blocks[] = $this->blokKayu($s, $kayu);
                    }
                    $detik['kayu'] += $this->total($diKayu);
                } else {
                    $pertama = $g['items'][0];
                    $jc = $pertama->sales_order_id ? ($cetak[(int) $pertama->sales_order_id] ?? null) : null;
                    if ($jc && $jc->lt($b)) {
                        $dari = $jc->gt($a) ? $jc : $a;
                        $pick = $this->potongKerja([[$dari->copy(), $b->copy()]], $kerja);
                        $lama = $this->total($pick);
                        if ($lama > 0 && $lama <= self::PICKING_MAKS_DETIK) {
                            foreach ($pick as $s) {
                                $blocks[] = $this->blok('picking', $s[0], $s[1], 'Picking',
                                    "Picking sebelum {$pertama->label}\nResi dicetak " . $jc->format('H:i'));
                            }
                            $detik['picking'] += $lama;
                        }
                    }
                }
            }

            // 3) Blok packing.
            $n = count($g['items']);
            $judul = $n . ' paket · ' . $g['start']->format('H:i') . '–' . $g['end']->format('H:i') . "\n"
                . collect($g['items'])->take(20)->map(fn ($c) => '• ' . $c->label . ($c->jenis_paket ? " ({$c->jenis_paket})" : ''))->implode("\n")
                . ($n > 20 ? "\n… " . ($n - 20) . ' lagi' : '');
            $blok = $this->blok('packing', $g['start'], $g['end'], $n . ' paket', $judul);
            $blok['still_open'] = (bool) collect($g['items'])->contains('terbuka', true);
            $blocks[] = $blok;
            $detik['packing'] += $blok['seconds'];
            $sebelum = $g['end'];
        }

        // 4) Setelah paket terakhir: masih di jendela kayu (tahap 2 besok/nanti) = potong kayu.
        if ($sebelum && $jendelaKayu) {
            $akhirKerja = collect($kerja)->max(fn ($s) => $s[1]->timestamp);
            $ujung = Carbon::createFromTimestamp(min($akhirKerja ?? $batas->timestamp, $batas->timestamp));
            if ($ujung->gt($sebelum)) {
                $diKayu = $this->potong($this->potongKerja([[$sebelum->copy(), $ujung]], $kerja), $jendelaKayu);
                if ($this->total($diKayu) >= self::KAYU_MIN_DETIK) {
                    foreach ($diKayu as $s) {
                        $blocks[] = $this->blokKayu($s, $kayu);
                    }
                    $detik['kayu'] += $this->total($diKayu);
                }
            }
        }

        return ['blocks' => $blocks, 'detik' => $detik];
    }

    private function blokKayu(array $s, array $kayu): array
    {
        $so = collect($kayu)->filter(fn ($w) => $w[0]->lt($s[1]) && $w[1]->gt($s[0]))->pluck(2)->unique()->implode(', ');

        return $this->blok('kayu', $s[0], $s[1], 'Potong kayu', "Potong kayu (di antara tahap 1 & 2)\n" . $so);
    }

    private function blok(string $jenis, Carbon $a, Carbon $b, string $label, string $judul): array
    {
        return [
            'jenis'      => $jenis,
            'start'      => $a->copy(),
            'end'        => $b->copy(),
            'seconds'    => (int) $a->diffInSeconds($b),
            'label'      => $label,
            'judul'      => $judul,
            'still_open' => false,
            'step_id'    => 'pk',
        ];
    }

    /** Irisan rentang dengan jam kerja (istirahat & di luar shift terbuang). */
    private function potongKerja(array $rentang, array $kerja): array
    {
        return $this->potong($rentang, $kerja);
    }

    /** @return array<int,array{0:Carbon,1:Carbon}> */
    private function potong(array $a, array $b): array
    {
        $out = [];
        foreach ($a as $x) {
            foreach ($b as $y) {
                $s = $x[0]->gt($y[0]) ? $x[0] : $y[0];
                $e = $x[1]->lt($y[1]) ? $x[1] : $y[1];
                if ($e->gt($s)) {
                    $out[] = [$s->copy(), $e->copy()];
                }
            }
        }
        usort($out, fn ($p, $q) => $p[0]->timestamp <=> $q[0]->timestamp);

        // gabung yang bertumpuk (jendela kayu beberapa pesanan saling menimpa)
        $gabung = [];
        foreach ($out as $r) {
            $n = count($gabung);
            if ($n && $r[0]->lte($gabung[$n - 1][1])) {
                if ($r[1]->gt($gabung[$n - 1][1])) {
                    $gabung[$n - 1][1] = $r[1];
                }
            } else {
                $gabung[] = $r;
            }
        }

        return $gabung;
    }

    private function total(array $rentang): int
    {
        return (int) array_sum(array_map(fn ($s) => $s[0]->diffInSeconds($s[1]), $rentang));
    }

    /** Surat Jalan terkirim hari itu tanpa scan Meja Packing (ambil di toko dikecualikan). */
    private function tanpaScan(Carbon $date): Collection
    {
        return DB::table('sales_deliveries as d')->join('sales_orders as s', 's.id', '=', 'd.sales_order_id')
            ->where('d.status', 'posted')->whereDate('d.delivery_date', $date)
            ->where(fn ($q) => $q->whereNull('d.delivery_method')->orWhere('d.delivery_method', '!=', 'ambil_toko'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('packing_catatan as c')
                ->whereColumn('c.sales_order_id', 'd.sales_order_id')->whereIn('c.status', ['berjalan', 'selesai']))
            ->orderBy('s.order_number')
            ->get(['s.id', 's.order_number'])->unique('id')->values();
    }
}
