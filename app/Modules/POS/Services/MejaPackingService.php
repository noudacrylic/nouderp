<?php

namespace App\Modules\POS\Services;

use App\Modules\Marketplace\Jubelio\Models\JubelioOrderLink;
use App\Modules\POS\Models\PackingCatatan;
use App\Modules\Sales\Models\SalesDelivery;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\SDM\Models\Karyawan;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Meja Packing (29 Nov 2026): petugas men-scan barcode resi (atau nomor pesanan) SEBELUM
 * mempacking → tercatat meja, petugas, pesanan, jam mulai. Scan KEDUA resi yang sama (setelah
 * resi ditempel) = selesai; scan resi lain juga menutup paket sebelumnya; tombol Selesai juga.
 * Layar HP (kamera) merekam video di antara kedua scan — lihat PackingVideoService.
 *
 * Gunanya dua: data penilaian Packing (jumlah & lama per paket) dan penanda waktu untuk
 * memotong klip Video Packing (meja = kamera). Yang di-scan: resi SJ / resi marketplace /
 * nomor SO / nomor pesanan marketplace (tanpa awalan "SP-").
 */
class MejaPackingService
{
    public const JUMLAH_MEJA = 2;

    /** Departemen yang petugasnya tampil paling atas di pilihan nama. */
    public const DEPARTEMEN = 'Packing';

    /**
     * Cocokkan teks hasil scan ke pesanan.
     *
     * @return array{so: ?SalesOrder, delivery: ?SalesDelivery, resi: ?string, kandidat: Collection}
     */
    public function cari(string $kode): array
    {
        $kode = trim($kode);
        $hasil = ['so' => null, 'delivery' => null, 'resi' => null, 'kandidat' => collect()];
        if ($kode === '') return $hasil;

        $sj = SalesDelivery::where('tracking_number', $kode)->where('status', '!=', 'void')
            ->whereNotNull('sales_order_id')->latest('id')->first();
        if ($sj) {
            return ['so' => SalesOrder::find($sj->sales_order_id), 'delivery' => $sj, 'resi' => $kode, 'kandidat' => collect()];
        }

        $link = JubelioOrderLink::where('tracking_no', $kode)->whereNotNull('sales_order_id')->latest('id')->first()
            ?? JubelioOrderLink::where('jubelio_salesorder_no', $kode)->whereNotNull('sales_order_id')->latest('id')->first();
        if ($link) {
            return ['so' => SalesOrder::find($link->sales_order_id), 'delivery' => null,
                'resi' => $link->tracking_no === $kode ? $kode : null, 'kandidat' => collect()];
        }

        // Nomor SO persis, atau nomor pesanan marketplace tanpa awalan kanal ("SP-xxxx").
        $so = SalesOrder::where('order_number', $kode)->first()
            ?? SalesOrder::where('order_number', 'like', '__-' . addcslashes($kode, '%_\\'))->latest('id')->first();
        if ($so) {
            return ['so' => $so, 'delivery' => null, 'resi' => null, 'kandidat' => collect()];
        }

        // Ketik manual sebagian nomor → tawarkan pilihan (pesanan aktif 60 hari terakhir).
        if (mb_strlen($kode) >= 3) {
            $like = '%' . addcslashes($kode, '%_\\') . '%';
            $hasil['kandidat'] = SalesOrder::where('status', 'confirmed')
                ->where('created_at', '>=', now()->subDays(60))
                ->where('order_number', 'like', $like)
                ->latest('id')->limit(8)->get(['id', 'order_number']);
        }

        return $hasil;
    }

    /**
     * Mulai packing satu paket di meja.
     *
     * tingkat: ok | blokir (batal — jangan dikirim) | konfirmasi (perlu "Tetap packing") |
     * tidak_dikenal | kandidat (pilih dari daftar).
     */
    public function mulai(string $kode, int $meja, ?int $karyawanId, ?int $userId, bool $ulang = false, ?int $soId = null): array
    {
        $temu = $soId ? ['so' => SalesOrder::find($soId), 'delivery' => null, 'resi' => null, 'kandidat' => collect()] : $this->cari($kode);
        $so = $temu['so'];
        if (!$so) {
            return $temu['kandidat']->isNotEmpty()
                ? ['tingkat' => 'kandidat', 'pesan' => 'Pilih pesanannya:', 'kandidat' => $temu['kandidat']->map->only(['id', 'order_number'])->values()]
                : ['tingkat' => 'tidak_dikenal', 'pesan' => "Kode \"{$kode}\" tidak dikenali sebagai resi atau nomor pesanan."];
        }

        $batal = $this->alasanBatal($so);
        if ($batal) {
            return ['tingkat' => 'blokir', 'pesan' => $batal . ' — JANGAN dipacking/dikirim. Kabari admin.', 'so' => $so->order_number];
        }

        $berjalan = PackingCatatan::where('meja', $meja)->where('status', 'berjalan')->latest('id')->first();
        // Scan kedua resi yang sama = paket selesai (resi sudah ditempel, video ditutup).
        // Label kurir memuat barcode resi DAN nomor pesanan: kamera HP bisa membaca yang mana saja, jadi
        // nomor pesanan (resi null) atau catatan tanpa resi juga menutup. Hanya RESI LAIN dari pesanan
        // yang sama (paket ke-2 dst.) yang dianggap paket baru.
        $resiSama = $berjalan && ($berjalan->resi === $temu['resi'] || $temu['resi'] === null || $berjalan->resi === null);
        if ($berjalan && !$soId && $berjalan->sales_order_id === $so->id && $resiSama) {
            $berjalan->update(['status' => 'selesai', 'selesai_at' => now(), 'cara_selesai' => 'scan_kedua']);

            return ['tingkat' => 'selesai', 'pesan' => 'Selesai ' . $so->order_number . ' (' . self::teksDurasi($berjalan->detik()) . ').',
                'selesai_id' => $berjalan->id];
        }

        if (!$ulang) {
            $peringatan = $this->peringatanUlang($so, $temu['resi'], $meja);
            if ($peringatan) {
                return ['tingkat' => 'konfirmasi', 'pesan' => $peringatan, 'so' => $so->order_number, 'so_id' => $so->id];
            }
        }

        $catatan = DB::transaction(function () use ($meja, $so, $temu, $kode, $karyawanId, $userId, $ulang) {
            PackingCatatan::where('meja', $meja)->where('status', 'berjalan')->lockForUpdate()->get()
                ->each(fn (PackingCatatan $c) => $c->update(['status' => 'selesai', 'selesai_at' => now(), 'cara_selesai' => 'scan_berikut']));

            return PackingCatatan::create([
                'sales_order_id' => $so->id, 'sales_delivery_id' => $temu['delivery']?->id,
                'kode' => mb_substr($kode !== '' ? $kode : $so->order_number, 0, 100), 'resi' => $temu['resi'],
                'jenis_paket' => JenisPaketService::dariPesanan($so),
                'meja' => $meja, 'karyawan_id' => $karyawanId, 'user_id' => $userId,
                'status' => 'berjalan', 'mulai_at' => now(), 'ulang' => $ulang,
            ]);
        });

        return ['tingkat' => 'ok', 'pesan' => 'Mulai packing ' . $so->order_number . '.', 'catatan' => $catatan];
    }

    public function selesai(int $meja): ?PackingCatatan
    {
        $c = PackingCatatan::where('meja', $meja)->where('status', 'berjalan')->latest('id')->first();
        $c?->update(['status' => 'selesai', 'selesai_at' => now(), 'cara_selesai' => 'tombol']);

        return $c;
    }

    /** Salah scan → catatan dibuang dari hitungan (tidak dihapus). */
    public function batal(int $id): void
    {
        PackingCatatan::whereKey($id)->update(['status' => 'batal', 'selesai_at' => DB::raw('COALESCE(selesai_at, NOW())')]);
    }

    public function berjalan(int $meja): ?PackingCatatan
    {
        return PackingCatatan::where('meja', $meja)->where('status', 'berjalan')->latest('id')->first();
    }

    /** Pesanan batal/diminta batal → teks peringatan; null = boleh dipacking. */
    public function alasanBatal(SalesOrder $so): ?string
    {
        $status = $so->status instanceof \BackedEnum ? $so->status->value : (string) $so->status;
        if (in_array($status, ['void', 'cancelled'], true)) return 'PESANAN DIBATALKAN';

        $link = JubelioOrderLink::where('sales_order_id', $so->id)->first();
        if ($link?->last_status === 'canceled') return 'PESANAN DIBATALKAN DI MARKETPLACE';
        if ($link?->cancel_requested) return 'PEMBELI MINTA BATAL';

        return null;
    }

    private function peringatanUlang(SalesOrder $so, ?string $resi, int $meja): ?string
    {
        $lain = PackingCatatan::with('karyawan:id,name')->where('sales_order_id', $so->id)
            ->where('status', 'berjalan')->where('meja', '!=', $meja)->first();
        if ($lain) {
            return "Pesanan {$so->order_number} sedang dipacking di Meja {$lain->meja}"
                . ($lain->karyawan ? " oleh {$lain->karyawan->name}" : '') . '.';
        }

        // Resi lain dari pesanan yang sama (dikirim beberapa paket) bukan packing ulang.
        $sudah = PackingCatatan::with('karyawan:id,name')->where('sales_order_id', $so->id)->where('status', 'selesai')
            ->when($resi !== null, fn ($q) => $q->where(fn ($w) => $w->where('resi', $resi)->orWhereNull('resi')))
            ->latest('id')->first();
        if ($sudah) {
            return "Pesanan {$so->order_number} SUDAH dipacking"
                . ($sudah->karyawan ? " oleh {$sudah->karyawan->name}" : '')
                . ' ' . $sudah->mulai_at->translatedFormat('j M H:i') . " (Meja {$sudah->meja}).";
        }

        return null;
    }

    /** Isi kartu untuk layar meja. */
    public function detail(PackingCatatan $c): array
    {
        $so = SalesOrder::with(['items.product:id,name,sku,sale_type'])->find($c->sales_order_id);
        $link = $so ? JubelioOrderLink::where('sales_order_id', $so->id)->first() : null;
        $gambar = app(GambarProdukService::class);

        $qtySj = [];
        if ($c->sales_delivery_id) {
            $qtySj = DB::table('sales_delivery_items')->where('sales_delivery_id', $c->sales_delivery_id)
                ->groupBy('sales_order_item_id')->selectRaw('sales_order_item_id, SUM(qty) q')->pluck('q', 'sales_order_item_id')->all();
        }

        $barang = [];
        foreach ($so?->items ?? [] as $i) {
            $p = $i->product;
            if ($p && in_array($p->sale_type, ['service', 'non_stock'], true)) continue;
            if ($qtySj && !isset($qtySj[$i->id])) continue;   // resi ini tak memuat baris tsb.
            $qty = $qtySj ? (float) $qtySj[$i->id] : (float) $i->qty * (float) ($i->conversion_to_base ?: 1);
            $barang[] = [
                'nama'   => $i->description ?: ($p->name ?? '-'),
                'sku'    => $p->sku ?? null,
                'qty'    => rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.'),
                'gambar' => $gambar->url($i->product_id),
            ];
        }

        $peringatan = [];
        if ($so && !$link && !$so->is_tempo && (float) $so->grand_total - (float) $so->paid_amount > 0.01) {
            $peringatan[] = 'Belum lunas — sisa Rp ' . number_format((float) $so->grand_total - (float) $so->paid_amount, 0, ',', '.');
        }
        if ($c->ulang) $peringatan[] = 'Packing ulang (pesanan ini pernah dipacking).';
        // Pesanan toko mitra dropship: pembelinya pelanggan partner, bukan pelanggan Noud.
        if ($so && ($mitra = app(\App\Modules\Sales\Services\MitraDropshipService::class)->untukCustomer((int) $so->customer_id))) {
            $peringatan[] = 'DROPSHIP ' . $mitra->nama_toko . ' — kemas TANPA brosur, kartu, atau identitas Noud.';
        }

        return [
            'id'         => $c->id,
            'so'         => $so?->order_number,
            'so_id'      => $so?->id,
            'pelanggan'  => $so ? ($so->namaTujuan() ?: '-') : '-',
            'kurir'      => $link ? ($link->shipper ?: 'Marketplace') : ($so ? ($so->isPickup() ? 'Ambil di Toko' : ($so->shipping_service_name ?: $so->deliveryMethodLabel())) : '-'),
            'resi'       => $c->resi,
            'catatan'    => $so?->notes,
            'instruksi'  => $so?->seller_notes,
            'barang'     => $barang,
            'peringatan' => $peringatan,
            'mulai'      => $c->mulai_at?->toIso8601String(),
            'petugas'    => $c->karyawan?->name,
            'video_potong' => (int) $c->video_potong,
        ];
    }

    /** Paket di meja ini pada tanggal tsb (terbaru di atas). */
    public function riwayat(int $meja, Carbon $tanggal): Collection
    {
        return PackingCatatan::with(['order:id,order_number', 'karyawan:id,name'])
            ->where('meja', $meja)->whereIn('status', ['berjalan', 'selesai'])
            ->whereBetween('mulai_at', [$tanggal->copy()->startOfDay(), $tanggal->copy()->endOfDay()])
            ->latest('mulai_at')->get();
    }

    /** Ringkasan per petugas pada tanggal tsb: jumlah paket & median lama. */
    public function ringkasan(Carbon $tanggal): Collection
    {
        return PackingCatatan::with('karyawan:id,name')->where('status', 'selesai')
            ->whereBetween('mulai_at', [$tanggal->copy()->startOfDay(), $tanggal->copy()->endOfDay()])
            ->get()->groupBy('karyawan_id')
            ->map(function (Collection $g) {
                $d = $g->map->detik()->sort()->values();
                $n = $d->count();
                $median = $n ? ($n % 2 ? $d[intdiv($n, 2)] : intdiv($d[$n / 2 - 1] + $d[$n / 2], 2)) : 0;

                return ['nama' => $g->first()->karyawan?->name ?? '—', 'paket' => $n, 'median' => $median];
            })->sortByDesc('paket')->values();
    }

    /** Pilihan nama: petugas Packing dulu, lalu karyawan aktif lain. */
    public function petugas(): Collection
    {
        return Karyawan::with('department:id,name')->where('is_active', true)->orderBy('name')->get(['id', 'name', 'department_id'])
            ->sortBy(fn ($k) => ($k->department?->name === self::DEPARTEMEN ? '0' : '1') . $k->name)
            ->map(fn ($k) => ['id' => $k->id, 'nama' => $k->name, 'packing' => $k->department?->name === self::DEPARTEMEN])
            ->values();
    }

    public static function teksDurasi(?int $detik): string
    {
        if ($detik === null) return '—';
        $m = intdiv($detik, 60);
        $s = $detik % 60;

        return $m >= 60 ? intdiv($m, 60) . ' j ' . ($m % 60) . ' m' : ($m > 0 ? "{$m} m {$s} d" : "{$s} d");
    }
}
