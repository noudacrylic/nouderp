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
            'modal'     => $this->svc->posisiModal($mitra),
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
            'tahan'    => collect($orders->items())->mapWithKeys(fn ($so) => [$so->id => $this->svc->alasanTahan($mitra, $so)])->filter()->all(),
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
            'modal'      => $this->svc->posisiModal($mitra),
            'mutasi'     => $mitra->modalMutasi()->latest('tanggal')->latest('id')->limit(10)->get(['id', 'tanggal', 'jenis', 'jumlah']),
            'faktur'     => $this->svc->fakturTerbuka($mitra)->with('items:id,sales_invoice_id,description,qty,unit_price')->get(),
            'akanDitagih' => $this->svc->akanDitagih($mitra),
            'setoran'    => \App\Modules\Sales\Models\MitraSetoran::where('mitra_dropship_id', $mitra->id)->latest('id')->limit(10)->get(),
        ]);
    }

    /** Partner mengunggah bukti setor; admin memverifikasinya di ERP. */
    public function setor(Request $request)
    {
        $mitra = $this->mitra();
        $data = $request->validate([
            'tanggal' => 'required|date|before_or_equal:today',
            'jumlah'  => 'required|string|max:30',
            'bukti'   => 'required|file|mimes:jpg,jpeg,png,webp,heic,pdf|max:8192',
            'catatan' => 'nullable|string|max:500',
        ], [], ['bukti' => 'Bukti transfer']);

        $jumlah = (float) clean_number((string) $data['jumlah']);
        if ($jumlah <= 0) {
            return back()->withInput()->withErrors(['jumlah' => 'Jumlah setor belum diisi.']);
        }

        $this->svc->simpanSetoran($mitra, ['tanggal' => $data['tanggal'], 'jumlah' => $jumlah, 'catatan' => $data['catatan'] ?? null],
            $request->file('bukti'), auth()->id());

        return redirect()->route('mitra.tagihan')->with('success', 'Bukti setor terkirim. Noud akan memeriksanya.');
    }

    public function buktiSetoran(int $id)
    {
        $setoran = \App\Modules\Sales\Models\MitraSetoran::where('mitra_dropship_id', $this->mitra()->id)->findOrFail($id);

        return \Illuminate\Support\Facades\Storage::disk('local')->response($setoran->bukti_path);
    }
}
