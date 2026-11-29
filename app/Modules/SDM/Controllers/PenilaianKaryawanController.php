<?php

namespace App\Modules\SDM\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Production\Models\Department;
use App\Modules\Production\Services\JedaMesinService;
use App\Modules\Production\Services\PenilaianCncService;
use App\Modules\Production\Services\PenilaianKinerjaService;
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

    public function index(Request $request, PenilaianKinerjaService $pk, PenilaianCncService $cnc)
    {
        abort_unless($request->user()?->role === 'super_admin', 403);
        $bulan = preg_match('/^\d{4}-\d{2}$/', (string) $request->input('bulan'))
            ? Carbon::parse($request->input('bulan') . '-01') : now()->startOfMonth();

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

        return view('erp.sdm.penilaian.index', [
            'bulan'    => $bulan,
            'baris'    => collect($baris)->sortByDesc(fn ($b) => $b['nilai'] ?? -1)->values(),
            'tingkat'  => collect($pk->param()['tingkat'])->values(),
            'berjalan' => $bulan->isSameMonth(now()),
        ]);
    }
}
