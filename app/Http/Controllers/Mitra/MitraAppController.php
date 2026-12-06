<?php

namespace App\Http\Controllers\Mitra;

use App\Http\Controllers\Controller;
use App\Modules\Sales\Models\MitraDropship;
use App\Modules\Sales\Services\MitraDropshipService;
use Illuminate\Http\Request;

/**
 * Aplikasi Mitra (`/mitra`) — layar partner dropship. Mitra SELALU diambil dari akun yang
 * login (middleware `mitra`), tidak pernah dari parameter request, supaya partner tak bisa
 * mengintip data toko lain.
 */
class MitraAppController extends Controller
{
    public function __construct(private MitraDropshipService $svc) {}

    private function mitra(): MitraDropship
    {
        return auth()->user()->mitraDropship;
    }

    public function beranda()
    {
        $mitra = $this->mitra();
        $laporan = $this->svc->laporanBulanan($mitra, 1);

        return view('mitra.beranda', [
            'mitra'     => $mitra,
            'ringkasan' => $this->svc->ringkasan($mitra),
            'bulanIni'  => $laporan[0] ?? null,
            'diproses'  => $this->svc->pesanan($mitra, 'proses')->count(),
            'dikirim'   => $this->svc->pesanan($mitra, 'kirim')->count(),
        ]);
    }

    public function katalog(Request $request)
    {
        $mitra = $this->mitra();

        return view('mitra.katalog', [
            'mitra'   => $mitra,
            'katalog' => $this->svc->katalog($mitra, trim((string) $request->q) ?: null),
        ]);
    }

    public function pesanan(Request $request)
    {
        $mitra = $this->mitra();
        $filter = array_key_exists((string) $request->status, MitraDropshipService::FILTER_PESANAN) ? $request->status : null;
        $orders = $this->svc->pesanan($mitra, $filter)->paginate(20)->withQueryString();

        return view('mitra.pesanan', [
            'mitra'    => $mitra,
            'orders'   => $orders,
            'filter'   => $filter,
            'pelengkap' => $this->svc->pelengkapPesanan($orders->items()),
        ]);
    }

    public function laporan()
    {
        $mitra = $this->mitra();

        return view('mitra.laporan', [
            'mitra'    => $mitra,
            'bulanan'  => $this->svc->laporanBulanan($mitra, 6),
            'terlaris' => $this->svc->produkTerlaris($mitra, 30),
        ]);
    }

    public function tagihan()
    {
        $mitra = $this->mitra();

        return view('mitra.tagihan', [
            'mitra'      => $mitra,
            'ringkasan'  => $this->svc->ringkasan($mitra),
            'faktur'     => $this->svc->fakturTerbuka($mitra)->with('items:id,sales_invoice_id,description,qty,unit_price')->get(),
            'akanDitagih' => $this->svc->akanDitagih($mitra),
        ]);
    }
}
