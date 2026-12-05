<?php

namespace App\Modules\POS\Services;

use App\Models\ProductionSetting;
use App\Modules\POS\Models\PackingCatatan;
use App\Modules\Sales\Models\SalesReturn;
use App\Modules\SDM\Models\Attendance;
use App\Modules\SDM\Models\Karyawan;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Penilaian petugas Packing per bulan (5 Des 2026, keputusan owner):
 *  - Pencatatan: tiap paket wajib di-scan di Meja Packing. Paket yang terkirim (Surat Jalan posted,
 *    bukan ambil di toko) tanpa catatan scan = PELANGGARAN, dibebankan ke SEMUA petugas Packing
 *    yang absen masuk pada tanggal Surat Jalan (tak diketahui siapa yang mem-packing).
 *    Hanya dihitung sejak tanggal "mulai berlaku" yang diisi owner.
 *  - Kesalahan packing: retur ber-penyebab "packing" mengurangi nilai petugas yang mem-packing
 *    pesanan itu (catatan Meja Packing); tanpa catatan → petugas yang masuk hari kirim.
 *  - Kecepatan: lama packing vs waktu standar per jenis paket (JenisPaketService). Standar diisi
 *    owner setelah ±1 bulan data; usulannya median. Catatan yang ditutup "scan_berikut" (lupa
 *    ditutup) tidak dipakai — lamanya ikut menghitung jeda sampai paket berikutnya.
 *
 * Bulan pertama hanya pantauan: belum ada nilai akhir/bobot bonus.
 */
class PenilaianPackingService
{
    /** Ditutup dengan cara ini → lamanya bisa dipercaya untuk kecepatan. */
    public const CARA_SAH = ['scan_kedua', 'tombol'];

    public function pengaturan(): array
    {
        $p = ProductionSetting::first()?->penilaian_packing ?: [];
        $standar = [];
        foreach (array_keys(JenisPaketService::JENIS) as $j) {
            $v = $p['standar'][$j] ?? null;
            $standar[$j] = is_numeric($v) && $v > 0 ? round((float) $v, 1) : null;
        }

        return [
            'mulai'   => !empty($p['mulai']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $p['mulai']) ? $p['mulai'] : null,
            'standar' => $standar,
        ];
    }

    public function simpanPengaturan(?string $mulai, array $standar): array
    {
        $s = ProductionSetting::first() ?? new ProductionSetting();
        $bersih = [];
        foreach (array_keys(JenisPaketService::JENIS) as $j) {
            $v = str_replace(',', '.', (string) ($standar[$j] ?? ''));
            $bersih[$j] = is_numeric($v) && (float) $v > 0 ? round(min(600, (float) $v), 1) : null;
        }
        $s->penilaian_packing = [
            'mulai'   => $mulai && preg_match('/^\d{4}-\d{2}-\d{2}$/', $mulai) ? $mulai : null,
            'standar' => $bersih,
        ];
        $s->save();

        return $this->pengaturan();
    }

    /**
     * @return array{petugas: Collection, jenis: Collection, pelanggaran: Collection, salah: Collection, mulai: ?string, tim: array}
     */
    public function bulan(Carbon $bulan): array
    {
        $awal = $bulan->copy()->startOfMonth();
        $akhir = $bulan->copy()->endOfMonth();
        $atur = $this->pengaturan();

        $catatan = PackingCatatan::with('karyawan:id,name')->where('status', 'selesai')
            ->whereBetween('mulai_at', [$awal, $akhir])->get();
        $catatan->each(function (PackingCatatan $c) {
            if (!$c->jenis_paket && $c->sales_order_id) {
                $so = $c->order()->first();
                if ($so) $c->jenis_paket = JenisPaketService::dariPesanan($so);
            }
        });

        $pelanggaran = $this->pelanggaran($awal, $akhir, $atur['mulai']);
        $salah = $this->salahPacking($awal, $akhir);

        // Semua orang yang punya angka bulan ini.
        $orang = collect();
        $tambah = function (?int $id, ?string $nama) use ($orang) {
            $k = $id ?? 0;
            if (!$orang->has($k)) $orang->put($k, ['id' => $id, 'nama' => $nama ?? 'Tanpa nama petugas', 'catatan' => collect(), 'pelanggaran' => 0, 'salah' => 0]);
        };
        foreach ($catatan as $c) {
            $tambah($c->karyawan_id, $c->karyawan?->name);
            $orang[$c->karyawan_id ?? 0]['catatan']->push($c);
        }
        foreach ($pelanggaran as $p) {
            foreach ($p['petugas'] as $id => $nama) {
                $tambah($id, $nama);
                $o = $orang[$id]; $o['pelanggaran']++; $orang[$id] = $o;
            }
        }
        foreach ($salah as $r) {
            foreach ($r['petugas'] as $id => $nama) {
                $tambah($id, $nama);
                $o = $orang[$id]; $o['salah']++; $orang[$id] = $o;
            }
        }

        $petugas = $orang->map(function (array $o) use ($atur) {
            $paket = $o['catatan']->count();
            $kec = $this->kecepatan($o['catatan'], $atur['standar']);

            return [
                'id'          => $o['id'],
                'nama'        => $o['nama'],
                'paket'       => $paket,
                'pelanggaran' => $o['pelanggaran'],
                'salah'       => $o['salah'],
                'pencatatan'  => $paket + $o['pelanggaran'] ? round(100 * $paket / ($paket + $o['pelanggaran']), 1) : null,
                'kecepatan'   => $kec['rasio'],
                'dinilai'     => $kec['n'],
                'per_jenis'   => $this->perJenis($o['catatan'], $atur['standar']),
            ];
        })->sortByDesc('paket')->values();

        $paketTim = $catatan->count();
        $langgarTim = $pelanggaran->count();

        return [
            'petugas'     => $petugas,
            'jenis'       => $this->perJenis($catatan, $atur['standar']),
            'pelanggaran' => $pelanggaran,
            'salah'       => $salah,
            'mulai'       => $atur['mulai'],
            'tim'         => [
                'paket'       => $paketTim,
                'pelanggaran' => $langgarTim,
                'salah'       => $salah->count(),
                'pencatatan'  => $paketTim + $langgarTim ? round(100 * $paketTim / ($paketTim + $langgarTim), 1) : null,
            ],
        ];
    }

    /** Per jenis paket: jumlah, median lama (detik, hanya catatan sah), standar (menit). */
    public function perJenis(Collection $catatan, array $standar): Collection
    {
        return collect(JenisPaketService::JENIS)->map(function ($label, $j) use ($catatan, $standar) {
            $g = $catatan->filter(fn ($c) => ($c->jenis_paket ?? null) === $j);
            $d = $g->filter(fn ($c) => in_array($c->cara_selesai, self::CARA_SAH, true))->map->detik()->filter()->sort()->values();

            return ['jenis' => $j, 'label' => $label, 'n' => $g->count(), 'n_sah' => $d->count(),
                'median' => self::median($d), 'standar' => $standar[$j] ?? null];
        })->values();
    }

    /**
     * Rasio kecepatan = rata-rata (waktu standar ÷ lama nyata). 1,00 = tepat standar; >1 lebih cepat.
     * Satu paket dibatasi 0..2 supaya satu paket super cepat (salah scan) tidak menggelembungkan.
     *
     * @return array{rasio: ?float, n: int}
     */
    private function kecepatan(Collection $catatan, array $standar): array
    {
        $r = $catatan->filter(fn ($c) => in_array($c->cara_selesai, self::CARA_SAH, true) && ($standar[$c->jenis_paket] ?? null) && $c->detik())
            ->map(fn ($c) => min(2, $standar[$c->jenis_paket] * 60 / $c->detik()));

        return ['rasio' => $r->isEmpty() ? null : round($r->avg(), 2), 'n' => $r->count()];
    }

    /**
     * Paket terkirim tanpa scan: satu baris per pesanan per tanggal Surat Jalan.
     *
     * @return Collection<int, array{tanggal: string, so_id: int, order_number: string, delivery_number: string, petugas: array<int,string>}>
     */
    public function pelanggaran(Carbon $awal, Carbon $akhir, ?string $mulai): Collection
    {
        if (!$mulai) return collect();
        $dari = max($awal->toDateString(), $mulai);
        $sampai = min($akhir->toDateString(), now()->toDateString());
        if ($dari > $sampai) return collect();

        $baris = DB::table('sales_deliveries as d')->join('sales_orders as s', 's.id', '=', 'd.sales_order_id')
            ->where('d.status', 'posted')->whereBetween('d.delivery_date', [$dari, $sampai])
            ->where(fn ($q) => $q->whereNull('d.delivery_method')->orWhere('d.delivery_method', '!=', 'ambil_toko'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('packing_catatan as c')
                ->whereColumn('c.sales_order_id', 'd.sales_order_id')->whereIn('c.status', ['berjalan', 'selesai']))
            ->orderBy('d.delivery_date')->orderBy('d.id')
            ->get(['d.delivery_date', 'd.delivery_number', 's.id as so_id', 's.order_number'])
            ->unique(fn ($r) => $r->delivery_date . '|' . $r->so_id)->values();

        $hadir = $this->petugasHadir($baris->pluck('delivery_date')->unique()->all());

        return $baris->map(fn ($r) => [
            'tanggal'         => (string) $r->delivery_date,
            'so_id'           => (int) $r->so_id,
            'order_number'    => $r->order_number,
            'delivery_number' => $r->delivery_number,
            'petugas'         => $hadir[(string) $r->delivery_date] ?? [],
        ]);
    }

    /**
     * Retur ber-penyebab packing pada bulan tsb (tanggal retur).
     *
     * @return Collection<int, array{retur: SalesReturn, petugas: array<int,string>, dari: string}>
     */
    public function salahPacking(Carbon $awal, Carbon $akhir): Collection
    {
        return SalesReturn::with('salesOrder:id,order_number')->where('penyebab', 'packing')
            ->whereNotIn('status', ['cancelled', 'void'])
            ->whereBetween('return_date', [$awal->toDateString(), $akhir->toDateString()])
            ->orderBy('return_date')->get()
            ->map(function (SalesReturn $r) {
                $c = $r->sales_order_id ? PackingCatatan::with('karyawan:id,name')->where('sales_order_id', $r->sales_order_id)
                    ->where('status', 'selesai')->whereNotNull('karyawan_id')->latest('mulai_at')->first() : null;
                if ($c) return ['retur' => $r, 'petugas' => [$c->karyawan_id => $c->karyawan?->name ?? '—'], 'dari' => 'catatan Meja Packing'];

                $tgl = $r->sales_order_id ? DB::table('sales_deliveries')->where('sales_order_id', $r->sales_order_id)
                    ->where('status', 'posted')->orderBy('delivery_date')->value('delivery_date') : null;

                return ['retur' => $r, 'petugas' => $tgl ? ($this->petugasHadir([(string) $tgl])[(string) $tgl] ?? []) : [],
                    'dari' => $tgl ? 'tanpa scan — petugas masuk ' . Carbon::parse($tgl)->format('d/m') : 'tanpa scan & tanpa Surat Jalan'];
            });
    }

    /** @return array<string, array<int,string>> tanggal → [karyawan_id => nama] petugas Packing yang masuk */
    public function petugasHadir(array $tanggal): array
    {
        if (!$tanggal) return [];
        $ids = Karyawan::whereHas('department', fn ($q) => $q->where('name', MejaPackingService::DEPARTEMEN))
            ->pluck('name', 'id');
        if ($ids->isEmpty()) return [];

        $hasil = [];
        Attendance::whereIn('karyawan_id', $ids->keys())->whereIn('tanggal', $tanggal)
            ->where(fn ($q) => $q->whereNotNull('on_work1')->orWhere('working_hours', '>', 0))
            ->get(['karyawan_id', 'tanggal'])
            ->each(function ($a) use (&$hasil, $ids) {
                $hasil[$a->tanggal->toDateString()][$a->karyawan_id] = $ids[$a->karyawan_id];
            });

        return $hasil;
    }

    public static function median(Collection $d): ?int
    {
        $d = $d->sort()->values();
        $n = $d->count();
        if (!$n) return null;

        return $n % 2 ? (int) $d[intdiv($n, 2)] : intdiv($d[$n / 2 - 1] + $d[$n / 2], 2);
    }
}
