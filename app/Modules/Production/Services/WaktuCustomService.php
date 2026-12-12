<?php

namespace App\Modules\Production\Services;

use App\Modules\Analysis\Models\CustomPriceCategory;
use App\Modules\Analysis\Services\CustomPriceService;
use App\Modules\Production\Models\ProductionOrder;
use App\Modules\Production\Models\ProductionOrderCustomSize;
use App\Modules\Sales\Models\SalesOrderCustomCalc;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Waktu standar produk custom bebas (CS1–CS6): dihitung dari ukuran, bukan per SKU.
 *
 * Pembuat OP mengisi jenis + ukuran; waktu rakitnya memakai rumus Harga Custom (satu rumus untuk
 * harga dan target, termasuk faktor rakit kategorinya). Masih PANTAUAN (owner 12 Des 2026): target
 * tampil di kartu Assembling untuk kategori `target_waktu_aktif`, tapi OP berisi CS tetap TIDAK
 * ikut nilai & bonus — PenilaianKinerjaService::hitungJatah() melewatinya.
 */
class WaktuCustomService
{
    private ?Collection $bahan = null;

    /** @var array<int, float> faktor rakit per kategori */
    private array $faktor = [];

    public function __construct(private CustomPriceService $harga, private WaktuStandarService $ws) {}

    /** Output utama OP yang berupa custom bebas. Relasi outputs.product termuat. */
    public function outputCustom(ProductionOrder $order): Collection
    {
        return $order->outputs->where('output_type', 'main')
            ->filter(fn ($o) => WaktuStandarService::skuCustomBebas($o->product?->sku))->values();
    }

    /**
     * Hitungan satu OP. Relasi: outputs.product, customSizes.category.
     * `lengkap` = semua CS sudah punya ukuran, jumlahnya cocok, dan semuanya terhitung rumus.
     *
     * @return array{baris: Collection, kurang: array, lengkap: bool, tanpa_rumus: bool, aktif: bool, rumus: float, target: float, kategori: Collection}
     */
    public function hitung(ProductionOrder $order): array
    {
        $baris  = $order->customSizes->map(fn ($u) => $this->hitungBaris($u))->values();
        $kurang = [];
        foreach ($this->outputCustom($order)->groupBy('product_id') as $pid => $outs) {
            $butuh = (float) $outs->sum('qty_planned');
            $isi   = (float) $order->customSizes->where('product_id', $pid)->sum('qty');
            if (abs($butuh - $isi) > 0.0001) {
                $kurang[] = ['product_id' => (int) $pid, 'sku' => $outs->first()->product->sku, 'butuh' => $butuh, 'isi' => $isi];
            }
        }

        $kategori = $order->customSizes->pluck('category')->filter()->unique('id')->values();

        return [
            'baris'       => $baris,
            'kurang'      => $kurang,
            'lengkap'     => $baris->isNotEmpty() && !$kurang && $baris->every(fn ($b) => $b['rumus'] > 0),
            'tanpa_rumus' => $baris->contains(fn ($b) => $b['model']->category_id === null),
            'aktif'       => $kategori->isNotEmpty() && $kategori->every(fn ($k) => $k->target_waktu_aktif),
            'rumus'       => (float) $baris->sum('rumus'),
            'target'      => (float) $baris->sum('target'),
            'kategori'    => $kategori,
        ];
    }

    /** Menit rumus (faktor 1) dan menit target (× faktor rakit kategori) untuk satu ukuran × qty. */
    private function hitungBaris(ProductionOrderCustomSize $u): array
    {
        $dasar = ['model' => $u, 'ukuran' => $u->label ?: ($u->category?->name ?? '—'), 'rumus' => 0.0, 'target' => 0.0, 'galat' => null];
        if (!$u->category) {
            return $dasar;
        }
        $geo = $this->geometri($u->category, $u->input ?? []);
        if (!$geo['ok']) {
            return ['galat' => implode(' ', $geo['errors'])] + $dasar;
        }
        $menit = $geo['asm_base_sec'] * $u->qty / 60;

        return [
            'ukuran' => $u->category->name . ' ' . $geo['description'],
            'rumus'  => $menit,
            'target' => $menit * $this->faktorRakit($u->category),
            'galat'  => $menit > 0 ? null : 'Rumus kategori ini tidak menghitung waktu Assembling.',
        ] + $dasar;
    }

    public function geometri(CustomPriceCategory $kategori, array $input): array
    {
        $this->bahan ??= $this->harga->materials();

        return $this->harga->geometry($kategori, $input, $this->bahan);
    }

    public function faktorRakit(CustomPriceCategory $kategori): float
    {
        return $this->faktor[$kategori->id] ??= (float) $this->harga->factors($kategori)['assembly']['effective'];
    }

    /**
     * Target kartu Assembling untuk OP custom; null bila ukurannya belum lengkap atau rumus
     * kategorinya belum dipercaya. Produk ready di OP yang sama ikut lewat waktu standarnya.
     *
     * @param  Collection  $standar  petaStandar() divisi itu
     * @return array{jatah: float, rincian: string}|null
     */
    public function targetOrder(ProductionOrder $order, int $departmentId, Collection $standar): ?array
    {
        if ($order->customSizes->isEmpty() || $this->outputCustom($order)->isEmpty()) {
            return null;
        }
        $h = $this->hitung($order);
        if (!$h['lengkap'] || !$h['aktif'] || $h['kategori']->contains(fn ($k) => (int) $k->assembly_department_id !== $departmentId)) {
            return null;
        }
        $ready = $this->menitReady($order, $standar);
        if ($ready === null) {
            return null;
        }

        return [
            'jatah'   => $h['target'] + $ready,
            'rincian' => $h['baris']->map(fn ($b) => self::angka($b['model']->qty) . ' × ' . $b['ukuran'])->implode(' + ')
                . ($ready > 0 ? ' + produk ready' : ''),
        ];
    }

    /** Menit produk non-CS di OP itu dari waktu standarnya; null bila ada yang belum bertarget. */
    private function menitReady(ProductionOrder $order, Collection $standar): ?float
    {
        $menit = 0.0;
        foreach ($order->outputs->where('output_type', 'main') as $o) {
            if (WaktuStandarService::skuCustomBebas($o->product?->sku)) continue;
            $qty = (float) ($o->qty_produced > 0 ? $o->qty_produced : $o->qty_planned);
            if ($qty <= 0) continue;
            $st = $standar->get((int) $o->product_id);
            if (!$st || WaktuStandarService::skuTanpaPenilaian($o->product?->sku)) return null;
            $menit += $qty * $st['menit'];
        }

        return $menit;
    }

    // ── Ukuran dari hitungan pesanan ─────────────────────────────────────────────

    /**
     * Salin ukuran dari hitungan pesanan ke OP, hanya untuk produk CS yang belum berukuran.
     * OP memegang SALINAN: hitungan pesanan yang diganti belakangan tidak menggeser target OP yang
     * sedang jalan — halaman OP menandainya dan menawarkan ambilUlang().
     */
    public function isiDariPesanan(ProductionOrder $order): void
    {
        $order->load(['outputs.product', 'customSizes']);
        $produk = $this->outputCustom($order)->pluck('product_id')->unique();
        // Output draft bisa berganti saat OP diedit; ukuran produk yang sudah tak ada dibuang.
        $order->customSizes()->whereNotIn('product_id', $produk->all() ?: [0])->delete();

        $kosong = $produk->diff($order->customSizes->pluck('product_id'));
        if ($order->sales_order_id && !$order->isRepairLike() && $kosong->isNotEmpty()) {
            $this->salin($order, $this->hitunganPesanan($order)->whereIn('product_id', $kosong->all()));
        }
        $order->unsetRelation('customSizes');
    }

    /** Semua OP hidup pesanan ini yang belum berukuran (dipanggil saat hitungan disimpan). */
    public function isiOpPesanan(int $salesOrderId): void
    {
        ProductionOrder::where('sales_order_id', $salesOrderId)->whereNotIn('status', ['cancelled', 'merged'])
            ->get()->each(fn ($o) => $this->isiDariPesanan($o));
    }

    /** Ganti ukuran OP dengan hitungan pesanan yang berlaku sekarang. */
    public function ambilUlang(ProductionOrder $order): void
    {
        $order->load(['outputs.product', 'customSizes']);
        $calcs = $this->hitunganPesanan($order);
        $order->customSizes()->whereIn('product_id', $calcs->pluck('product_id')->all() ?: [0])->delete();
        $this->salin($order, $calcs);
        $order->unsetRelation('customSizes');
    }

    /** SKU yang hitungan pesanannya beda dari yang dipakai OP ini (diganti / diisi manual). */
    public function bedaDenganPesanan(ProductionOrder $order): array
    {
        return $this->hitunganPesanan($order)->groupBy('product_id')
            ->filter(fn ($g, $pid) => $g->pluck('id')->sort()->values()->all()
                !== $order->customSizes->where('product_id', $pid)->pluck('calc_id')->unique()->sort()->values()->all())
            ->map(fn ($g) => $g->first()->product->sku)->values()->all();
    }

    private function hitunganPesanan(ProductionOrder $order): Collection
    {
        $produk = $this->outputCustom($order)->pluck('product_id')->unique()->all();
        if (!$order->sales_order_id || !$produk) {
            return collect();
        }

        return SalesOrderCustomCalc::with('product:id,sku')->where('sales_order_id', $order->sales_order_id)
            ->whereIn('product_id', $produk)->orderBy('id')->get();
    }

    private function salin(ProductionOrder $order, Collection $calcs): void
    {
        foreach ($calcs->groupBy('product_id') as $pid => $g) {
            $ukuran = $g->flatMap(fn ($c) => collect($c->ukuran)->map(fn ($u) => [
                'product_id' => (int) $pid, 'category_id' => $c->category_id, 'calc_id' => $c->id,
                'qty' => (float) $u['qty'], 'input' => $u['input'], 'created_by' => $c->created_by,
            ]));
            // Satu ukuran saja: jumlahnya ikut OP (pesanan bisa dipecah ke beberapa OP).
            if ($ukuran->count() === 1) {
                $ukuran = $ukuran->map(fn ($u) => ['qty' => (float) $this->outputCustom($order)->where('product_id', $pid)->sum('qty_planned')] + $u);
            }
            $ukuran->each(fn ($u) => $order->customSizes()->create($u));
        }
    }

    /**
     * Bahan belajar: OP custom yang langkah Assembling-nya selesai, rumus vs timer.
     *
     * @return array{kategori: Collection, tanpa_rumus: Collection, belum: Collection}
     *   belum = OP yang ukurannya belum diisi / jumlahnya belum cocok.
     */
    public function pelajari(int $departmentId, Carbon $sejak): array
    {
        $lama = $this->ws->pelaksanaLama($departmentId)->all();

        $orders = ProductionOrder::query()
            ->whereNotIn('type', WaktuStandarService::TIPE_DIKECUALIKAN)
            ->whereHas('steps', fn ($q) => $q->where('department_id', $departmentId)->where('is_qc', false)
                ->where('status', 'completed')->where('completed_at', '>=', $sejak))
            ->whereHas('outputs', fn ($q) => $q->where('output_type', 'main')
                ->whereHas('product', fn ($p) => $p->where('sku', 'like', 'CS%')))
            ->with([
                'outputs.product:id,sku,name', 'customSizes.category', 'salesOrder.items.product:id,sku',
                'steps' => fn ($q) => $q->where('department_id', $departmentId)->where('is_qc', false),
                'steps.timeLogs', 'steps.executors:id,name',
            ])
            ->get()
            ->filter(fn ($o) => $this->outputCustom($o)->isNotEmpty()
                && $o->steps->every(fn ($s) => $s->status === 'completed'));

        $baris = $orders->map(function (ProductionOrder $o) use ($lama) {
            $h     = $this->hitung($o);
            $menit = $o->steps->sum(fn ($s) => $s->elapsed_working_seconds) / 60;
            $px    = $o->steps->flatMap->executors->unique('id');
            $campur = $h['kategori']->count() > 1
                || $o->outputs->where('output_type', 'main')->count() > $this->outputCustom($o)->count();

            return $h + [
                'order'     => $o,
                'step_ids'  => $o->steps->pluck('id')->all(),
                'selesai'   => $o->steps->max('completed_at'),
                'pelaksana' => $px->pluck('name')->implode(', '),
                'pcs'       => (float) $this->outputCustom($o)->sum('qty_planned'),
                'menit'     => $menit,
                'rasio'     => $h['lengkap'] && $menit > 0 ? $menit / $h['rumus'] : null,
                'campur'    => $campur,
                'percobaan' => $px->isEmpty() || $px->pluck('id')->diff($lama)->isNotEmpty(),
                'dicoret'   => $o->steps->contains(fn ($s) => $s->standar_dicoret_at !== null || $s->sample_excluded_reason !== null),
                'pesanan'   => self::teksPesanan($o),
            ];
        })->sortByDesc('selesai')->values();

        $kategori = $baris->where('lengkap', true)
            ->groupBy(fn ($b) => $b['kategori']->count() === 1 ? $b['kategori'][0]->id : 0)
            ->reject(fn ($g, $id) => $id === 0)
            ->map(fn ($g) => $this->ringkas($g))
            ->sortBy(fn ($k) => $k['kategori']->id)->values();

        return [
            'kategori'    => $kategori,
            'tanpa_rumus' => $baris->filter(fn ($b) => !$b['lengkap'] && !$b['kurang'])->values(),
            'belum'       => $baris->filter(fn ($b) => (bool) $b['kurang'])->values(),
        ];
    }

    /** Satu kategori: faktor usulan = Σ timer ÷ Σ rumus dari catatan yang layak jadi acuan. */
    private function ringkas(Collection $g): array
    {
        $calon  = $g->filter(fn ($b) => $b['rasio'] !== null && !$b['campur'] && !$b['percobaan'] && !$b['dicoret']);
        $median = (float) $calon->pluck('rasio')->median();
        $g = $g->map(fn ($b) => $b + ['acuan' => $calon->contains(fn ($c) => $c['order']->id === $b['order']->id)
            && $this->ws->wajar($b['rasio'], $median)]);
        $acuan = $g->where('acuan', true);
        $k = $g->first()['kategori'][0];

        return [
            'kategori' => $k,
            'faktor'   => $this->faktorRakit($k),
            'n'        => $acuan->count(),
            'cukup'    => $acuan->count() >= WaktuStandarService::MIN_SAMPEL,
            'usulan'   => $acuan->sum('rumus') > 0 ? $acuan->sum('menit') / $acuan->sum('rumus') : null,
            'baris'    => $g->values(),
        ];
    }

    /** Deskripsi baris CS di pesanan — tempat admin menulis ukurannya. */
    public static function teksPesanan(ProductionOrder $order): string
    {
        return collect($order->salesOrder?->items)
            ->filter(fn ($i) => WaktuStandarService::skuCustomBebas($i->product?->sku))
            ->map(fn ($i) => $i->product->sku . ' × ' . self::angka((float) $i->qty) . ': ' . trim(strip_tags((string) $i->description)))
            ->implode(' · ');
    }

    public static function angka(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, ',', '.'), '0'), ',');
    }
}
