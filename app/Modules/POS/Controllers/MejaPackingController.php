<?php

namespace App\Modules\POS\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\POS\Models\PackingCatatan;
use App\Modules\POS\Services\MejaPackingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Layar Meja Packing — satu perangkat per meja, scanner barcode berlaku sebagai keyboard
 * (ketik kode + Enter). Meja & petugas disimpan di perangkat (localStorage) dan ikut tiap kiriman.
 */
class MejaPackingController extends Controller
{
    public function __construct(private MejaPackingService $svc) {}

    public function index()
    {
        return view('erp.pos.fulfillment.meja-packing', [
            'petugas'    => $this->svc->petugas(),
            'jumlahMeja' => MejaPackingService::JUMLAH_MEJA,
        ]);
    }

    /** Keadaan meja: paket berjalan + riwayat & ringkasan hari ini. */
    public function keadaan(Request $request): JsonResponse
    {
        $meja = $this->meja($request);
        $c = $this->svc->berjalan($meja);

        return response()->json($this->paket($meja, $c));
    }

    public function scan(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kode'        => ['nullable', 'string', 'max:200'],
            'so_id'       => ['nullable', 'integer'],
            'karyawan_id' => ['required', 'integer', 'exists:sdm_karyawan,id'],
            'ulang'       => ['nullable', 'boolean'],
        ]);
        $meja = $this->meja($request);

        $h = $this->svc->mulai((string) ($data['kode'] ?? ''), $meja, (int) $data['karyawan_id'], auth()->id(),
            (bool) ($data['ulang'] ?? false), isset($data['so_id']) ? (int) $data['so_id'] : null);

        $c = $h['catatan'] ?? null;
        unset($h['catatan']);

        return response()->json($h + $this->paket($meja, $c ?? $this->svc->berjalan($meja)));
    }

    public function selesai(Request $request): JsonResponse
    {
        $meja = $this->meja($request);
        $c = $this->svc->selesai($meja);

        return response()->json(['tingkat' => 'ok', 'pesan' => $c ? 'Paket selesai.' : 'Tidak ada paket berjalan.'] + $this->paket($meja, null));
    }

    public function batal(Request $request, int $catatan): JsonResponse
    {
        $meja = $this->meja($request);
        abort_unless(PackingCatatan::whereKey($catatan)->where('meja', $meja)->exists(), 404);
        $this->svc->batal($catatan);

        return response()->json(['tingkat' => 'ok', 'pesan' => 'Catatan dibatalkan (salah scan).'] + $this->paket($meja, $this->svc->berjalan($meja)));
    }

    private function meja(Request $request): int
    {
        $meja = (int) $request->input('meja');
        abort_unless($meja >= 1 && $meja <= MejaPackingService::JUMLAH_MEJA, 422, 'Meja tidak dikenal.');

        return $meja;
    }

    private function paket(int $meja, ?PackingCatatan $c): array
    {
        $hari = now();

        return [
            'berjalan'  => $c && $c->status === 'berjalan' ? $this->svc->detail($c->loadMissing('karyawan:id,name')) : null,
            'riwayat'   => $this->svc->riwayat($meja, $hari)->map(fn (PackingCatatan $r) => [
                'id'      => $r->id,
                'so'      => $r->order?->order_number ?? $r->kode,
                'resi'    => $r->resi,
                'petugas' => $r->karyawan?->name,
                'mulai'   => $r->mulai_at?->format('H:i'),
                'selesai' => $r->selesai_at?->format('H:i'),
                'durasi'  => MejaPackingService::teksDurasi($r->status === 'selesai' ? $r->detik() : null),
                'status'  => $r->status,
                'ulang'   => $r->ulang,
            ])->values(),
            'ringkasan' => $this->svc->ringkasan($hari)->map(fn ($r) => $r + ['median_teks' => MejaPackingService::teksDurasi($r['median'])]),
        ];
    }
}
