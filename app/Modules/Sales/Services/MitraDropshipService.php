<?php

namespace App\Modules\Sales\Services;

use App\Enums\SalesOrderStatus;
use App\Models\SalesInvoice;
use App\Modules\Marketplace\Jubelio\Models\JubelioOrderLink;
use App\Modules\Production\Services\PreorderAutoProductionService;
use App\Modules\Sales\Models\MitraDropship;
use App\Modules\Sales\Models\MitraHarga;
use App\Modules\Sales\Models\SalesOrder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Mitra dropship — partner menjual produk Noud di tokonya sendiri; Noud memproduksi & mengirim.
 *
 * Pesanan toko partner masuk lewat Jubelio (toko dipetakan ke customer partner) dan dicatat
 * sebagai PENJUALAN NOUD KE PARTNER, bukan penjualan marketplace Noud:
 *  - harga baris = harga beli partner (bukan harga jual pembeli di marketplace);
 *  - tanpa ongkir, biaya admin, DP ke saldo ditahan, maupun settlement — uang marketplace
 *    milik partner. Customer partner sengaja TIDAK diberi MarketplaceConfig;
 *  - faktur baru terbit saat pesanan SELESAI (kesepakatan: yang ditagih hanya pesanan
 *    selesai). Sampai saat itu barang tercatat terkirim belum ditagih; HPP ikut menunggu
 *    karena HPP dibukukan oleh jurnal faktur.
 */
class MitraDropshipService
{
    /** Mitra aktif milik customer ini, atau null bila customer bukan mitra. */
    public function untukCustomer(?int $customerId): ?MitraDropship
    {
        if (!$customerId) {
            return null;
        }

        return MitraDropship::where('customer_id', $customerId)->where('is_active', true)->first();
    }

    /** Harga beli yang berlaku pada tanggal itu, atau null bila belum diisi. */
    public function hargaBeli(MitraDropship $mitra, int $productId, $tanggal = null): ?float
    {
        $harga = MitraHarga::where('mitra_dropship_id', $mitra->id)
            ->where('product_id', $productId)
            ->whereDate('berlaku_mulai', '<=', Carbon::parse($tanggal ?? now())->toDateString())
            ->orderByDesc('berlaku_mulai')
            ->value('harga');

        return $harga === null ? null : (float) $harga;
    }

    /**
     * Harga beli yang berlaku per produk pada tanggal itu.
     *
     * @return array<int,array{harga:float,berlaku_mulai:string}>
     */
    public function hargaBerlaku(MitraDropship $mitra, $tanggal = null): array
    {
        $tgl = Carbon::parse($tanggal ?? now())->toDateString();

        return MitraHarga::where('mitra_dropship_id', $mitra->id)
            ->whereDate('berlaku_mulai', '<=', $tgl)
            ->orderBy('berlaku_mulai')
            ->get(['product_id', 'harga', 'berlaku_mulai'])
            // urut naik → baris terakhir per produk = yang berlaku
            ->mapWithKeys(fn ($r) => [(int) $r->product_id => [
                'harga'         => (float) $r->harga,
                'berlaku_mulai' => $r->berlaku_mulai->toDateString(),
            ]])
            ->all();
    }

    /**
     * Simpan harga beli baru. Hanya produk yang harganya BERUBAH yang dicatat; harga dengan
     * tanggal berlaku yang sama ditimpa (salah ketik di hari yang sama tak perlu jadi riwayat).
     *
     * @param array<int,float> $harga product_id => harga
     * @return int jumlah produk yang berubah
     */
    public function simpanHarga(MitraDropship $mitra, array $harga, string $berlakuMulai, ?int $userId = null): int
    {
        $berlakuMulai = Carbon::parse($berlakuMulai)->toDateString();
        $sekarang = $this->hargaBerlaku($mitra, $berlakuMulai);
        $berubah = 0;

        DB::transaction(function () use ($mitra, $harga, $berlakuMulai, $sekarang, $userId, &$berubah) {
            foreach ($harga as $productId => $nilai) {
                $nilai = round((float) $nilai, 2);
                if ($nilai <= 0) {
                    continue;
                }
                $lama = $sekarang[(int) $productId]['harga'] ?? null;
                if ($lama !== null && abs($lama - $nilai) < 0.005) {
                    continue;
                }
                MitraHarga::updateOrCreate(
                    ['mitra_dropship_id' => $mitra->id, 'product_id' => (int) $productId, 'berlaku_mulai' => $berlakuMulai],
                    ['harga' => $nilai, 'created_by' => $userId],
                );
                $berubah++;
            }
        });

        return $berubah;
    }

    /**
     * Isi baris SO yang harganya masih 0 (harga beli belum ada saat pesanan masuk) dengan harga
     * beli yang kini berlaku, lalu hitung ulang total SO. Dipanggil sebelum faktur terbit.
     *
     * @return array<int,string> deskripsi baris yang harganya MASIH kosong
     */
    public function lengkapiHargaSo(SalesOrder $so, MitraDropship $mitra): array
    {
        $so->loadMissing('items.product');
        $kosong = [];
        $diubah = false;

        foreach ($so->items as $item) {
            if ((float) $item->unit_price > 0) {
                continue;
            }
            $harga = $this->hargaBeli($mitra, (int) $item->product_id, $so->order_date);
            if ($harga === null || $harga <= 0) {
                $kosong[] = ($item->product?->sku ? $item->product->sku . ' — ' : '') . ($item->description ?: $item->product?->name);
                continue;
            }
            $total = round($harga * (float) $item->qty, 2);
            $item->forceFill([
                'unit_price'     => $harga,
                'net_unit_price' => $harga,
                'line_subtotal'  => $total,
                'line_total'     => $total,
            ])->save();
            $diubah = true;
        }

        if ($diubah) {
            $subtotal = round((float) $so->items()->sum('line_total'), 2);
            $so->forceFill([
                'subtotal'    => $subtotal,
                'grand_total' => round($subtotal + (float) $so->shipping_cost + (float) $so->additional_fee, 2),
            ])->save();
            $so->unsetRelation('items');
        }

        return $kosong;
    }

    /**
     * Pengganti pemicu produksi preorder. Pesanan marketplace biasa memicu OP preorder lewat
     * posting DP (SalesAdvanceObserver); pesanan mitra tak punya DP — piutangnya baru lahir
     * saat faktur — jadi produksinya dipicu langsung saat pesanan dibayar di toko partner.
     */
    public function picuProduksi(SalesOrder $so): void
    {
        try {
            $so->loadMissing(['items.product', 'customer']);
            app(PreorderAutoProductionService::class)->runForSalesOrder($so);
        } catch (\Throwable $e) {
            Log::error('Produksi preorder pesanan mitra gagal', ['sales_order_id' => $so->id, 'error' => $e->getMessage()]);
        }
    }

    /** Pesanan Jubelio mitra yang barangnya sudah keluar tapi belum difakturkan. */
    public function belumDitagih(MitraDropship $mitra): Collection
    {
        return JubelioOrderLink::query()
            ->whereNotNull('sales_order_id')
            ->where('sj_created', true)
            ->where('invoice_posted', false)
            ->whereIn('sales_order_id', SalesOrder::where('customer_id', $mitra->customer_id)
                ->where('status', '!=', SalesOrderStatus::VOID->value)->select('id'))
            ->with('salesOrder:id,order_number,order_date,grand_total,customer_po_number')
            ->orderBy('id')
            ->get();
    }

    /**
     * Angka pemantauan satu mitra.
     *
     * @return array{berjalan_jumlah:int,berjalan_nilai:float,piutang:float,omzet_bulan_ini:float,sisa_kredit:?float}
     */
    public function ringkasan(MitraDropship $mitra): array
    {
        // Pesanan aktif yang belum berfaktur = nilai yang sedang "dipinjam" partner.
        $berjalan = SalesOrder::where('customer_id', $mitra->customer_id)
            ->where('status', SalesOrderStatus::CONFIRMED->value)
            ->whereNotExists(fn ($q) => $q->from('sales_invoices')
                ->whereColumn('sales_invoices.sales_order_id', 'sales_orders.id')
                ->where('sales_invoices.status', '!=', 'void'))
            ->selectRaw('COUNT(*) n, COALESCE(SUM(grand_total),0) nilai')
            ->first();

        $piutang = (float) $this->fakturTerbuka($mitra)->get()->sum(fn ($i) => max(0, $i->remaining_amount));

        $omzet = (float) SalesInvoice::where('customer_id', $mitra->customer_id)
            ->where('status', 'posted')
            ->whereBetween('invoice_date', [now()->startOfMonth()->toDateString(), now()->endOfMonth()->toDateString()])
            ->sum('grand_total');

        $nilaiBerjalan = (float) ($berjalan->nilai ?? 0);
        $batas = (float) $mitra->batas_kredit;

        return [
            'berjalan_jumlah' => (int) ($berjalan->n ?? 0),
            'berjalan_nilai'  => $nilaiBerjalan,
            'piutang'         => $piutang,
            'omzet_bulan_ini' => $omzet,
            'sisa_kredit'     => $batas > 0 ? $batas - $nilaiBerjalan - $piutang : null,
        ];
    }

    /** Faktur posted mitra yang masih bersisa tagihan. */
    public function fakturTerbuka(MitraDropship $mitra)
    {
        return SalesInvoice::where('customer_id', $mitra->customer_id)
            ->where('status', 'posted')
            ->whereRaw('grand_total - COALESCE(advance_applied,0) - COALESCE(paid_amount,0) - COALESCE(returned_amount,0) > 0.5')
            ->orderBy('invoice_date');
    }

    // ───────────────────────── Aplikasi Mitra (/mitra) ─────────────────────────
    // Semua yang dibaca partner WAJIB lewat sini & dibatasi customer mitranya. Jangan pernah
    // menampilkan HPP/cost_price, harga beli mitra lain, atau data pelanggan Noud.

    public const FILTER_PESANAN = [
        'proses'  => 'Diproses',
        'kirim'   => 'Dikirim',
        'selesai' => 'Selesai',
        'batal'   => 'Batal/Retur',
    ];

    /**
     * Status pesanan dari sudut pandang partner.
     *
     * @return array{0:string,1:string} [label, warna tailwind]
     */
    public function statusPesanan(SalesOrder $so, ?JubelioOrderLink $link, bool $berfaktur): array
    {
        $st = $link?->last_status;

        return match (true) {
            $so->status === SalesOrderStatus::VOID->value || $st === 'canceled' => ['Batal', 'bg-slate-200 text-slate-600'],
            $st === 'returned'                                                  => ['Retur', 'bg-red-100 text-red-700'],
            $berfaktur                                                          => ['Selesai · ditagih', 'bg-emerald-100 text-emerald-700'],
            $st === 'completed'                                                 => ['Selesai', 'bg-emerald-100 text-emerald-700'],
            $st === 'shipped'                                                   => ['Dikirim', 'bg-sky-100 text-sky-700'],
            $st === 'processed' || (bool) $link?->sj_created                    => ['Dikemas', 'bg-indigo-100 text-indigo-700'],
            $st === 'pending'                                                   => ['Menunggu bayar', 'bg-amber-100 text-amber-700'],
            default                                                             => ['Diproduksi', 'bg-violet-100 text-violet-700'],
        };
    }

    /** Pesanan toko mitra (SO + link Jubelio), terbaru dulu, opsional disaring kelompok status. */
    public function pesanan(MitraDropship $mitra, ?string $filter = null)
    {
        $links = fn () => JubelioOrderLink::query()->select('sales_order_id')->whereNotNull('sales_order_id');

        $q = SalesOrder::query()
            ->where('customer_id', $mitra->customer_id)
            ->with(['items:id,sales_order_id,product_id,description,qty,unit_price,line_total', 'items.product:id,sku,name'])
            ->select(['id', 'order_number', 'customer_po_number', 'order_date', 'status', 'grand_total']);

        match ($filter) {
            'batal' => $q->where(fn ($w) => $w->where('status', SalesOrderStatus::VOID->value)
                ->orWhereIn('id', $links()->whereIn('last_status', ['canceled', 'returned']))),
            'selesai' => $q->where('status', '!=', SalesOrderStatus::VOID->value)
                ->whereIn('id', $links()->where('last_status', 'completed')),
            'kirim' => $q->where('status', '!=', SalesOrderStatus::VOID->value)
                ->whereIn('id', $links()->where('last_status', 'shipped')),
            'proses' => $q->where('status', '!=', SalesOrderStatus::VOID->value)
                ->whereNotIn('id', $links()->whereIn('last_status', ['shipped', 'completed', 'canceled', 'returned'])),
            default => null,
        };

        return $q->orderByDesc('order_date')->orderByDesc('id');
    }

    /**
     * Pelengkap tampilan daftar pesanan: link Jubelio & penanda berfaktur per SO.
     *
     * @return array{links:\Illuminate\Support\Collection, berfaktur:array<int,bool>}
     */
    public function pelengkapPesanan(iterable $orders): array
    {
        $ids = collect($orders)->pluck('id')->all();

        return [
            'links'     => JubelioOrderLink::whereIn('sales_order_id', $ids)->get()->keyBy('sales_order_id'),
            'berfaktur' => SalesInvoice::whereIn('sales_order_id', $ids)->where('status', '!=', 'void')
                ->pluck('sales_order_id')->flip()->map(fn () => true)->all(),
        ];
    }

    /**
     * Katalog untuk partner: produk yang sudah punya harga beli + harga acuan Noud + estimasi
     * untung bila dijual di harga acuan (setelah taksiran potongan marketplace).
     */
    public function katalog(MitraDropship $mitra, ?string $cari = null): Collection
    {
        $berlaku = $this->hargaBerlaku($mitra);
        if (!$berlaku) {
            return collect();
        }
        $fee = (float) $mitra->estimasi_fee_persen / 100;

        return \App\Core\Inventory\Product::query()
            ->whereIn('id', array_keys($berlaku))
            ->where('is_active', true)
            ->when($cari, fn ($q) => $q->where(fn ($w) => $w->where('sku', 'like', "%$cari%")->orWhere('name', 'like', "%$cari%")))
            ->orderBy('name')
            ->get(['id', 'sku', 'name', 'base_price'])
            ->map(function ($p) use ($berlaku, $fee) {
                $beli = $berlaku[$p->id]['harga'];
                $acuan = (float) $p->base_price;
                $untung = $acuan > 0 ? round($acuan * (1 - $fee) - $beli) : null;

                return [
                    'sku'     => $p->sku,
                    'nama'    => $p->name,
                    'beli'    => $beli,
                    'acuan'   => $acuan > 0 ? $acuan : null,
                    'untung'  => $untung,
                    'margin'  => $untung !== null && $acuan > 0 ? round($untung / $acuan * 100) : null,
                ];
            });
    }

    /**
     * Laporan per bulan dari sisi partner: omzet tokonya (harga jual), harga beli ke Noud,
     * taksiran potongan marketplace, dan estimasi untung. Pesanan batal tidak dihitung.
     *
     * @return array<int,array{bulan:string,pesanan:int,jual:float,beli:float,fee:float,untung:float}>
     */
    public function laporanBulanan(MitraDropship $mitra, int $bulan = 6): array
    {
        $dari = now()->subMonths($bulan - 1)->startOfMonth()->toDateString();
        $fee = (float) $mitra->estimasi_fee_persen / 100;

        return DB::table('sales_orders as so')
            ->leftJoin('jubelio_order_links as l', 'l.sales_order_id', '=', 'so.id')
            ->where('so.customer_id', $mitra->customer_id)
            ->where('so.status', '!=', SalesOrderStatus::VOID->value)
            ->where(fn ($q) => $q->whereNull('l.last_status')->orWhere('l.last_status', '!=', 'canceled'))
            ->whereDate('so.order_date', '>=', $dari)
            ->selectRaw("DATE_FORMAT(so.order_date, '%Y-%m') bulan, COUNT(*) pesanan, COALESCE(SUM(l.mitra_nilai_jual),0) jual, COALESCE(SUM(so.grand_total),0) beli")
            ->groupBy('bulan')
            ->orderByDesc('bulan')
            ->get()
            ->map(function ($r) use ($fee) {
                $jual = (float) $r->jual;
                $beli = (float) $r->beli;
                $potongan = round($jual * $fee);

                return [
                    'bulan'   => $r->bulan,
                    'pesanan' => (int) $r->pesanan,
                    'jual'    => $jual,
                    'beli'    => $beli,
                    'fee'     => $potongan,
                    'untung'  => round($jual - $potongan - $beli),
                ];
            })
            ->all();
    }

    /**
     * Produk terlaris toko mitra dalam N hari terakhir (pesanan tak batal).
     *
     * @return array<int,array{sku:string,nama:string,qty:float,beli:float}>
     */
    public function produkTerlaris(MitraDropship $mitra, int $hari = 30, int $batas = 10): array
    {
        return DB::table('sales_order_items as i')
            ->join('sales_orders as so', 'so.id', '=', 'i.sales_order_id')
            ->join('products as p', 'p.id', '=', 'i.product_id')
            ->leftJoin('jubelio_order_links as l', 'l.sales_order_id', '=', 'so.id')
            ->where('so.customer_id', $mitra->customer_id)
            ->where('so.status', '!=', SalesOrderStatus::VOID->value)
            ->where(fn ($q) => $q->whereNull('l.last_status')->orWhere('l.last_status', '!=', 'canceled'))
            ->whereDate('so.order_date', '>=', now()->subDays($hari - 1)->toDateString())
            ->groupBy('p.id', 'p.sku', 'p.name')
            ->selectRaw('p.sku, p.name nama, SUM(i.qty) qty, SUM(i.line_total) beli')
            ->orderByDesc('qty')
            ->limit($batas)
            ->get()
            ->map(fn ($r) => ['sku' => $r->sku, 'nama' => $r->nama, 'qty' => (float) $r->qty, 'beli' => (float) $r->beli])
            ->all();
    }

    /** Pesanan selesai yang belum berfaktur — akan ditagih (biasanya karena harga beli kosong). */
    public function akanDitagih(MitraDropship $mitra): Collection
    {
        return $this->belumDitagih($mitra)->where('last_status', 'completed')->values();
    }

    /**
     * Omzet (faktur posted) per bulan, terbaru dulu.
     *
     * @return array<int,array{bulan:string,faktur:int,omzet:float}>
     */
    public function omzetBulanan(MitraDropship $mitra, int $bulan = 6): array
    {
        $dari = now()->subMonths($bulan - 1)->startOfMonth()->toDateString();

        return SalesInvoice::where('customer_id', $mitra->customer_id)
            ->where('status', 'posted')
            ->whereDate('invoice_date', '>=', $dari)
            ->selectRaw("DATE_FORMAT(invoice_date, '%Y-%m') bulan, COUNT(*) faktur, SUM(grand_total) omzet")
            ->groupBy('bulan')
            ->orderByDesc('bulan')
            ->get()
            ->map(fn ($r) => ['bulan' => $r->bulan, 'faktur' => (int) $r->faktur, 'omzet' => (float) $r->omzet])
            ->all();
    }
}
