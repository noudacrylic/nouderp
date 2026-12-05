<?php

namespace App\Modules\SDM\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Production\Models\Department;
use App\Modules\Production\Services\JedaMesinService;
use App\Modules\Production\Services\PenilaianCncService;
use App\Modules\Production\Services\PenilaianKinerjaService;
use App\Modules\POS\Services\PenilaianPackingService;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * SDM → Penilaian Karyawan → Ringkasan (29 Nov 2026): semua karyawan yang sudah punya penilaian,
 * satu tabel per bulan. Rapor rinci per divisi tetap di tab masing-masing (Assembling, CNC).
 * Divisi non-produksi menyusul. Khusus owner.
 */
class PenilaianKaryawanController extends Controller
{
    /** Divisi penilaian performa per OP (sama dengan WaktuStandarController::DIVISI). */
    private const DIVISI_PERFORMA = [2];

    private function bulanDari(Request $request): Carbon
    {
        return preg_match('/^\d{4}-\d{2}$/', (string) $request->input('bulan'))
            ? Carbon::parse($request->input('bulan') . '-01') : now()->startOfMonth();
    }

    public function index(Request $request, PenilaianKinerjaService $pk, PenilaianCncService $cnc, PenilaianPackingService $packing)
    {
        abort_unless($request->user()?->role === 'super_admin', 403);
        $bulan = $this->bulanDari($request);

        $baris = [];
        foreach (Department::whereIn('id', self::DIVISI_PERFORMA)->get(['id', 'name']) as $d) {
            foreach ($pk->bulan($d->id, $bulan)['pelaksana'] as $p) {
                if (!($p['n'] ?? 0) && !($p['ditahan'] ?? 0)) continue;
                $baris[] = [
                    'divisi'  => $d->name,
                    'nama'    => $p['nama'],
                    'nilai'   => $p['rata'] ?? null,
                    'tingkat' => $p['tingkat'] ?? null,
                    'ukuran'  => ($p['n'] ?? 0) . ' OP' . (($p['ditahan'] ?? 0) ? ' · ' . $p['ditahan'] . ' ditahan' : ''),
                    'url'     => route('sdm.penilaian.assembling', ['orang' => $p['id'], 'bulan' => $bulan->format('Y-m')]),
                ];
            }
        }
        foreach (JedaMesinService::operator() as $op) {
            $n = $cnc->bulan($op, $bulan)['nilai'];
            if (!$n['n'] && !$n['ditahan']) continue;
            $baris[] = [
                'divisi'  => 'CNC',
                'nama'    => $op->name,
                'nilai'   => $n['akhir'],
                'tingkat' => $n['tingkat'],
                'ukuran'  => $n['n'] . ' kejadian tanggap' . ($n['ditahan'] ? ' · ' . $n['ditahan'] . ' ditahan' : ''),
                'url'     => route('sdm.penilaian.cnc', ['orang' => $op->id, 'bulan' => $bulan->format('Y-m')]),
            ];
        }

        // Packing: bulan pertama hanya pantauan (belum ada nilai akhir) — tampil dengan ukurannya saja.
        foreach ($packing->bulan($bulan)['petugas'] as $p) {
            if (!$p['id']) continue;
            $baris[] = [
                'divisi'  => 'Packing',
                'nama'    => $p['nama'],
                'nilai'   => null,
                'tingkat' => null,
                'ukuran'  => $p['paket'] . ' paket · ' . $p['pelanggaran'] . ' tanpa scan · ' . $p['salah'] . ' salah packing',
                'url'     => route('sdm.penilaian.packing', ['bulan' => $bulan->format('Y-m')]),
            ];
        }

        return view('erp.sdm.penilaian.index', [
            'bulan'    => $bulan,
            'baris'    => collect($baris)->sortByDesc(fn ($b) => $b['nilai'] ?? -1)->values(),
            'tingkat'  => collect($pk->param()['tingkat'])->values(),
            'berjalan' => $bulan->isSameMonth(now()),
        ]);
    }

    /** Tab Packing: rapor per petugas + daftar paket tanpa scan & salah packing + waktu standar per jenis. */
    public function packing(Request $request, PenilaianPackingService $packing)
    {
        abort_unless($request->user()?->role === 'super_admin', 403);
        $bulan = $this->bulanDari($request);

        return view('erp.sdm.penilaian.packing', [
            'bulan'    => $bulan,
            'data'     => $packing->bulan($bulan),
            'atur'     => $packing->pengaturan(),
            'berjalan' => $bulan->isSameMonth(now()),
        ]);
    }

    public function simpanPacking(Request $request, PenilaianPackingService $packing)
    {
        abort_unless($request->user()?->role === 'super_admin', 403);
        $request->validate(['mulai' => 'nullable|date_format:Y-m-d', 'standar' => 'nullable|array']);
        $packing->simpanPengaturan($request->input('mulai'), (array) $request->input('standar', []));

        return back()->with('success', 'Pengaturan penilaian Packing disimpan.');
    }
}
