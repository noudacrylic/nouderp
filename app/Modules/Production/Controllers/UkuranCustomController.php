<?php

namespace App\Modules\Production\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Analysis\CustomPrice\MultiUkuran;
use App\Modules\Analysis\Services\CustomPriceService;
use App\Modules\Production\Models\ProductionOrder;
use App\Modules\Production\Models\ProductionOrderCustomSize;
use App\Modules\Production\Services\WaktuCustomService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Isian jenis + ukuran produk custom (CS) di halaman OP — dasar target waktu Assembling. */
class UkuranCustomController extends Controller
{
    /** Nilai pilihan jenis untuk produk yang rumusnya belum ada. */
    private const LAINNYA = 'lainnya';

    /** Kolom milik form ini sendiri; sisanya isian resep. */
    private const KOLOM = ['_token', '_method', 'kategori', 'output_product_id', 'jumlah', 'label'];

    public function __construct(private CustomPriceService $harga, private WaktuCustomService $custom) {}

    /** Potongan form (dimuat lewat fetch di halaman OP). */
    public function form(Request $request, int $id)
    {
        if (!$request->ajax()) {
            return redirect()->route('production.orders.show', $id);
        }
        $order = ProductionOrder::with(['outputs.product', 'customSizes', 'materials', 'salesOrder.items.product'])->findOrFail($id);
        $categories = $this->harga->categories();
        $category   = $categories->firstWhere('code', $request->input('kategori'));
        $materials  = $this->harga->materials();

        $raw = [];
        if ($category) {
            foreach ($category->params['form_default'] ?? [] as $field => $value) {
                data_set($raw, $field, $value);
            }
            // Bahan yang benar-benar dipotong di OP ini lebih tepat daripada bawaan kategori.
            $bahanOp = $order->materials->filter(fn ($m) => $materials->has((int) $m->product_id))
                ->sortByDesc(fn ($m) => (float) $m->qty_required)->first();
            if ($bahanOp) {
                $raw['bahan']['utama'] = (int) $bahanOp->product_id;
                if ($tebal = $materials[(int) $bahanOp->product_id]['tebal_mm']) {
                    $raw['tebal'] = WaktuCustomService::angka($tebal);
                }
            }
            if ($this->harga->recipe($category) instanceof MultiUkuran) {
                $raw['baris'] = [['p' => '', 'l' => '', 't' => '', 'qty' => 1]];
            }
        }

        return view('erp.production.orders.partials._ukuran-custom-form', [
            'order'      => $order,
            'outputs'    => $this->custom->outputCustom($order)->unique('product_id')->map(fn ($o) => [
                'id'   => (int) $o->product_id,
                'sku'  => $o->product->sku,
                'sisa' => max(0.0, (float) $order->outputs->where('output_type', 'main')->where('product_id', $o->product_id)->sum('qty_planned')
                    - (float) $order->customSizes->where('product_id', $o->product_id)->sum('qty')),
            ])->sortByDesc('sisa')->values(),
            'pesanan'    => WaktuCustomService::teksPesanan($order),
            'categories' => $categories,
            'category'   => $category,
            'lainnya'    => $request->input('kategori') === self::LAINNYA,
            'recipe'     => $category ? $this->harga->recipe($category) : null,
            'materials'  => $materials,
            'raw'        => $raw,
            'hinges'     => DB::table('products')->where('name', 'like', '%engsel%')->orderBy('name')->get(['id', 'sku', 'name']),
        ]);
    }

    public function store(Request $request, int $id)
    {
        $order = ProductionOrder::with('outputs.product')->findOrFail($id);
        $data = $request->validate([
            'kategori'          => 'required|string|max:50',
            'output_product_id' => 'required|integer',
            'jumlah'            => 'nullable|string|max:20',
            'label'             => 'nullable|required_if:kategori,' . self::LAINNYA . '|string|max:100',
        ], ['label.required_if' => 'Isi nama produknya.']);

        if (!$this->custom->outputCustom($order)->contains('product_id', (int) $data['output_product_id'])) {
            return $this->tolak(['Produk custom itu tidak ada di OP ini.']);
        }
        $jumlah = (float) clean_number($data['jumlah'] ?? '');
        $dasar  = ['product_id' => (int) $data['output_product_id'], 'created_by' => $request->user()?->id];

        if ($data['kategori'] === self::LAINNYA) {
            if ($jumlah <= 0) return $this->tolak(['Isi jumlah pcs.']);
            $order->customSizes()->create($dasar + ['label' => trim($data['label']), 'qty' => $jumlah]);

            return $this->selesai($order);
        }

        $kategori = $this->harga->categories()->firstWhere('code', $data['kategori']);
        if (!$kategori) return $this->tolak(['Jenis produk tidak dikenal.']);

        $raw = $request->except(self::KOLOM);
        if ($this->harga->recipe($kategori) instanceof MultiUkuran) {
            // Tiap baris ukuran disimpan sendiri; jumlahnya dari baris itu.
            $baris = collect((array) $request->input('baris', []))
                ->filter(fn ($b) => is_array($b) && trim(($b['p'] ?? '') . ($b['l'] ?? '') . ($b['t'] ?? '')) !== '')
                ->map(fn ($b) => [
                    'qty'   => (float) clean_number($b['qty'] ?? ''),
                    'input' => ['p' => $b['p'] ?? '', 'l' => $b['l'] ?? '', 't' => $b['t'] ?? ''] + collect($raw)->except('baris')->all(),
                ])->values();
        } else {
            $baris = collect([['qty' => $jumlah, 'input' => $raw]]);
        }
        if ($baris->isEmpty()) return $this->tolak(['Isi ukurannya dulu.']);

        $galat = [];
        foreach ($baris as $i => $b) {
            $awalan = $baris->count() > 1 ? 'Baris ' . ($i + 1) . ': ' : '';
            if ($b['qty'] <= 0) $galat[] = $awalan . 'Isi jumlah pcs.';
            $geo = $this->custom->geometri($kategori, $b['input']);
            foreach ($geo['errors'] as $e) $galat[] = $awalan . $e;
        }
        if ($galat) return $this->tolak($galat);

        DB::transaction(function () use ($order, $baris, $kategori, $dasar) {
            foreach ($baris as $b) {
                $order->customSizes()->create($dasar + $b + ['category_id' => $kategori->id]);
            }
        });

        return $this->selesai($order);
    }

    /** Pakai ukuran dari hitungan pesanan yang berlaku sekarang. */
    public function ambil(int $id)
    {
        $order = ProductionOrder::findOrFail($id);
        DB::transaction(fn () => $this->custom->ambilUlang($order));

        return redirect()->to(route('production.orders.show', $id) . '#ukuran-custom')->with('success', 'Ukuran diambil dari hitungan pesanan.');
    }

    public function destroy(int $id, int $barisId)
    {
        ProductionOrderCustomSize::where('production_order_id', $id)->findOrFail($barisId)->delete();

        return redirect()->to(route('production.orders.show', $id) . '#ukuran-custom')->with('success', 'Ukuran custom dihapus.');
    }

    private function tolak(array $errors)
    {
        return response()->json(['ok' => false, 'errors' => $errors], 422);
    }

    private function selesai(ProductionOrder $order)
    {
        session()->flash('success', 'Ukuran custom disimpan.');

        return response()->json(['ok' => true, 'url' => route('production.orders.show', $order->id)]);
    }
}
