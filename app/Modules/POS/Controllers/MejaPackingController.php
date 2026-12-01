<?php

namespace App\Modules\POS\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\POS\Models\PackingCatatan;
use App\Modules\POS\Services\MejaPackingService;
use App\Modules\POS\Services\PackingVideoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Layar Meja Packing — satu perangkat per meja, scanner barcode berlaku sebagai keyboard
 * (ketik kode + Enter). Meja & petugas disimpan di perangkat (localStorage) dan ikut tiap kiriman.
 */
class MejaPackingController extends Controller
{
    public function __construct(private MejaPackingService $svc, private PackingVideoService $video) {}

    public function index()
    {
        return view('erp.pos.fulfillment.meja-packing', [
            'petugas'    => $this->svc->petugas(),
            'jumlahMeja' => MejaPackingService::JUMLAH_MEJA,
        ]);
    }

    /** Layar HP kamera: scan + rekam video paket (satu HP = satu meja). */
    public function kamera()
    {
        return view('erp.pos.fulfillment.meja-packing-kamera', [
            'petugas'    => $this->svc->petugas(),
            'jumlahMeja' => MejaPackingService::JUMLAH_MEJA,
            'nas'        => $this->video->tersambung(),
        ]);
    }

    /** Satu potongan video (badan permintaan = data biner), ?seq=N&mime=… */
    public function videoPotong(Request $request, PackingCatatan $catatan): JsonResponse
    {
        $seq = (int) $request->query('seq', -1);
        abort_if($seq < 0, 422, 'Nomor potongan tidak ada.');
        $isi = $request->getContent();
        abort_if($isi === '', 422, 'Potongan kosong.');

        $h = $this->video->terima($catatan, $seq, $isi, $request->query('mime'));

        return response()->json(['pesan' => $h['pesan'], 'diterima' => $h['diterima']], $h['status']);
    }

    public function videoTutup(Request $request, PackingCatatan $catatan): JsonResponse
    {
        $this->video->tutup($catatan, (int) $request->input('total', 0));

        return response()->json(['status' => $catatan->fresh()->video_status]);
    }

    /** Putar/unduh video satu paket (mendukung Range — bisa digeser di pemutar). */
    public function video(Request $request, PackingCatatan $catatan)
    {
        $p = $this->video->pathPenuh($catatan);
        abort_unless($p && is_file($p), 404, 'Video tidak ditemukan.');
        $nama = basename($p);

        return response()->file($p, [
            'Content-Type'        => $catatan->video_mime ?: 'video/webm',
            'Content-Disposition' => ($request->boolean('unduh') ? 'attachment' : 'inline') . '; filename="' . $nama . '"',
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
        $c = PackingCatatan::whereKey($catatan)->where('meja', $meja)->firstOrFail();
        $this->svc->batal($catatan);
        $this->video->hapus($c);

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
            'jam'       => $hari->getTimestampMs(),   // jam server untuk stempel waktu di video
            'tz_menit'  => $hari->utcOffset(),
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
                'video'   => $r->video_path ? route('pos.fulfillment.meja-packing.video', $r->id) : null,
                'video_status' => $r->video_status,
            ])->values(),
            'ringkasan' => $this->svc->ringkasan($hari)->map(fn ($r) => $r + ['median_teks' => MejaPackingService::teksDurasi($r['median'])]),
        ];
    }
}
