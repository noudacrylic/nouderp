<?php

namespace App\Modules\Sales\Services;

use App\Enums\SalesOrderStatus;
use App\Models\SalesInvoice;
use App\Modules\Marketplace\Jubelio\Models\JubelioOrderLink;
use App\Modules\Production\Services\PreorderAutoProductionService;
use App\Modules\Sales\Models\MitraDropship;
use App\Modules\Sales\Models\MitraHarga;
use App\Modules\Sales\Models\MitraSetoran;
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
    /** Kanal harga (product_channel_prices.channel) tempat harga dropship standar disimpan. */
    public const KANAL_STANDAR = 'dropship';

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

        if ($harga !== null) {
            return (float) $harga;
        }

        // Tanpa harga khusus partner → harga dropship STANDAR (Analisa ▸ Harga ▸ Dropship).
        return $this->hargaStandar([$productId])[$productId] ?? null;
    }

    /**
     * Harga dropship standar untuk semua partner — diatur di Analisa ▸ Harga Produk ▸ Dropship,
     * disimpan sebagai harga kanal `dropship`. Tanpa riwayat: harga yang sudah masuk ke SO tak
     * ikut berubah, jadi yang berubah hanya pesanan berikutnya.
     *
     * @param array<int,int>|null $productIds null = semua
     * @return array<int,float>
     */
    public function hargaStandar(?array $productIds = null): array
    {
        return \App\Modules\Analysis\Models\ProductChannelPrice::query()
            ->where('channel', self::KANAL_STANDAR)
            ->where('price', '>', 0)
            ->when($productIds !== null, fn ($q) => $q->whereIn('product_id', $productIds))
            ->pluck('price', 'product_id')
            ->map(fn ($v) => (float) $v)
            ->all();
    }

    /**
     * Harga beli yang berlaku untuk partner ini per produk: harga khusus partner bila ada,
     * selain itu harga standar. Produk tanpa keduanya tidak ditawarkan ke partner.
     *
     * @return array<int,array{harga:float,sumber:string,berlaku_mulai:?string}>
     */
    public function hargaEfektif(MitraDropship $mitra): array
    {
        $hasil = [];
        foreach ($this->hargaStandar() as $pid => $harga) {
            $hasil[$pid] = ['harga' => $harga, 'sumber' => 'standar', 'berlaku_mulai' => null];
        }
        foreach ($this->hargaBerlaku($mitra) as $pid => $h) {
            $hasil[$pid] = ['harga' => $h['harga'], 'sumber' => 'khusus', 'berlaku_mulai' => $h['berlaku_mulai']];
        }

        return $hasil;
    }

    /**
     * Saran harga jual partner di Shopee: yang diisi di Analisa ▸ Harga ▸ Dropship; bila kosong
     * ikut harga produk itu di toko Shopee Noud (harga kanal Shopee, atau harga dasar). Hanya
     * saran — partner bebas menentukan harga tokonya.
     *
     * @param array<int,int> $productIds
     * @return array<int,float>
     */
    public function saranHargaShopee(array $productIds): array
    {
        if (!$productIds) {
            return [];
        }
        $kanal = \App\Modules\Analysis\Models\ProductChannelPrice::query()
            ->where('channel', 'shopee')->where('price', '>', 0)
            ->whereIn('product_id', $productIds)
            ->pluck('price', 'product_id');
        $saran = \App\Modules\Analysis\Models\ProductChannelPrice::query()
            ->where('channel', self::KANAL_STANDAR)->where('saran_jual', '>', 0)
            ->whereIn('product_id', $productIds)
            ->pluck('saran_jual', 'product_id');
        $master = DB::table('product_prices')->where('channel', 'default')
            ->whereIn('product_id', $productIds)->orderBy('id')
            ->get(['product_id', 'price'])->groupBy('product_id')
            ->map(fn ($r) => (float) $r->first()->price);
        $dasar = DB::table('products')->whereIn('id', $productIds)->pluck('base_price', 'id');

        $hasil = [];
        foreach ($productIds as $pid) {
            // Tanpa harga kanal Shopee: harga dasar kini harga pembeli langsung (lebih murah
            // dari Shopee), jadi sarannya dihitung dengan rumus harga Shopee, bukan disalin.
            $dasarProduk = (float) ($master[$pid] ?? 0) ?: (float) ($dasar[$pid] ?? 0);
            $harga = (float) ($saran[$pid] ?? 0) ?: ((float) ($kanal[$pid] ?? 0)
                ?: (float) (\App\Modules\Analysis\Support\HargaKanal::shopeeDariDasar($dasarProduk) ?? 0));
            if ($harga > 0) {
                $hasil[(int) $pid] = $harga;
            }
        }

        return $hasil;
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
        $standar = $this->hargaStandar(array_map('intval', array_keys($harga)));
        $berubah = 0;

        DB::transaction(function () use ($mitra, $harga, $berlakuMulai, $sekarang, $standar, $userId, &$berubah) {
            foreach ($harga as $productId => $nilai) {
                $nilai = round((float) $nilai, 2);
                if ($nilai <= 0) {
                    continue;
                }
                // Tanpa harga khusus, harga yang berlaku = standar. Mengetik angka yang sama
                // dengan standar tak perlu jadi harga khusus — nanti malah tak ikut saat
                // harga standar diubah.
                $lama = $sekarang[(int) $productId]['harga'] ?? ($standar[(int) $productId] ?? null);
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
            ->whereNull('mitra_penyelesaian')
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
            // Sama dengan dasar penahanan pesanan (paparan): tagihan + barang terkirim belum
            // ditagih. Pesanan yang belum diproses belum memakai kredit.
            'sisa_kredit'     => $batas > 0 ? round($batas - $this->paparan($mitra, true), 2) : null,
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

    // ───────────────────────── Batas kredit ─────────────────────────

    /** @var array<int,float> paparan per mitra, cache per request (singleton) — hanya untuk tampilan */
    private array $paparanCache = [];

    /** @var array<int,?MitraDropship> */
    private array $mitraCache = [];

    /**
     * Uang Noud yang sedang "dipegang" partner: tagihan belum disetor + barang yang sudah
     * keluar tapi belum ditagih. Pesanan yang belum diproses TIDAK dihitung — ia baru
     * menambah paparan saat diproses, dan di situlah batas kreditnya dijaga.
     */
    public function paparan(MitraDropship $mitra, bool $segar = false): float
    {
        if (!$segar && isset($this->paparanCache[$mitra->id])) {
            return $this->paparanCache[$mitra->id];
        }

        $piutang = (float) $this->fakturTerbuka($mitra)->get()->sum(fn ($i) => max(0, $i->remaining_amount));
        $terkirim = (float) SalesOrder::whereIn('id', $this->belumDitagih($mitra)->pluck('sales_order_id'))->sum('grand_total');

        return $this->paparanCache[$mitra->id] = round($piutang + $terkirim, 2);
    }

    /**
     * Alasan pesanan mitra ini DITAHAN (belum boleh diproses), atau null bila boleh.
     * Ditahan bila memproses pesanan ini membuat paparan melewati batas kredit.
     * `$segar` = hitung ulang dari DB (wajib di penjaga server; proses massal menambah
     * paparan pesanan demi pesanan).
     */
    public function alasanTahan(MitraDropship $mitra, SalesOrder $so, bool $segar = false): ?string
    {
        $batas = (float) $mitra->batas_kredit;
        if ($batas <= 0 || $so->status === SalesOrderStatus::VOID->value) {
            return null;
        }
        $sudahKeluar = JubelioOrderLink::where('sales_order_id', $so->id)->where('sj_created', true)->exists();
        if ($sudahKeluar) {
            return null;
        }

        $paparan = $this->paparan($mitra, $segar);
        if ($paparan + (float) $so->grand_total <= $batas + 0.5) {
            return null;
        }

        return 'Ditahan — batas kredit ' . $mitra->nama_toko . ' terlampaui (tagihan + barang terkirim Rp '
            . number_format($paparan, 0, ',', '.') . ' dari batas Rp ' . number_format($batas, 0, ',', '.')
            . '). Proses setelah partner menyetor.';
    }

    /**
     * Penanda kartu Pemrosesan untuk pesanan mitra: nama toko (supaya packing tak memasukkan
     * brosur/kartu Noud) dan alasan tahan bila ada. Null bila bukan pesanan mitra.
     *
     * @return array{toko:string,tahan:?string}|null
     */
    public function infoKartu(?int $customerId, ?int $soId): ?array
    {
        if (!$customerId) {
            return null;
        }
        if (!array_key_exists($customerId, $this->mitraCache)) {
            $this->mitraCache[$customerId] = $this->untukCustomer($customerId);
        }
        $mitra = $this->mitraCache[$customerId];
        if (!$mitra) {
            return null;
        }
        $so = $soId ? SalesOrder::find($soId) : null;

        return ['toko' => $mitra->nama_toko, 'tahan' => $so ? $this->alasanTahan($mitra, $so) : null];
    }

    // ───────────────────────── Setoran ─────────────────────────

    /** Partner mengunggah bukti setor dari /mitra. */
    public function simpanSetoran(MitraDropship $mitra, array $data, \Illuminate\Http\UploadedFile $bukti, ?int $userId): MitraSetoran
    {
        $path = $bukti->store('mitra-setoran/' . $mitra->id, 'local');

        return MitraSetoran::create([
            'mitra_dropship_id' => $mitra->id,
            'tanggal'           => $data['tanggal'],
            'jumlah'            => $data['jumlah'],
            'bukti_path'        => $path,
            'catatan_mitra'     => $data['catatan'] ?? null,
            'status'            => 'menunggu',
            'diunggah_oleh'     => $userId,
        ]);
    }

    /**
     * Terima setoran. Urutan pemakaian uangnya:
     *  1. faktur dropship, TERTUA dulu → pembayaran pelanggan, satu per faktur (mesin pembayaran
     *     menolak multi-faktur yang tak lunas penuh);
     *  2. bagian disisihkan yang belum disetor → cicilan pinjaman iklan (Cr 1151) sampai lunas,
     *     selebihnya tabungan modal partner (Cr 2131). Bukan omzet, jadi tidak lewat faktur;
     *  3. sisanya lagi menjadi saldo pelanggan (kelebihan bayar) di pembayaran faktur terakhir,
     *     otomatis terpakai untuk faktur berikutnya.
     */
    public function terimaSetoran(MitraSetoran $setoran, int $cashAccountId, ?int $userId): MitraSetoran
    {
        return DB::transaction(function () use ($setoran, $cashAccountId, $userId) {
            $setoran = MitraSetoran::lockForUpdate()->findOrFail($setoran->id);
            if ($setoran->status !== 'menunggu') {
                throw new \DomainException('Setoran ini sudah ' . $setoran->status . '.');
            }
            $mitra = $setoran->mitra;
            $faktur = $this->fakturTerbuka($mitra)->orderBy('id')->get();
            $jumlah = round((float) $setoran->jumlah, 2);
            $totalFaktur = round((float) $faktur->sum(fn ($i) => max(0, $i->remaining_amount)), 2);
            $sisih = round(min($this->posisiModal($mitra)['belum_disetor'], max(0, $jumlah - $totalFaktur)), 2);
            $untukFaktur = round($jumlah - $sisih, 2);

            if ($untukFaktur > 0.004 && $faktur->isEmpty()) {
                throw new \DomainException($sisih > 0
                    ? 'Setoran melebihi bagian disisihkan yang belum disetor (Rp ' . number_format($sisih, 0, ',', '.') . ') dan tidak ada faktur terbuka untuk sisanya. Tolak setoran ini atau tunggu fakturnya terbit.'
                    : 'Tidak ada faktur terbuka maupun bagian disisihkan yang belum disetor. Tolak setoran ini atau tunggu fakturnya terbit.');
            }

            $paymentSvc = app(CustomerPaymentService::class);
            $sisa = $untukFaktur;
            $paymentIds = [];

            foreach ($faktur as $i => $inv) {
                if ($sisa <= 0.004) {
                    break;
                }
                $terakhir = $i === $faktur->count() - 1;
                $bayar = $terakhir ? $sisa : min($sisa, round(max(0, $inv->remaining_amount), 2));
                if ($bayar <= 0.004) {
                    continue;
                }
                $payment = $paymentSvc->create([
                    'customer_id'     => $mitra->customer_id,
                    'date'            => $setoran->tanggal->toDateString(),
                    'cash_account_id' => $cashAccountId,
                    'amount'          => $bayar,
                    'payment_type'    => 'invoice',
                    'notes'           => 'Setoran mitra ' . $mitra->nama_toko . ' #' . $setoran->id,
                ]);
                $paymentSvc->post($payment->id, null, [$inv->id], [], false);
                $paymentIds[] = $payment->id;
                $sisa = round($sisa - $bayar, 2);
            }

            if ($sisih > 0.004) {
                $this->bukukanDisisihkan($setoran, $sisih, $cashAccountId, $userId);
            }

            $setoran->update([
                'status'            => 'diterima',
                'cash_account_id'   => $cashAccountId,
                'payment_ids'       => $paymentIds,
                'diverifikasi_oleh' => $userId,
                'diverifikasi_at'   => now(),
            ]);
            unset($this->paparanCache[$mitra->id]);

            return $setoran;
        });
    }

    // ───────────────────────── Pinjaman iklan & tabungan modal (Pasal 2A) ─────────────────────────
    // Rupiah yang disisihkan per barang (Lampiran C) ditagih bersama faktur dropship tetapi
    // TIDAK masuk faktur: uang itu milik partner — melunasi pinjaman iklan dulu, lalu menjadi
    // tabungan modal usaha partner. Masuk faktur = terhitung omzet Noud (PPh final), keliru.

    /**
     * Rupiah disisihkan per barang yang diisi di Analisa ▸ Harga ▸ Dropship.
     *
     * @param array<int,int>|null $productIds null = semua
     * @return array<int,float>
     */
    public function disisihkanStandar(?array $productIds = null): array
    {
        return \App\Modules\Analysis\Models\ProductChannelPrice::query()
            ->where('channel', self::KANAL_STANDAR)
            ->where('disisihkan', '>', 0)
            ->when($productIds !== null, fn ($q) => $q->whereIn('product_id', $productIds))
            ->pluck('disisihkan', 'product_id')
            ->map(fn ($v) => (float) $v)
            ->all();
    }

    /** Total disisihkan untuk barang-barang di faktur dropship ini (qty yang benar-benar ditagih). */
    public function hitungDisisihkan(SalesInvoice $invoice): float
    {
        $items = $invoice->items()->whereNotNull('product_id')->get(['product_id', 'qty']);
        $tarif = $this->disisihkanStandar($items->pluck('product_id')->map(fn ($v) => (int) $v)->unique()->all());

        return round($items->sum(fn ($it) => (float) $it->qty * ($tarif[(int) $it->product_id] ?? 0)), 2);
    }

    /**
     * Bagian disisihkan yang menjadi kewajiban partner: hanya pesanan yang SELESAI dan sudah
     * berfaktur. Pesanan retur/batal setelah kirim (diputuskan di halaman mitra) tak dihitung —
     * partner tak mendapat untung dari pesanan itu.
     */
    public function kewajibanDisisihkan(MitraDropship $mitra): float
    {
        return round((float) JubelioOrderLink::query()
            ->where('invoice_posted', true)
            ->where('last_status', 'completed')
            ->whereNull('mitra_penyelesaian')
            ->whereIn('sales_order_id', SalesOrder::where('customer_id', $mitra->customer_id)
                ->where('status', '!=', SalesOrderStatus::VOID->value)->select('id'))
            ->sum('mitra_disisihkan'), 2);
    }

    /**
     * @return array{dicairkan:float,dicicil:float,sisa_pinjaman:float,tabungan:float,kewajiban:float,disetor:float,belum_disetor:float}
     */
    public function posisiModal(MitraDropship $mitra): array
    {
        $per = \App\Modules\Sales\Models\MitraModalMutasi::where('mitra_dropship_id', $mitra->id)
            ->selectRaw('jenis, SUM(jumlah) total')->groupBy('jenis')->pluck('total', 'jenis')
            ->map(fn ($v) => (float) $v);
        $dicairkan = round($per['pencairan'] ?? 0, 2);
        $dicicil = round($per['cicilan'] ?? 0, 2);
        $tabungan = round($per['tabungan'] ?? 0, 2);
        $kewajiban = $this->kewajibanDisisihkan($mitra);
        $disetor = round($dicicil + $tabungan, 2);

        return [
            'dicairkan'     => $dicairkan,
            'dicicil'       => $dicicil,
            'sisa_pinjaman' => round(max(0, $dicairkan - $dicicil), 2),
            'tabungan'      => $tabungan,
            'kewajiban'     => $kewajiban,
            'disetor'       => $disetor,
            'belum_disetor' => round(max(0, $kewajiban - $disetor), 2),
        ];
    }

    /** Noud mencairkan pinjaman iklan ke partner (mis. membayar isi saldo iklan toko partner). */
    public function cairkanPinjaman(MitraDropship $mitra, array $data, ?\Illuminate\Http\UploadedFile $bukti, ?int $userId): \App\Modules\Sales\Models\MitraModalMutasi
    {
        $jumlah = round((float) $data['jumlah'], 2);
        if ($jumlah <= 0) {
            throw new \DomainException('Jumlah pinjaman belum diisi.');
        }
        $batas = (float) $mitra->batas_pinjaman;
        $sudah = $this->posisiModal($mitra)['dicairkan'];
        if ($batas > 0 && $sudah + $jumlah > $batas + 0.5) {
            throw new \DomainException('Melebihi batas pinjaman iklan Rp ' . number_format($batas, 0, ',', '.')
                . ' (sudah dicairkan Rp ' . number_format($sudah, 0, ',', '.') . ').');
        }
        $akunPinjaman = $this->akunWajib(\App\Modules\Sales\Models\MitraModalMutasi::AKUN_PINJAMAN);
        $path = $bukti?->store('mitra-setoran/' . $mitra->id . '/pinjaman', 'local');

        return DB::transaction(function () use ($mitra, $data, $jumlah, $akunPinjaman, $path, $userId) {
            $mutasi = \App\Modules\Sales\Models\MitraModalMutasi::create([
                'mitra_dropship_id' => $mitra->id,
                'tanggal'           => $data['tanggal'],
                'jenis'             => 'pencairan',
                'jumlah'            => $jumlah,
                'cash_account_id'   => (int) $data['cash_account_id'],
                'bukti_path'        => $path,
                'catatan'           => $data['catatan'] ?? null,
                'created_by'        => $userId,
            ]);
            $journal = app(\App\Core\Journal\JournalPostingService::class)->post(new \App\DTO\JournalEntryDTO(
                date: $mutasi->tanggal->toDateString(),
                reference_type: 'mitra_pinjaman',
                reference_id: $mutasi->id,
                description: 'Pinjaman iklan ' . $mitra->nama_toko . ($mutasi->catatan ? ' — ' . $mutasi->catatan : ''),
                lines: [
                    new \App\DTO\JournalLineDTO(account_id: $akunPinjaman, debit: $jumlah, credit: 0, description: 'Pinjaman iklan ' . $mitra->nama_toko),
                    new \App\DTO\JournalLineDTO(account_id: (int) $data['cash_account_id'], debit: 0, credit: $jumlah, description: 'Pinjaman iklan ' . $mitra->nama_toko),
                ],
            ));
            $mutasi->update(['journal_id' => $journal->id]);

            return $mutasi;
        });
    }

    /**
     * Bagian disisihkan dari satu setoran: lunasi pinjaman iklan dulu, sisanya tabungan modal.
     * Satu jurnal per setoran (Dr kas / Cr 1151 / Cr 2131). Dipanggil di dalam transaksi
     * terimaSetoran.
     */
    private function bukukanDisisihkan(MitraSetoran $setoran, float $sisih, int $cashAccountId, ?int $userId): void
    {
        $mitra = $setoran->mitra;
        $cicilan = round(min($sisih, $this->posisiModal($mitra)['sisa_pinjaman']), 2);
        $tabungan = round($sisih - $cicilan, 2);
        $tanggal = $setoran->tanggal->toDateString();
        $ket = 'Disisihkan ' . $mitra->nama_toko . ' (setoran #' . $setoran->id . ')';

        $lines = [new \App\DTO\JournalLineDTO(account_id: $cashAccountId, debit: $sisih, credit: 0, description: $ket)];
        if ($cicilan > 0) {
            $lines[] = new \App\DTO\JournalLineDTO(account_id: $this->akunWajib(\App\Modules\Sales\Models\MitraModalMutasi::AKUN_PINJAMAN), debit: 0, credit: $cicilan, description: 'Cicilan pinjaman iklan ' . $mitra->nama_toko);
        }
        if ($tabungan > 0) {
            $lines[] = new \App\DTO\JournalLineDTO(account_id: $this->akunWajib(\App\Modules\Sales\Models\MitraModalMutasi::AKUN_TABUNGAN), debit: 0, credit: $tabungan, description: 'Tabungan modal ' . $mitra->nama_toko);
        }
        $journal = app(\App\Core\Journal\JournalPostingService::class)->post(new \App\DTO\JournalEntryDTO(
            date: $tanggal,
            reference_type: 'mitra_setoran',
            reference_id: $setoran->id,
            description: $ket,
            lines: $lines,
        ));

        foreach (['cicilan' => $cicilan, 'tabungan' => $tabungan] as $jenis => $nilai) {
            if ($nilai > 0) {
                \App\Modules\Sales\Models\MitraModalMutasi::create([
                    'mitra_dropship_id' => $mitra->id,
                    'tanggal'           => $tanggal,
                    'jenis'             => $jenis,
                    'jumlah'            => $nilai,
                    'mitra_setoran_id'  => $setoran->id,
                    'cash_account_id'   => $cashAccountId,
                    'journal_id'        => $journal->id,
                    'created_by'        => $userId,
                ]);
            }
        }
    }

    private function akunWajib(string $kode): int
    {
        $id = \App\Core\Accounting\Account::where('code', $kode)->value('id');
        if (!$id) {
            throw new \DomainException("Akun $kode belum ada di bagan akun (jalankan migrasi).");
        }

        return (int) $id;
    }

    public function tolakSetoran(MitraSetoran $setoran, string $alasan, ?int $userId): MitraSetoran
    {
        if ($setoran->status !== 'menunggu') {
            throw new \DomainException('Setoran ini sudah ' . $setoran->status . '.');
        }
        $setoran->update([
            'status'            => 'ditolak',
            'alasan_tolak'      => $alasan,
            'diverifikasi_oleh' => $userId,
            'diverifikasi_at'   => now(),
        ]);

        return $setoran;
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
            // Penyelesaian admin & retur menang atas "Batal": pesanan batal SETELAH dikirim
            // diperlakukan sebagai retur (ditagih ke partner atau ditanggung Noud).
            in_array($link?->mitra_penyelesaian, ['noud_kembali', 'noud_hilang'], true) => ['Retur · tanggungan Noud', 'bg-slate-200 text-slate-600'],
            ($st === 'returned' || $st === 'canceled') && $berfaktur            => ['Retur · ditagih', 'bg-red-100 text-red-700'],
            $st === 'returned' || ($st === 'canceled' && $so->status !== SalesOrderStatus::VOID->value && $link?->sj_created)
                                                                                => ['Retur · menunggu keputusan', 'bg-amber-100 text-amber-700'],
            $so->status === SalesOrderStatus::VOID->value || $st === 'canceled' => ['Batal', 'bg-slate-200 text-slate-600'],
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
        $berlaku = $this->hargaEfektif($mitra);
        if (!$berlaku) {
            return collect();
        }
        $fee = (float) $mitra->estimasi_fee_persen / 100;
        $tetap = (float) $mitra->estimasi_fee_tetap;
        $saran = $this->saranHargaShopee(array_keys($berlaku));
        $sisih = $this->disisihkanStandar(array_keys($berlaku));

        return \App\Core\Inventory\Product::query()
            ->whereIn('id', array_keys($berlaku))
            ->where('is_active', true)
            ->when($cari, fn ($q) => $q->where(fn ($w) => $w->where('sku', 'like', "%$cari%")->orWhere('name', 'like', "%$cari%")))
            ->orderBy('name')
            ->get(['id', 'sku', 'name'])
            ->map(function ($p) use ($berlaku, $fee, $tetap, $saran, $sisih) {
                $beli = $berlaku[$p->id]['harga'];
                $jual = $saran[$p->id] ?? null;
                $potongan = $jual !== null ? round($jual * $fee + $tetap) : null;
                $untung = $jual !== null ? round($jual - $potongan - $beli) : null;

                return [
                    'sku'      => $p->sku,
                    'nama'     => $p->name,
                    'beli'     => $beli,
                    'acuan'    => $jual,
                    'potongan' => $potongan,
                    'untung'   => $untung,
                    'margin'   => $untung !== null && $jual > 0 ? round($untung / $jual * 100) : null,
                    'disisihkan' => $sisih[$p->id] ?? null,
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
        $tetap = (float) $mitra->estimasi_fee_tetap;

        return DB::table('sales_orders as so')
            ->leftJoin('jubelio_order_links as l', 'l.sales_order_id', '=', 'so.id')
            ->where('so.customer_id', $mitra->customer_id)
            ->where('so.status', '!=', SalesOrderStatus::VOID->value)
            ->where(fn ($q) => $q->whereNull('l.last_status')->orWhere('l.last_status', '!=', 'canceled'))
            ->whereDate('so.order_date', '>=', $dari)
            ->selectRaw("DATE_FORMAT(so.order_date, '%Y-%m') bulan, COUNT(*) pesanan, COALESCE(SUM(l.mitra_nilai_jual > 0),0) berjual, COALESCE(SUM(l.mitra_nilai_jual),0) jual, COALESCE(SUM(so.grand_total),0) beli")
            ->groupBy('bulan')
            ->orderByDesc('bulan')
            ->get()
            ->map(function ($r) use ($fee, $tetap) {
                $jual = (float) $r->jual;
                $beli = (float) $r->beli;
                // Biaya tetap kena per pesanan; pesanan tanpa nilai jual memang tak punya potongan.
                $potongan = round($jual * $fee + $tetap * (int) $r->berjual);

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
