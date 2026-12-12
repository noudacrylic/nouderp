<?php

namespace App\Modules\Analysis\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Analysis\CustomPrice\MultiUkuran;
use App\Modules\Analysis\Models\CustomPriceCategory;
use App\Modules\Analysis\Models\CustomPriceMaterial;
use App\Modules\Analysis\Models\CustomPriceSample;
use App\Modules\Analysis\Services\CustomPriceService;
use App\Modules\Analysis\Services\ProductionTimeAnalysisService;
use App\Modules\CRM\Models\CrmConversation;
use App\Modules\CRM\Services\ChatPesananService;
use App\Modules\CRM\Services\LabelPesananService;
use App\Modules\Production\Models\Department;
use App\Modules\Production\Models\ProductionOrder;
use App\Modules\Production\Services\WaktuCustomService;
use App\Modules\Production\Services\WaktuStandarService;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Models\SalesOrderCustomCalc;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Harga Custom — tiga sub-tab: Hitung (dipakai sehari-hari), Faktor Waktu (kalibrasi dari OP
 * sampel), Pengaturan (angka yang jarang diubah). Semua rumus di CustomPriceService.
 */
class CustomPriceController extends Controller
{
    public function __construct(protected CustomPriceService $service)
    {
    }

    // ── Hitung ───────────────────────────────────────────────────────────────────

    public function index(Request $request)
    {
        $category = $this->category($request);
        $default  = $this->pakaiSettingMarkup($request, $category);

        // Form dikirim lewat GET supaya hasilnya bisa dibuka ulang / dibagikan apa adanya.
        [$raw, $result, $multi] = $this->hitung($request, $category);

        return view('erp.analisa.harga-custom.index', $this->formData($category) + [
            'raw'    => $raw + [
                'qty'            => $request->input('qty', 1),
                'packing_khusus' => $request->input('packing_khusus'),
                'packing'        => $request->input('packing', 'instant'),
                'setup'          => $request->input('setup'),
                'markup'         => $request->input('markup'),
            ],
            'result'  => $result,
            'multi'   => $multi,
            'default' => $default,
        ]);
    }

    /**
     * Setting & markup boleh diganti untuk SATU hitungan ini saja (tidak disimpan) — angka
     * bawaannya tetap dari Pengaturan kategori.
     *
     * @return array{setup:float, markup:float} angka bawaan kategori
     */
    private function pakaiSettingMarkup(Request $request, CustomPriceCategory $category): array
    {
        $default = ['setup' => $category->setup_cost, 'markup' => $category->markup_percent];
        if (trim((string) $request->input('setup')) !== '') {
            $category->setup_cost = max(0.0, (float) clean_number($request->input('setup')));
        }
        if (trim((string) $request->input('markup')) !== '') {
            $category->markup_percent = max(0.0, (float) clean_number($request->input('markup')));
        }

        return $default;
    }

    /**
     * Isian form + hasil hitung dari request (layar Hitung & tab Custom di CRM memakai yang sama).
     *
     * @return array{0:array,1:?array,2:?array} [$raw, $result, $multi]
     */
    private function hitung(Request $request, CustomPriceCategory $category): array
    {
        $raw = $request->except(['kategori', 'qty', 'packing_khusus', 'packing', 'setup', 'markup']);

        // Bahan/varian bawaan kategori (tombol "Jadikan bawaan") mengisi pilihan yang belum dikirim.
        foreach ($category->params['form_default'] ?? [] as $field => $value) {
            if (!$request->has($field)) {
                data_set($raw, $field, $value);
            }
        }

        $result = null;
        $multi  = null;
        if ($this->service->recipe($category) instanceof MultiUkuran) {
            // Banyak ukuran: baris[i][p,l,t,qty]; rincian HPP ditampilkan untuk baris pilihan.
            $raw = collect($raw)->except(['baris', 'rincian'])->all();
            if ($request->has('baris')) {
                $multi = $this->service->calculateRows(
                    $category,
                    $raw,
                    (array) $request->input('baris', []),
                    (float) clean_number($request->input('packing_khusus', 0)),
                    (string) $request->input('packing', 'instant'),
                );
                if (!$multi['ok']) {
                    $result = ['ok' => false, 'errors' => $multi['errors']];
                } else {
                    $pilih  = min(max(0, (int) $request->input('rincian', 0)), count($multi['rows']) - 1);
                    $result = $multi['rows'][$pilih]['result'];
                    $multi['pilih'] = $pilih;
                }
            }
            $raw['baris'] = $request->input('baris') ?: [['p' => '', 'l' => '', 't' => '', 'qty' => 1]];
        } elseif ($request->filled('p')) {
            $result = $this->service->calculate(
                $category,
                $raw,
                (int) max(1, (float) clean_number($request->input('qty', 1))),
                (float) clean_number($request->input('packing_khusus', 0)),
                (string) $request->input('packing', 'instant'),
            );
        }

        return [$raw, $result, $multi];
    }

    // ── Tab "Custom" di CRM ──────────────────────────────────────────────────────

    /**
     * Isian ringkas satu kategori untuk panel kanan CRM (dimuat saat tab dibuka / kategori
     * diganti). Bahan & varian bawaan kategori langsung terpilih.
     */
    public function panelCrm(Request $request)
    {
        // Potongan HTML untuk tab Custom, bukan halaman. Kalau terbuka langsung (tautan lama /
        // "kembali" yang tersimpan sebelum fetch-nya bertanda AJAX), antar ke Inbox CRM.
        if (!$request->ajax()) {
            return redirect()->route('crm.inbox.index');
        }

        $category = $this->category($request);
        [$raw]    = $this->hitung($request, $category);

        // Tanpa formDefault: tombol "Jadikan bawaan" hanya di layar Analisa.
        return view('erp.analisa.harga-custom._panel-crm', array_diff_key($this->formData($category), ['formDefault' => 1]) + [
            // Jumlah & packing ikut dipulihkan saat isian dibuka lagi dari draft chat.
            'raw' => $raw + ['qty' => $request->input('qty', 1), 'packing' => $request->input('packing', 'instant')],
        ]);
    }

    /** Hitung cepat dari tab Custom CRM: cukup harga & teks siap kirim; rinciannya di Analisa. */
    public function hitungCrm(Request $request)
    {
        $category = $this->category($request);
        [, $result, $multi] = $this->hitung($request, $category);

        if (!$result || !($result['ok'] ?? false)) {
            return response()->json([
                'ok'     => false,
                'errors' => $result['errors'] ?? ['Isi ukuran dulu.'],
            ]);
        }

        $rincian = route('analisa.harga-custom.index', $request->except(['_token']));
        $kanal   = fn (array $channels) => collect($channels)->map(fn ($c) => [
            'label' => $c['label'],
            'price' => $c['price'],
        ])->values()->all();

        if ($multi) {
            return response()->json([
                'ok'      => true,
                'multi'   => true,
                'baris'   => collect($multi['rows'])->map(fn ($row) => [
                    'ukuran' => $row['result']['description'],
                    'qty'    => $row['result']['current']['qty'],
                    'price'  => $row['result']['current']['price'],
                    'total'  => $row['result']['current']['total'],
                ])->all(),
                'qty'     => $multi['total_qty'],
                'total'   => $multi['total'],
                'kanal'   => collect($multi['channels'])->map(fn ($c) => ['label' => $c['label'], 'total' => $c['total']])->values()->all(),
                'teks'    => $multi['text'],
                'rincian' => $rincian,
            ]);
        }

        $cur = $result['current'];

        return response()->json([
            'ok'       => true,
            'multi'    => false,
            'qty'      => $cur['qty'],
            'price'    => $cur['price'],
            'total'    => $cur['total'],
            'hpp'      => $cur['hpp'],
            'info'     => $result['info'] ?? [],
            // Berat per pcs untuk tab Ongkir: yang ditagih kurir = terbesar antara berat & volumetrik;
            // dimensi = ukuran luar + tambahan packing (Box Charger: bubble +10 cm).
            'berat'    => $this->beratOngkir($result),
            'kanal'    => $kanal($cur['channels']),
            'warnings' => $result['warnings'],
            'teks'     => $result['text'],
            'rincian'  => $rincian,
        ]);
    }

    /** @return array{akrilik_kg:float, volumetrik_kg:float, gram:int, dim:array<int,float>, nama:string} */
    private function beratOngkir(array $result): array
    {
        $va = $result['volumetric_add'] ?? CustomPriceService::VOLUMETRIC_ADD;
        $o  = $result['outer'];

        return [
            'akrilik_kg'    => round($result['weight_kg'], 2),
            'volumetrik_kg' => round($result['volumetric_kg'], 2),
            'gram'          => (int) ceil(max($result['weight_kg'], $result['volumetric_kg']) * 1000),
            'dim'           => [round($o['p'] + $va['p'], 1), round($o['l'] + $va['l'], 1), round($o['t'] + $va['t'], 1)],
            'nama'          => $result['description'],
        ];
    }

    // ── Simpan ke pesanan ────────────────────────────────────────────────────────

    /**
     * Pesanan berisi produk custom bebas (CS) untuk tombol "Simpan ke pesanan"; satu baris per
     * produk. Dari chat dan belum mengetik apa-apa → pesanan milik chat itu saja.
     */
    public function pesanan(Request $request)
    {
        $cari = trim((string) $request->input('q', ''));
        $chat = $cari === '' && $request->filled('percakapan') ? CrmConversation::find((int) $request->input('percakapan')) : null;

        $orders = SalesOrder::query()
            ->with(['customer:id,name', 'items.product:id,sku'])
            ->whereNotIn('status', ['void', 'cancelled'])
            ->whereHas('items.product', fn ($p) => $p->where('sku', 'like', 'CS%'))
            ->when($chat, function ($q) use ($chat) {
                $ids = array_merge(
                    app(LabelPesananService::class)->idTertaut($chat),
                    app(ChatPesananService::class)->idPesananPembeliShopee($chat),
                );
                $q->where(fn ($w) => $w->whereIn('id', $ids ?: [0])
                    ->when($chat->customer_id, fn ($x) => $x->orWhere('customer_id', $chat->customer_id)));
            })
            ->when($cari !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('order_number', 'like', "%{$cari}%")
                ->orWhere('customer_po_number', 'like', "%{$cari}%")
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$cari}%"))))
            ->latest('id')->limit(15)->get();

        $lama = SalesOrderCustomCalc::whereIn('sales_order_id', $orders->pluck('id'))->get()
            ->groupBy(fn ($h) => $h->sales_order_id . '-' . $h->product_id);

        $hasil = $orders->flatMap(fn (SalesOrder $so) => $this->barisCustom($so)->map(fn ($g, $pid) => [
            'kunci'      => $so->id . '-' . $pid,
            'so_id'      => $so->id,
            'product_id' => (int) $pid,
            'nomor'      => $so->order_number,
            'pelanggan'  => $so->customer?->name,
            'sku'        => $g->first()->product->sku,
            'qty'        => WaktuCustomService::angka((float) $g->sum('qty')),
            'nama'       => mb_substr($g->map(fn ($i) => trim(strip_tags((string) $i->description)))->filter()->implode(' / '), 0, 150),
            'lama'       => isset($lama[$so->id . '-' . $pid]) ? $lama[$so->id . '-' . $pid]->pluck('deskripsi')->implode('; ') : null,
        ])->values())->values();

        return response()->json(['hasil' => $hasil]);
    }

    /** Tempelkan hitungan (query string form yang sedang tampil) ke satu produk CS di pesanan. */
    public function simpanPesanan(Request $request, WaktuCustomService $custom)
    {
        $data = $request->validate([
            'q'              => 'required|string|max:10000',
            'sales_order_id' => 'required|integer',
            'product_id'     => 'required|integer',
            'ganti'          => 'required|boolean',
        ]);
        $tolak = fn (string ...$e) => response()->json(['ok' => false, 'errors' => $e], 422);

        $so = SalesOrder::with('items.product')->whereNotIn('status', ['void', 'cancelled'])->find($data['sales_order_id']);
        $produk = $so ? $this->barisCustom($so)->get((int) $data['product_id']) : null;
        if (!$produk) {
            return $tolak('Produk custom itu tidak ada di pesanan ini. Muat ulang daftarnya.');
        }

        // Dihitung ulang di server dari isiannya — angka dari browser tidak dipercaya.
        parse_str(ltrim($data['q'], '?'), $isi);
        unset($isi['_token'], $isi['rincian']);
        $hitungan = Request::create('/', 'GET', $isi);
        $category = $this->service->categories()->firstWhere('code', $isi['kategori'] ?? '') ?? $this->category($hitungan);
        $this->pakaiSettingMarkup($hitungan, $category);
        [$raw, $result, $multi] = $this->hitung($hitungan, $category);
        if (!$result || !($result['ok'] ?? false)) {
            return $tolak(...($result['errors'] ?? ['Hitung harganya dulu.']));
        }

        $input = collect($raw)->except(['nama']);
        if ($multi) {
            $input  = $input->except('baris')->all();
            $ukuran = collect($multi['rows'])->map(fn ($r) => [
                'qty'   => $r['input']['qty'],
                'input' => ['p' => $r['input']['p'], 'l' => $r['input']['l'], 't' => $r['input']['t']] + $input,
            ])->all();
            $deskripsi = collect($multi['rows'])->map(fn ($r) => $r['input']['qty'] . ' × ' . $r['result']['description'])->implode('; ');
            $harga = ['price' => null, 'total' => $multi['total'], 'hpp_total' => $multi['hpp_total'],
                'kanal' => collect($multi['channels'])->map(fn ($c) => ['label' => $c['label'], 'total' => $c['total']])->values()->all()];
            $qty = $multi['total_qty'];
        } else {
            $cur = $result['current'];
            $qty = $cur['qty'];
            $ukuran = [['qty' => $qty, 'input' => $input->all()]];
            $deskripsi = $result['description'];
            $harga = ['price' => $cur['price'], 'total' => $cur['total'], 'hpp_total' => $cur['hpp'] * $qty,
                'kanal' => collect($cur['channels'])->map(fn ($c) => ['label' => $c['label'], 'total' => ($c['price'] ?? 0) * $qty])->values()->all()];
        }
        $bahan = collect($result['panels'])->pluck('material_name')->unique()->map(fn ($n) => $this->service->bahanSingkat($n))->unique()->implode(' + ');

        DB::transaction(function () use ($so, $data, $category, $deskripsi, $bahan, $qty, $isi, $ukuran, $harga, $request, $custom) {
            if ($data['ganti']) {
                SalesOrderCustomCalc::where('sales_order_id', $so->id)->where('product_id', $data['product_id'])->delete();
            }
            SalesOrderCustomCalc::create([
                'sales_order_id' => $so->id,
                'product_id'     => $data['product_id'],
                'category_id'    => $category->id,
                'deskripsi'      => mb_substr($deskripsi, 0, 500),
                'bahan'          => mb_substr($bahan, 0, 255) ?: null,
                'qty'            => $qty,
                'isi'            => $isi,
                'ukuran'         => $ukuran,
                'harga'          => $harga,
                'created_by'     => $request->user()?->id,
            ]);
            $custom->isiOpPesanan($so->id);
        });

        $total = (float) SalesOrderCustomCalc::where('sales_order_id', $so->id)->where('product_id', $data['product_id'])->sum('qty');
        $butuh = (float) $produk->sum('qty');

        return response()->json(['ok' => true, 'pesan' => "Tersimpan di {$so->order_number} ({$produk->first()->product->sku})."
            . (abs($total - $butuh) > 0.0001 ? ' Perhatikan: jumlah hitungan ' . WaktuCustomService::angka($total) . ' pcs, di pesanan ' . WaktuCustomService::angka($butuh) . ' pcs.' : '')]);
    }

    /** Baris CS sebuah pesanan, dikelompokkan per produk (kode yang sama bisa beberapa baris). */
    private function barisCustom(SalesOrder $so)
    {
        return $so->items->filter(fn ($i) => WaktuStandarService::skuCustomBebas($i->product?->sku))->groupBy('product_id');
    }

    // ── Faktor Waktu ─────────────────────────────────────────────────────────────

    public function factors(Request $request)
    {
        $category = $this->category($request);

        return view('erp.analisa.harga-custom.faktor', $this->formData($category) + [
            'factors'    => $this->service->factors($category),
            'candidates' => $this->candidateOrders($category),
            'raw'        => old() ?: [],
        ]);
    }

    public function storeSample(Request $request)
    {
        $category = $this->category($request);
        $request->validate([
            'order_number' => 'required|string',
            'units'        => 'nullable|string',
            'notes'        => 'nullable|string|max:255',
        ]);

        $order = ProductionOrder::where('order_number', trim($request->input('order_number')))->first();
        if (!$order) {
            return back()->withInput()->with('error', 'Nomor OP tidak ditemukan.');
        }

        $raw = $request->except(['_token', 'kategori', 'order_number', 'units', 'notes']);
        $geo = $this->service->geometry($category, $raw);
        if (!$geo['ok']) {
            return back()->withInput()->with('error', implode(' ', $geo['errors']));
        }

        $units = (float) clean_number($request->input('units'));
        if ($units <= 0) {
            $units = $this->service->orderUnits($order);
        }
        if ($units <= 0) {
            return back()->withInput()->with('error', 'Jumlah unit OP tidak diketahui — isi manual.');
        }

        CustomPriceSample::updateOrCreate(
            ['category_id' => $category->id, 'production_order_id' => $order->id],
            ['units' => $units, 'input' => $raw, 'notes' => $request->input('notes')],
        );

        return redirect()->route('analisa.harga-custom.faktor', ['kategori' => $category->code])
            ->with('success', "Sampel {$order->order_number} disimpan.");
    }

    /** Coret / pulihkan sampel. Mencoret wajib beralasan, sama seperti pengecualian di Kuota. */
    public function toggleSample(Request $request, int $id)
    {
        $sample = CustomPriceSample::findOrFail($id);

        if ($sample->excluded) {
            $sample->update(['excluded' => false, 'exclude_reason' => null]);

            return back()->with('success', 'Sampel dipakai lagi.');
        }

        $data = $request->validate(['reason' => 'required|string|max:255']);
        $sample->update(['excluded' => true, 'exclude_reason' => $data['reason']]);

        return back()->with('success', 'Sampel dicoret dari perhitungan faktor.');
    }

    public function destroySample(int $id)
    {
        CustomPriceSample::findOrFail($id)->delete();

        return back()->with('success', 'Sampel dihapus.');
    }

    /** Kunci faktor manual. Kosong = ikut data sampel. */
    public function saveFactors(Request $request)
    {
        $category = $this->category($request);
        $request->validate([
            'cnc_factor_manual'      => 'nullable|string',
            'assembly_factor_manual' => 'nullable|string',
        ]);

        $val = function (string $k) use ($request) {
            $v = trim((string) $request->input($k));

            return $v === '' ? null : max(0.01, (float) clean_number($v));
        };

        $category->update([
            'cnc_factor_manual'      => $val('cnc_factor_manual'),
            'assembly_factor_manual' => $val('assembly_factor_manual'),
        ]);

        return back()->with('success', 'Faktor waktu disimpan.');
    }

    // ── Pengaturan ───────────────────────────────────────────────────────────────

    public function settings(Request $request)
    {
        $category = $this->category($request);

        return view('erp.analisa.harga-custom.pengaturan', $this->formData($category) + [
            'paramDefs'   => $this->service->paramDefinitions($category),
            'params'      => $this->service->params($category),
            'departments' => Department::produksi()->where('is_active', 1)->orderBy('name')->get(),
        ]);
    }

    public function saveSettings(Request $request)
    {
        $category = $this->category($request);
        $request->validate([
            'setup_cost'             => 'required|string',
            'markup_percent'         => 'required|string',
            'waste_percent'          => 'required|string',
            'cnc_department_id'      => 'nullable|integer|exists:production_departments,id',
            'assembly_department_id' => 'nullable|integer|exists:production_departments,id',
            'params'                 => 'nullable|array',
        ]);

        $params = [];
        foreach (array_keys($this->service->paramDefinitions($category)) as $key) {
            $v = trim((string) $request->input("params.$key"));
            if ($v !== '') {
                $params[$key] = (float) clean_number($v);
            }
        }

        $category->update([
            'setup_cost'             => (float) clean_number($request->input('setup_cost')),
            'markup_percent'         => (float) clean_number($request->input('markup_percent')),
            'waste_percent'          => (float) clean_number($request->input('waste_percent')),
            'min_order_enabled'      => $request->boolean('min_order_enabled'),
            'cnc_department_id'      => $request->input('cnc_department_id') ?: null,
            'assembly_department_id' => $request->input('assembly_department_id') ?: null,
            // Bahan/varian bawaan form Hitung tidak ada di layar Pengaturan — jangan sampai terhapus.
            'params'                 => $params + array_filter(['form_default' => $category->params['form_default'] ?? null]),
        ]);

        return back()->with('success', "Pengaturan {$category->name} disimpan.");
    }

    /**
     * Simpan setting & markup yang sedang dicoba di layar Hitung jadi bawaan kategori. Kembali
     * ke hitungan yang sama, tanpa isian setting/markup (sekarang sudah sama dengan bawaan).
     */
    public function saveDefaults(Request $request)
    {
        $category = $this->category($request);
        $request->validate([
            'setup_cost'     => 'required|string',
            'markup_percent' => 'required|string',
        ]);

        // Diisi dari kolom kuning di rincian (format Indonesia: "50.000", "60,00").
        // Parameter resep yang ikut diubah di rincian (mis. tambahan setting alas): param[key].
        $params = $category->params ?? [];
        $defs   = $this->service->paramDefinitions($category);
        foreach ((array) $request->input('param', []) as $key => $value) {
            if (isset($defs[$key]) && trim((string) $value) !== '') {
                $params[$key] = max(0.0, (float) clean_number($value));
            }
        }

        $category->update([
            'setup_cost'     => max(0.0, (float) clean_number($request->input('setup_cost'))),
            'markup_percent' => max(0.0, (float) clean_number($request->input('markup_percent'))),
            'params'         => $params,
        ]);

        $back = url()->previous();
        $back = preg_replace('/([?&])(setup|markup)=[^&]*/', '$1', $back);

        return redirect($back)->with('success', "Bawaan {$category->name} disimpan: setting Rp"
            . number_format($category->setup_cost, 0, ',', '.') . ', markup '
            . rtrim(rtrim(number_format($category->markup_percent, 2, ',', '.'), '0'), ',') . '%.');
    }

    /**
     * Tombol "Jadikan bawaan" di samping pilihan bahan/varian layar Hitung: simpan pilihan itu
     * supaya terisi otomatis saat kategori dibuka lagi. Nilai kosong = hapus bawaannya.
     */
    public function saveFormDefault(Request $request)
    {
        $category = $this->category($request);
        $request->validate([
            'field' => ['required', 'string', 'regex:/^(bahan\.[a-z_]+|kantong|alas|sisi)$/'],
            'value' => 'nullable|string|max:50',
        ]);

        $params   = $category->params ?? [];
        $defaults = $params['form_default'] ?? [];
        $value    = trim((string) $request->input('value'));
        if ($value === '') {
            unset($defaults[$request->input('field')]);
        } else {
            $defaults[$request->input('field')] = $value;
        }
        $params['form_default'] = $defaults;
        if (!$defaults) {
            unset($params['form_default']);
        }
        $category->update(['params' => $params]);

        return response()->json(['ok' => true, 'form_default' => $defaults]);
    }

    public function saveMaterials(Request $request)
    {
        $request->validate(['bahan' => 'required|array']);

        foreach ($request->input('bahan', []) as $productId => $row) {
            $tebal = trim((string) ($row['tebal_mm'] ?? ''));
            $speed = trim((string) ($row['cut_speed'] ?? ''));

            // Dua-duanya kosong = kembali ke bawaan (tebal dari nama, kecepatan dari tebal).
            if ($tebal === '' && $speed === '') {
                // Baris yang memegang harga dasar (diisi di Kuota Produksi) tidak boleh ikut hilang.
                CustomPriceMaterial::where('product_id', $productId)->whereNull('harga_dasar')->delete();
                CustomPriceMaterial::where('product_id', $productId)->update(['tebal_mm' => null, 'cut_speed' => null]);
                continue;
            }

            CustomPriceMaterial::updateOrCreate(
                ['product_id' => (int) $productId],
                [
                    'tebal_mm'  => $tebal === '' ? null : (float) clean_number($tebal),
                    'cut_speed' => $speed === '' ? null : (float) clean_number($speed),
                ],
            );
        }

        return back()->with('success', 'Tebal & kecepatan potong bahan disimpan.');
    }

    // ── Bantuan ──────────────────────────────────────────────────────────────────

    private function category(Request $request): CustomPriceCategory
    {
        $categories = $this->service->categories();
        abort_if($categories->isEmpty(), 404, 'Belum ada kategori Harga Custom.');

        return $categories->firstWhere('code', $request->input('kategori')) ?? $categories->first();
    }

    /** Data yang dipakai bersama oleh form resep di ketiga halaman. */
    private function formData(CustomPriceCategory $category): array
    {
        return [
            'category'   => $category,
            'categories' => $this->service->categories(),
            'recipe'     => $this->service->recipe($category),
            'materials'  => $this->service->materials(),
            'formDefault' => $category->params['form_default'] ?? [],
            'hinges'     => DB::table('products')->where('name', 'like', '%engsel%')->orderBy('name')->get(['id', 'sku', 'name']),
        ];
    }

    /** OP selesai yang punya timer — pilihan nomor OP di form sampel. */
    private function candidateOrders(CustomPriceCategory $category)
    {
        $taken = CustomPriceSample::where('category_id', $category->id)->pluck('production_order_id');

        return ProductionOrder::whereIn('status', ProductionTimeAnalysisService::ELIGIBLE_STATUSES)
            ->whereHas('steps.timeLogs')
            ->whereNotIn('id', $taken)
            ->with(['outputs' => fn ($q) => $q->where('output_type', 'main'), 'outputs.product:id,name'])
            ->orderByDesc('production_date')
            ->orderByDesc('id')
            ->limit(300)
            ->get(['id', 'order_number', 'production_date', 'type']);
    }
}
