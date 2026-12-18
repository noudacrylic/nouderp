<?php

namespace App\Modules\Production\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use App\Modules\Production\Models\Bom;
use App\Modules\Production\Models\Department;
use App\Modules\Production\Models\ProductionOrder;
use App\Modules\Production\Models\ProductionOrderStep;
use App\Modules\Production\Services\ProductionOrderService;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Models\SalesReturn;
use App\Models\SalesInvoice;
use App\Models\WarrantyOrder;
use App\Models\InventoryAdjustment;
use App\Core\Inventory\Warehouse;
use App\Core\Inventory\ProductStock;
use App\Core\Inventory\StockLayer;
use App\Core\Accounting\Account;

class ProductionOrderController extends Controller
{
    public function index(Request $request)
    {
        $q        = trim((string) $request->get('q', ''));
        $dateFrom = $request->get('date_from');
        $dateTo   = $request->get('date_to');
        $status   = $request->get('status');
        $type     = $request->get('type');

        $orders = ProductionOrder::with(['bom', 'salesOrder', 'warehouse', 'steps.department'])
            ->when($status !== 'cancelled', fn($query) => $query->whereNotIn('status', ['cancelled']))
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($w) use ($q) {
                    $w->where('order_number', 'LIKE', "%{$q}%")
                      ->orWhereHas('bom', fn($b) => $b->where('name', 'LIKE', "%{$q}%")
                                                      ->orWhere('bom_number', 'LIKE', "%{$q}%"))
                      ->orWhereHas('salesOrder', fn($s) => $s->where('order_number', 'LIKE', "%{$q}%"));
                });
            })
            ->when($dateFrom, fn($query) => $query->whereDate('production_date', '>=', $dateFrom))
            ->when($dateTo,   fn($query) => $query->whereDate('production_date', '<=', $dateTo))
            ->when($status,   fn($query) => $query->where('status', $status))
            ->when($type,     fn($query) => $query->where('type', $type))
            ->latest('production_date')
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        return view('erp.production.orders.index', compact('orders'));
    }

    public function create(Request $request)
    {
        $boms       = Bom::orderByDesc('score')->get();
        $warehouses = Warehouse::orderBy('name')->get();
        $defaultWarehouseId = $warehouses->first(fn($w) => stripos($w->name, 'utama') !== false)?->id
            ?? $warehouses->where('is_active', 1)->first()?->id
            ?? $warehouses->first()?->id;

        // OP garansi dari dokumen warranty/retur → kunci gudang ke gudang sumbernya, supaya
        // output & SJ berada di gudang yang sama dengan barang yang diterima (tidak ada stok phantom).
        // Perbaikan (berbasis SKU Gudang Perbaikan) TIDAK dikunci — gudang output = gudang jual pilihan user.
        $lockWarehouse = false;
        if (in_array($request->type, ['garansi', 'repair'], true) && $request->repair_source_id) {
            $srcWarehouseId = $this->repairSourceWarehouseId($request->repair_source_type, (int) $request->repair_source_id);
            if ($srcWarehouseId) {
                $defaultWarehouseId = $srcWarehouseId;
                $lockWarehouse = true;
            }
        }
        $salesOrders = SalesOrder::where('status', 'confirmed')
            ->with('customer')
            ->latest('order_date')
            ->get();
        $departments  = Department::produksi()->where('is_active', true)->orderBy('name')->get();
        $cashAccounts = Account::where(function ($q) {
            $q->where('is_cash_account', true)
              ->orWhereIn('account_category', ['cash', 'cash_equivalent']);
        })->where('is_active', true)->orderBy('code')->get();

        // Master bahan baku (lembaran) + ukuran PxL + harga terbaru — untuk Kalkulator Produk Custom.
        $rawMaterials = \App\Modules\Production\Models\ProductionRawMaterial::with('product')->get();
        $rawMaterialOptions = $rawMaterials->map(fn($m) => [
            'id'        => $m->product_id,
            'sku'       => $m->product?->sku ?? '',
            'label'     => ($m->product?->sku ? $m->product->sku . ' - ' : '') . ($m->product?->name ?? '—'),
            'base_unit' => $m->product?->base_unit ?? '',
            'panjang'   => (float) $m->panjang,
            'lebar'     => (float) $m->lebar,
            'last_cost' => (float) ($m->product?->last_cost ?: $m->product?->cost_price ?: 0),
        ])->values();

        // Index area lembar per produk bahan baku, untuk hitung harga-per-luas produk sampingan.
        $rmByProduct = $rawMaterials->keyBy('product_id');

        $byproductOptions = \App\Modules\Production\Models\ProductionByproduct::with(['product', 'rawMaterial'])->get()->map(function ($b) use ($rmByProduct) {
            $rm       = $b->raw_material_product_id ? $rmByProduct->get($b->raw_material_product_id) : null;
            $rmArea   = $rm ? ((float) $rm->panjang * (float) $rm->lebar) : 0.0;
            $rmCost   = (float) ($b->rawMaterial?->last_cost ?: $b->rawMaterial?->cost_price ?: 0);
            return [
                'id'              => $b->product_id,
                'label'           => ($b->product?->sku ? $b->product->sku . ' - ' : '') . ($b->product?->name ?? '—'),
                // null = belum diatur → di OP wajib diisi manual (tidak otomatis/terkunci).
                'unit_percentage' => $b->percentage === null ? null : (float) $b->percentage,
                'panjang'         => (float) $b->panjang,        // PxL kebutuhan produk sampingan
                'lebar'           => (float) $b->lebar,
                'rm_area'         => $rmArea,                    // luas lembar bahan baku sampingan
                'rm_last_cost'    => $rmCost,                    // harga lembar bahan baku sampingan
            ];
        })->values();

        // Kelompok Perbaikan terbuka — sumber tunggal isi OP Perbaikan.
        $repairGroups = \App\Modules\Production\Models\RepairGroup::with('items.product:id,sku,name')
            ->where('status', \App\Modules\Production\Models\RepairGroup::TERBUKA)
            ->orderByDesc('id')->get()
            ->map(fn($g) => [
                'id'     => $g->id,
                'number' => $g->number,
                'name'   => $g->name,
                'items'  => $g->items->map(fn($it) => [
                    'product_id' => (int) $it->product_id,
                    'sku'        => $it->product?->sku ?? '',
                    'name'       => $it->product?->name ?? ('Produk #' . $it->product_id),
                    'qty'        => (float) $it->qty,
                ])->values(),
            ])->values();

        return view('erp.production.orders.create', compact('boms', 'warehouses', 'defaultWarehouseId', 'salesOrders', 'departments', 'cashAccounts', 'lockWarehouse', 'byproductOptions', 'rawMaterialOptions', 'repairGroups'));
    }

    /**
     * Gudang dokumen sumber perbaikan (garansi/retur), agar OP perbaikan mengikuti
     * gudang barang yang diterima.
     */
    private function repairSourceWarehouseId(?string $sourceType, int $sourceId): ?int
    {
        return match ($sourceType) {
            'warranty' => WarrantyOrder::find($sourceId)?->warehouse_id,
            'return'   => SalesReturn::find($sourceId)?->warehouse_id,
            default    => null,
        };
    }

    public function store(Request $request, ProductionOrderService $service)
    {
        if ($fail = $this->validateOrderInput($request)) {
            return $fail;
        }

        try {
            $data = $request->all();

            if ($request->hasFile('images')) {
                $data['image_paths'] = collect($request->file('images'))
                    ->map(fn($f) => $f->store('production-images', 'public'))
                    ->values()
                    ->toArray();
            }

            $order = $service->create($data);
            $this->segarkanKartuDesain();
            return redirect()->route('production.orders.show', $order->id)
                ->with('success', "Order produksi {$order->order_number} berhasil dibuat.");
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage())->withInput();
        }
    }

    /**
     * Edit OP yang masih Draft — memakai form yang sama dengan Buat OP, terisi data lama.
     */
    public function edit(Request $request, int $id)
    {
        $order = ProductionOrder::with([
            'bom', 'salesOrder.customer', 'materials.product.units', 'outputs.product',
            'steps', 'costs', 'repairGroup',
        ])->findOrFail($id);

        if ($order->status !== 'draft') {
            return redirect()->route('production.orders.show', $order->id)
                ->with('error', 'Hanya order berstatus Draft yang bisa diedit.');
        }

        $cycles   = max(1e-9, (float) ($order->planned_cycles ?: 1));
        $usesBom  = !empty($order->bom_id);
        $label    = fn ($p) => $p ? trim(($p->sku ? $p->sku . ' - ' : '') . $p->name) : '';

        $editPrefill = [
            'has_old'         => true,
            'is_edit'         => true,
            'type'            => $order->type,
            'score_type'      => $order->score_type ?: 'auto',
            'priority_level'  => $order->priority_level,
            'planned_cycles'  => (float) $order->planned_cycles,
            'description'     => $order->description,
            'notes'           => $order->notes,
            'bom_id'          => $order->bom_id,
            'sales_order_id'  => $order->sales_order_id,
            'so_label'        => $order->salesOrder?->order_number,
            'so_customer'     => $order->salesOrder?->customer?->name,
            'repair_group_id' => null,
            // Perbaikan/garansi: isi terkunci → tak dikirim ke form (ditampilkan baca-saja).
            'materials'       => $order->isRepairLike() ? [] : $order->materials->map(function ($m) use ($label, $usesBom, $cycles) {
                $units = collect([$m->product?->base_unit])
                    ->merge($m->product?->units?->where('is_active', true)->pluck('unit_name') ?? [])
                    ->filter()->unique()->values()->all();
                return [
                    'product_id'   => $m->product_id,
                    'label'        => $label($m->product),
                    'qty_required' => (float) $m->qty_required,
                    'unit'         => $m->unit,
                    'unit_options' => json_encode($units),
                    'per_cycle'    => $usesBom ? (float) $m->qty_required / $cycles : null,
                ];
            })->values(),
            'outputs'         => $order->isRepairLike() ? [] : $order->outputs->map(fn ($o) => [
                'product_id'      => $o->product_id,
                'label'           => $label($o->product),
                'qty_planned'     => (float) $o->qty_planned,
                'output_type'     => $o->output_type,
                'percentage'      => (float) $o->percentage,
                'unit_percentage' => $o->unit_percentage === null ? null : (float) $o->unit_percentage,
                'per_cycle'       => $usesBom ? (float) $o->qty_planned / $cycles : null,
            ])->values(),
            'steps'           => $order->steps->sortBy('step_number')->map(fn ($s) => [
                'name'          => $s->name,
                'department_id' => $s->pilihan,   // langkah Desain → "desain:<jenis>"
                'bom_step_id'   => $s->bom_step_id,
                'description'   => $s->description,
            ])->values(),
            'costs'           => $order->costs->map(fn ($c) => [
                'description'     => $c->description,
                'amount'          => (float) $c->amount,
                'cash_account_id' => $c->cash_account_id,
            ])->values(),
        ];

        $lockedItems = $order->isRepairLike()
            ? $order->materials->map(fn ($m) => [
                'sku'  => $m->product?->sku ?? '',
                'name' => $m->product?->name ?? ('Produk #' . $m->product_id),
                'qty'  => (float) $m->qty_required,
            ])->values()
            : collect();

        // Data master form sama persis dengan halaman Buat OP.
        $view = $this->create($request);
        $lockWarehouse = $order->type === 'garansi'
            && $this->repairSourceWarehouseId($order->repair_source_type, (int) $order->repair_source_id);

        return $view->with([
            'editOrder'          => $order,
            'editPrefill'        => $editPrefill,
            'lockedItems'        => $lockedItems,
            'defaultWarehouseId' => $order->warehouse_id,
            'lockWarehouse'      => $lockWarehouse,
        ]);
    }

    public function update(Request $request, int $id, ProductionOrderService $service)
    {
        $order = ProductionOrder::findOrFail($id);
        if ($order->status !== 'draft') {
            return redirect()->route('production.orders.show', $order->id)
                ->with('error', 'Hanya order berstatus Draft yang bisa diedit.');
        }

        if ($fail = $this->validateOrderInput($request, $order)) {
            return $fail;
        }

        try {
            $order = $service->update($order->id, $request->all());
            $this->segarkanKartuDesain();
            return redirect()->route('production.orders.show', $order->id)
                ->with('success', "Order produksi {$order->order_number} berhasil diperbarui.");
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage())->withInput();
        }
    }

    /**
     * Validasi isi form OP (dipakai Buat & Edit draft). Mengembalikan redirect berisi
     * pesan bila ada yang salah, atau null bila lolos.
     */
    private function validateOrderInput(Request $request, ?ProductionOrder $editing = null): ?\Illuminate\Http\RedirectResponse
    {
        // Garansi/legacy repair = repair-like berbasis DOKUMEN warranty (wajib source_id).
        // Perbaikan = repair-like berbasis SKU di Gudang Perbaikan (tanpa dokumen).
        // Edit draft perbaikan/garansi: tipe & isi terkunci ke kelompok/dokumen sumbernya.
        if ($editing && $editing->isRepairLike()) {
            $request->merge(['type' => $editing->type]);
        }
        $lockedRepairContent = $editing && $editing->isRepairLike();

        $isGaransi   = in_array($request->type, ['garansi', 'repair'], true);
        $isPerbaikan = $request->type === 'perbaikan';
        $isRepair    = $isGaransi || $isPerbaikan;

        $rules = [
            'type'            => 'required|in:ready_stock,custom,perbaikan,garansi',
            'warehouse_id'    => 'required|exists:warehouses,id',
            'production_date' => 'required|date',
            'planned_cycles'  => 'nullable|numeric|min:0.0001',
            'score_type'     => 'nullable|in:auto,priority',
            'priority_level' => 'required_if:score_type,priority|nullable|in:low,medium,high,very_high,urgent',
            'images'          => 'nullable|array|max:5',
            'images.*'        => 'image|max:5120',
            'costs'                   => 'nullable|array',
            // Baris biaya dianggap "aktif" jika ada nominalnya. Baris tanpa nominal diabaikan.
            'costs.*.amount'          => 'nullable|numeric|min:0.01',
            'costs.*.description'     => 'nullable|required_with:costs.*.amount|string|max:255',
            'costs.*.cash_account_id' => 'nullable|required_with:costs.*.amount|exists:accounts,id',
        ];

        if ($request->type === 'custom') {
            $rules['sales_order_id'] = 'required|exists:sales_orders,id';
        }

        if ($lockedRepairContent) {
            // Isi barang tidak diedit di sini — tak perlu validasi repair_items/kelompok.
        } elseif ($isGaransi) {
            $rules['repair_source_id']             = 'required|integer';
            $rules['repair_items']                 = 'required|array|min:1';
            $rules['repair_items.*.product_id']    = 'required|exists:products,id';
            $rules['repair_items.*.qty']           = 'required|numeric|min:0.0001';
            $rules['repair_items.*.output_type']   = 'required|in:main,by_product';
            $rules['repair_items.*.percentage']    = 'required|numeric|min:0|max:100';
        } elseif ($isPerbaikan) {
            // Perbaikan selalu dari satu Kelompok Perbaikan; isi barangnya diambil service dari
            // kelompok itu (repair_items dari form diabaikan).
            $rules['repair_group_id'] = 'required|integer|exists:repair_groups,id';
        } else {
            $rules['materials']                = 'required|array|min:1';
            $rules['materials.*.product_id']   = 'required|exists:products,id';
            $rules['materials.*.qty_required'] = 'required|numeric|min:0.0001';
            $rules['outputs']                  = 'required|array|min:1';
            $rules['outputs.*.product_id']     = 'required|exists:products,id';
            $rules['outputs.*.qty_planned']    = 'required|numeric|min:0.0001';
            $rules['outputs.*.output_type']    = 'required|in:main,by_product';
            $rules['outputs.*.percentage']     = 'required|numeric|min:0|max:100';
        }

        $messages = [
            'costs.*.cash_account_id.required_with' => 'Pilih Kas/Bank untuk baris Biaya Produksi yang ada nominalnya — atau hapus baris biaya tersebut.',
            'costs.*.description.required_with'     => 'Isi keterangan untuk baris Biaya Produksi yang ada nominalnya.',
            'outputs.*.product_id.required'         => 'Pilih produk untuk setiap baris Output.',
            'outputs.*.qty_planned.required'        => 'Isi qty untuk setiap baris Output.',
            'outputs.*.percentage.required'         => 'Isi persentase untuk setiap baris Output.',
            'materials.*.product_id.required'       => 'Pilih produk untuk setiap baris Material.',
            'materials.*.qty_required.required'     => 'Isi qty untuk setiap baris Material.',
            'materials.required'                    => 'Minimal harus ada 1 material.',
            'repair_group_id.required'              => 'Pilih Kelompok Perbaikan yang akan dikerjakan.',
            'outputs.required'                      => 'Minimal harus ada 1 output.',
        ];

        $request->validate($rules, $messages);

        // Garansi/legacy repair dari dokumen → WAJIB segudang dokumen sumber
        // (output & SJ segudang barang diterima → tidak ada stok phantom).
        if ($isGaransi && ($editing || $request->repair_source_id)) {
            $srcWh = $editing
                ? $this->repairSourceWarehouseId($editing->repair_source_type, (int) $editing->repair_source_id)
                : $this->repairSourceWarehouseId($request->repair_source_type, (int) $request->repair_source_id);
            if ($srcWh) {
                $request->merge(['warehouse_id' => $srcWh]);
            }
        }

        // Perbaikan: gudang output tidak boleh Gudang Perbaikan itu sendiri (hasil = stok jual).
        // Kecukupan stok per SKU diperiksa service saat mengambil isi kelompok.
        if ($isPerbaikan) {
            $repairWarehouseId = Warehouse::repairId();
            if (!$repairWarehouseId) {
                return back()->withInput()->with('error', 'Gudang Perbaikan belum tersedia. Hubungi admin.');
            }
            if ((int) $request->warehouse_id === (int) $repairWarehouseId) {
                return back()->withInput()->with('error', 'Gudang output perbaikan harus gudang jual, bukan Gudang Perbaikan.');
            }
        }

        // Tepat 1 produk Utama; sisanya wajib Sampingan. Total persentase wajib 100%.
        if (!$isRepair) {
            $outputs = collect($request->input('outputs', []));

            $mainCount = $outputs->filter(fn($o) => ($o['output_type'] ?? null) === 'main')->count();
            if ($mainCount !== 1) {
                return back()->withInput()
                    ->with('error', 'Output produksi harus memiliki tepat 1 produk Utama. Produk lainnya berstatus Sampingan.');
            }

            $pctSum = $outputs->sum(fn($o) => (float) ($o['percentage'] ?? 0));
            if (abs($pctSum - 100) > 0.01) {
                $shown = rtrim(rtrim(number_format($pctSum, 2, '.', ''), '0'), '.');
                return back()->withInput()
                    ->with('error', "Total persentase output harus 100%. Saat ini: {$shown}%.");
            }

            // Produk tidak boleh jadi bahan baku sekaligus output (produksi sirkular).
            $materialIds = collect($request->input('materials', []))->pluck('product_id')->filter()->map(fn($id) => (int) $id);
            $outputIds   = $outputs->pluck('product_id')->filter()->map(fn($id) => (int) $id);
            $overlap = $materialIds->intersect($outputIds)->unique()->values();
            if ($overlap->isNotEmpty()) {
                $names = \App\Core\Inventory\Product::whereIn('id', $overlap)->get()
                    ->map(fn($p) => trim(($p->sku ? $p->sku . ' - ' : '') . $p->name))->implode(', ');
                return back()->withInput()
                    ->with('error', "Produk tidak boleh menjadi bahan baku sekaligus output dalam satu produksi: {$names}.");
            }
        }

        if ($request->type === 'custom' && $request->filled('sales_order_id')) {
            $overError = $this->validateSoOutputLimits($request, $editing?->id);
            if ($overError) {
                return back()->with('error', $overError)->withInput();
            }
        }

        return null;
    }

    public function show(int $id, ProductionOrderService $service)
    {
        $order = ProductionOrder::with([
            'bom', 'salesOrder.customer', 'warehouse',
            'materials.product', 'outputs.product',
            'steps.department', 'steps.executor', 'steps.executors', 'steps.timeLogs',
            'sources.product',
            'costs.cashAccount',
            'finalizations.items.product',
            'targetRevisions.user',
            // Hanya dipakai untuk menghitung jumlah pencatatan di panel Neraca WIP.
            'materialAdditions',
        ])->findOrFail($id);

        $departments = Department::produksi()->where('is_active', true)->with('activeExecutors')->get();

        // Batch pelepasan hasil (partial + penutup) & batch terakhir yang boleh dibatalkan.
        $batches         = $order->finalizations;
        $lastActiveBatch = $batches->whereNull('voided_at')->sortByDesc('sequence')->first();

        // Map stok tersedia per material di gudang order — buat audit "kurang berapa"
        // di tabel Material. Hanya relevan untuk material yang belum dikonsumsi.
        $engine = app(\App\Core\Inventory\InventoryEngine::class);
        // Perbaikan menarik bahan dari Gudang Perbaikan; tipe lain dari gudang order.
        $materialWarehouseId = $order->type === 'perbaikan'
            ? (Warehouse::repairId() ?? $order->warehouse_id)
            : $order->warehouse_id;
        $materialStock = [];
        foreach ($order->materials as $m) {
            $materialStock[$m->product_id] = (float) $engine->availableStock(
                (int) $m->product_id,
                (int) $materialWarehouseId
            );
        }

        // Dokumen sumber untuk order Perbaikan (garansi / retur / stok rusak).
        // repair_source_type menyimpan nilai mentah: 'warranty' | 'return' | 'adjustment'.
        // repair_source_ref sudah berisi nomor dokumennya, repair_source_id = FK ke dokumen.
        $repairSource = null;
        if ($order->isRepairLike() && $order->repair_source_type) {
            $repairSource = match ($order->repair_source_type) {
                'warranty' => [
                    'label'  => 'Garansi',
                    'number' => $order->repair_source_ref,
                    'url'    => ($order->repair_source_id && \Route::has('sales.warranty.show'))
                                ? route('sales.warranty.show', $order->repair_source_id) : null,
                ],
                'return' => [
                    'label'  => 'Retur',
                    'number' => $order->repair_source_ref,
                    'url'    => ($order->repair_source_id && \Route::has('sales.returns.show'))
                                ? route('sales.returns.show', $order->repair_source_id) : null,
                ],
                'adjustment' => [
                    'label'  => 'Stok Rusak',
                    'number' => $order->repair_source_ref,
                    'url'    => null,
                ],
                default => $order->repair_source_ref
                    ? ['label' => 'Sumber', 'number' => $order->repair_source_ref, 'url' => null]
                    : null,
            };
        }

        // Neraca WIP order: rincian yang masuk (bahan, biaya, penambahan) vs yang sudah
        // dilepas ke persediaan per batch — panel audit "sisa WIP harus nol saat ditutup".
        $wip          = $service->wipSummary($id);
        $wipBreakdown = $service->wipBreakdown($id);
        // Belanja pesanan yang tertahan di 1204 (dibeli sebelum OP ada) — bisa dimasukkan ke WIP.
        $biayaTertahan = app(\App\Modules\Sales\Services\SalesOrderCostService::class)->linesForProductionOrder($order);

        $soChanges = DB::table('production_order_so_changes as c')
            ->leftJoin('sales_orders as f', 'f.id', '=', 'c.from_sales_order_id')
            ->leftJoin('sales_orders as t', 't.id', '=', 'c.to_sales_order_id')
            ->leftJoin('users as u', 'u.id', '=', 'c.user_id')
            ->where('c.production_order_id', $order->id)
            ->orderByDesc('c.id')
            ->get(['f.order_number as from_number', 't.order_number as to_number', 'c.reason', 'u.name as user_name', 'c.created_at']);

        // Ganti SO hanya ditawarkan bila SO lama sudah void/batal, atau OP yatim (aturan di service).
        $opYatim = !$order->sales_order_id && $order->kv_skill === ProductionOrderService::KV_OP_YATIM;
        $bolehGantiSo = (($order->salesOrder && in_array($order->salesOrder->status, ['void', 'cancelled'], true)) || $opYatim)
            && !in_array($order->status, ['cancelled', 'merged'], true)
            && $order->merged_into_id === null;

        // Produk custom bebas (CS): ukuran & target waktu rakitnya. Null = OP tanpa produk CS.
        $waktuCustom  = app(\App\Modules\Production\Services\WaktuCustomService::class);
        $ukuranCustom = !$order->isRepairLike() && $waktuCustom->outputCustom($order)->isNotEmpty() ? $waktuCustom->hitung($order) : null;
        $ukuranBeda   = $ukuranCustom ? $waktuCustom->bedaDenganPesanan($order) : [];

        return view('erp.production.orders.show', compact(
            'ukuranCustom', 'ukuranBeda', 'order', 'departments', 'materialStock', 'repairSource', 'batches', 'lastActiveBatch',
            'wip', 'wipBreakdown', 'biayaTertahan', 'soChanges', 'bolehGantiSo', 'opYatim'
        ));
    }

    public function confirm(int $id, ProductionOrderService $service)
    {
        try {
            $deferred = $service->confirm($id);
            $this->segarkanKartuDesain();

            if (!empty($deferred)) {
                return back()->with('warning',
                    'Order produksi dikonfirmasi, produksi boleh jalan. Bahan berikut stoknya belum cukup '
                    . 'dan baru dikeluarkan dari stok saat finalisasi: ' . implode(', ', $deferred) . '.');
            }

            return back()->with('success', 'Order produksi dikonfirmasi. Material dikeluarkan dari stok & jurnal WIP dicatat.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function cancel(int $id, ProductionOrderService $service)
    {
        try {
            $restored = $service->cancel($id);
            $msg = $restored
                ? 'Order produksi dibatalkan. Material dikembalikan ke stok & jurnal WIP dibalik.'
                : 'Order produksi dibatalkan.';
            return back()->with('success', $msg);
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function finalizeConfirm(int $id, ProductionOrderService $service)
    {
        $order = ProductionOrder::with([
            'outputs.product',
            'steps.department',
            'steps.executor',
            'steps.executors',
            'steps.timeLogs',
        ])->findOrFail($id);

        if (!in_array($order->status, ['completed', 'pending', 'partial'])) {
            return redirect()->route('production.orders.show', $id)
                ->with('error', 'Order ini tidak dalam status menunggu finalisasi, menunggu stok, atau selesai sebagian.');
        }

        // Order yang hasilnya sudah diambil sebagian: qty penutup di-default ke SISA target,
        // dan sisa WIP-nya ditampilkan supaya jelas berapa yang akan ditutup.
        $wip         = $service->wipSummary($id);
        $releasedQty = $wip['released_qty'];
        $batches     = $order->finalizations()->with('items.product')->get();

        // Ringkasan waktu per divisi
        $deptSummary = $order->steps
            ->filter(fn($s) => $s->department_id)
            ->groupBy('department_id')
            ->map(function ($steps) {
                $totalSec  = $steps->sum('elapsed_working_seconds');
                $operators = $steps->flatMap(fn($s) => $s->executors->pluck('name'))
                    ->merge($steps->filter(fn($s) => $s->executor)->map(fn($s) => $s->executor->name))
                    ->filter()->unique()->values();
                return [
                    'dept_name'  => $steps->first()->department?->name ?? '—',
                    'total_sec'  => $totalSec,
                    'total_dur'  => sprintf('%02d:%02d:%02d', intdiv($totalSec,3600), intdiv($totalSec%3600,60), $totalSec%60),
                    'operators'  => $operators->join(', ') ?: '—',
                    'step_names' => $steps->pluck('name')->join(', '),
                ];
            })->values();

        $totalSec = $order->steps->sum('elapsed_working_seconds');
        $totalDur = sprintf('%02d:%02d:%02d', intdiv($totalSec,3600), intdiv($totalSec%3600,60), $totalSec%60);

        $warehouses         = Warehouse::orderBy('name')->get(['id', 'name']);
        $defaultWarehouseId = Warehouse::defaultId();

        // OP Perbaikan: rincian HPP awal & nilai penuh per produk untuk pratinjau.
        $repairCost = $order->type === 'perbaikan' ? $service->repairCostBreakdown($order) : null;
        $releasedFailed = $order->outputs->mapWithKeys(fn($o) => [$o->id => (float) $o->qty_failed])->all();

        return view('erp.production.orders.finalize-confirm', compact(
            'order', 'deptSummary', 'totalDur', 'warehouses', 'defaultWarehouseId',
            'wip', 'releasedQty', 'batches', 'repairCost', 'releasedFailed'
        ));
    }

    /**
     * Form penyelesaian sebagian — dibuka dari papan proses saat langkah terakhir berjalan.
     */
    public function partialConfirm(int $id, ProductionOrderService $service)
    {
        $order = ProductionOrder::with(['outputs.product', 'steps.department'])->findOrFail($id);

        if (!in_array($order->status, ['in_progress', 'partial'], true)) {
            // back(), bukan orders.show: yang memakai halaman ini operator divisi, dan mereka
            // tidak punya akses ke menu Order Produksi — dilempar ke sana artinya pesan
            // kesalahannya berubah jadi layar "akses ditolak".
            return back()->with('error', 'Penyelesaian sebagian hanya bisa dilakukan saat produksi sedang berjalan.');
        }

        $wip         = $service->wipSummary($id);
        $releasedQty = $wip['released_qty'];
        $batches     = $order->finalizations()->with('items.product')->get();

        $warehouses         = Warehouse::orderBy('name')->get(['id', 'name']);
        $defaultWarehouseId = Warehouse::defaultId();

        $repairCost = $order->type === 'perbaikan' ? $service->repairCostBreakdown($order) : null;
        $releasedFailed = $order->outputs->mapWithKeys(fn($o) => [$o->id => (float) $o->qty_failed])->all();

        return view('erp.production.orders.partial-confirm', compact(
            'order', 'wip', 'releasedQty', 'batches', 'warehouses', 'defaultWarehouseId', 'repairCost', 'releasedFailed'
        ));
    }

    /**
     * Lepas sebagian hasil ke stok. Langkah & timer tidak disentuh — order tetap di papan proses.
     */
    public function partial(Request $request, int $id, ProductionOrderService $service)
    {
        $request->validate([
            'outputs'                    => 'required|array|min:1',
            'outputs.*.output_id'        => 'required|integer',
            'outputs.*.qty_produced'     => 'required|numeric|min:0',
            'outputs.*.qty_failed'       => 'nullable|numeric|min:0',
            'outputs.*.variance_notes'   => 'nullable|string|max:500',
            'outputs.*.allocations'                => 'nullable|array',
            'outputs.*.allocations.*.warehouse_id' => 'required_with:outputs.*.allocations|integer|exists:warehouses,id',
            'outputs.*.allocations.*.qty'          => 'required_with:outputs.*.allocations|numeric|min:0',
        ]);

        try {
            $service->finalizePartial($id, $request->outputs);
            return redirect(list_url('production.process.index'))
                ->with('success', 'Sebagian hasil masuk stok. Produksi sisa unit tetap berjalan — timer tidak terganggu.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage())->withInput();
        }
    }

    /**
     * Batalkan satu pengambilan hasil (hanya yang terakhir).
     */
    public function voidBatch(int $id, int $batchId, ProductionOrderService $service)
    {
        try {
            $service->voidBatch($batchId);
            return back()->with('success', 'Pengambilan hasil dibatalkan. Stok, FIFO, dan jurnalnya sudah dibalik.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Revisi target produksi (qty & siklus rencana) selama order masih berjalan.
     */
    public function reviseTarget(Request $request, int $id, ProductionOrderService $service)
    {
        $request->validate([
            'planned_cycles'          => 'required|numeric|min:0.0001',
            'planned_qty'             => 'nullable|numeric|min:0',
            'reason'                  => 'required|string|max:255',
            'outputs'                 => 'nullable|array',
            'outputs.*.output_id'     => 'required|integer',
            'outputs.*.qty_planned'   => 'required|numeric|min:0',
        ]);

        try {
            $service->reviseTarget($id, $request->only(['planned_cycles', 'planned_qty', 'reason', 'outputs']));
            return back()->with('success', 'Target produksi direvisi. Pengambilan berikutnya memakai target baru sebagai pembagi biaya.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function gantiSo(Request $request, int $id, ProductionOrderService $service)
    {
        $request->validate([
            'sales_order_id' => 'required|integer|exists:sales_orders,id',
            'reason'         => 'required|string|max:255',
        ]);

        try {
            $service->gantiSalesOrder($id, (int) $request->sales_order_id, $request->reason, auth()->id());
            return back()->with('success', 'SO order produksi diganti. Riwayat penggantian tercatat.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    /** Masukkan biaya pesanan yang tertahan di 1204 ke WIP OP ini (Dr WIP / Cr 1204). */
    public function masukkanBiayaTertahan(Request $request, int $id, \App\Modules\Sales\Services\SalesOrderCostService $biaya)
    {
        $request->validate([
            'line_ids'   => 'required|array|min:1',
            'line_ids.*' => 'integer',
        ], ['line_ids.required' => 'Centang dulu biaya yang mau dimasukkan.']);

        try {
            $n = DB::transaction(function () use ($id, $request, $biaya) {
                $order = ProductionOrder::lockForUpdate()->findOrFail($id);
                return $biaya->moveToProductionOrder($order, array_map('intval', $request->line_ids));
            });
            return back()->with('success', $n . ' biaya tertahan dimasukkan ke WIP OP.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    /** Keluarkan biaya tertahan dari WIP OP ini — kembali ke 1204 (atau ke beban bila SO sudah difakturkan). */
    public function keluarkanBiayaTertahan(int $id, int $lineId, \App\Modules\Sales\Services\SalesOrderCostService $biaya)
    {
        try {
            DB::transaction(function () use ($id, $lineId, $biaya) {
                $line = \App\Modules\Finance\Models\CashDisbursementLine::where('production_order_id', $id)
                    ->lockForUpdate()->findOrFail($lineId);
                $biaya->returnFromProductionOrder($line);
            });
            return back()->with('success', 'Biaya dikeluarkan dari WIP OP.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function finalize(Request $request, int $id, ProductionOrderService $service)
    {
        $request->validate([
            'outputs'                    => 'required|array|min:1',
            'outputs.*.output_id'        => 'required|integer',
            'outputs.*.qty_produced'     => 'required|numeric|min:0',
            'outputs.*.qty_failed'       => 'nullable|numeric|min:0',
            'outputs.*.percentage'       => 'nullable|numeric|min:0|max:100',
            'outputs.*.variance_notes'   => 'nullable|string|max:500',
            'outputs.*.allocations'                => 'nullable|array',
            'outputs.*.allocations.*.warehouse_id' => 'required_with:outputs.*.allocations|integer|exists:warehouses,id',
            'outputs.*.allocations.*.qty'          => 'required_with:outputs.*.allocations|numeric|min:0',
        ]);

        try {
            $service->finalize($id, $request->outputs);
            return redirect(list_url('production.completed.index'))
                ->with('success', 'Produksi selesai! Output masuk stok & jurnal dicatat.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function void(int $id, ProductionOrderService $service)
    {
        try {
            $service->void($id);
            return back()->with('success', 'Pengambilan hasil terakhir dibatalkan. Stok output keluar lagi dan biayanya kembali ke WIP — silakan finalisasi ulang setelah koreksi siap.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Edit hasil finalisasi (koreksi salah input): balik + terapkan ulang qty output baru
     * secara atomik. FIFO & jurnal ikut teredit. Order tetap berstatus 'finalized'.
     */
    public function editFinalize(Request $request, int $id, ProductionOrderService $service)
    {
        $request->validate([
            'outputs'                  => 'required|array|min:1',
            'outputs.*.output_id'      => 'required|integer',
            'outputs.*.qty_produced'   => 'required|numeric|min:0',
            'outputs.*.qty_failed'     => 'nullable|numeric|min:0',
            'outputs.*.percentage'     => 'nullable|numeric|min:0|max:100',
            'outputs.*.variance_notes' => 'nullable|string|max:500',
            'outputs.*.allocations'                => 'nullable|array',
            'outputs.*.allocations.*.warehouse_id' => 'required_with:outputs.*.allocations|integer|exists:warehouses,id',
            'outputs.*.allocations.*.qty'          => 'required_with:outputs.*.allocations|numeric|min:0',
        ]);

        try {
            $service->editFinalization($id, $request->outputs);
            return back()->with('success', 'Finalisasi diperbarui. Stok output (FIFO) & jurnal sudah disesuaikan dengan qty baru.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function storeStep(Request $request, int $id, ProductionOrderService $service)
    {
        $request->validate([
            'steps'                   => 'required|array|min:1',
            // Cukup pilih divisi; nama langkah diturunkan otomatis dari nama divisi
            'steps.*.department_id'   => ['required', $this->aturanPilihanLangkah()],
            'steps.*.name'            => 'nullable|string',
        ]);

        try {
            $service->updateSteps($id, $request->steps);
            $this->segarkanKartuDesain();
            return back()->with('success', 'Langkah produksi berhasil disimpan.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Kartu Meja Kerja untuk langkah Desain (desain gambar + giliran cetak/tempel) langsung
     * mengikuti OP yang baru diposting / langkahnya diubah — tak menunggu sinkron 2 menitan.
     * Mengikuti mode skill (Nonaktif = diam); gagal di sini tak menggagalkan simpan OP.
     */
    private function segarkanKartuDesain(): void
    {
        $kv = app(\App\Modules\KaryawanVirtual\Services\KaryawanVirtualService::class);
        foreach (['admin.desain-gambar-op', 'admin.langkah-desain'] as $key) {
            try {
                $kv->jalankan($key, \App\Modules\KaryawanVirtual\Services\KaryawanVirtualService::PEMICU_PERISTIWA);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('OP: kartu desain gagal disegarkan', ['skill' => $key, 'error' => $e->getMessage()]);
            }
        }
    }

    /** Pilihan kotak divisi langkah: id divisi, atau langkah Desain ("desain:tempel"/"desain:cetak"). */
    private function aturanPilihanLangkah(): \Closure
    {
        return function (string $attr, $nilai, \Closure $gagal) {
            $p = \App\Modules\Production\Models\ProductionOrderStep::uraiPilihan($nilai);
            if (!$p['desain'] && !($p['department_id'] && \App\Modules\Production\Models\Department::whereKey($p['department_id'])->exists())) {
                $gagal('Divisi langkah tidak dikenal.');
            }
        };
    }

    public function addStep(Request $request, int $id, ProductionOrderService $service)
    {
        $request->validate([
            'department_id' => ['required', $this->aturanPilihanLangkah()],
            'setelah'       => 'nullable|integer|min:0',
        ]);

        try {
            $service->addStep($id, (string) $request->department_id,
                $request->filled('setelah') ? (int) $request->setelah : null);
            $this->segarkanKartuDesain();
            return back()->with('success', 'Langkah produksi berhasil ditambahkan.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function deleteStep(int $id, int $stepId, ProductionOrderService $service)
    {
        try {
            $berjalan = ProductionOrder::whereKey($id)->value('status') === 'in_progress';
            $service->deleteStep($id, $stepId, auth()->id());
            $this->segarkanKartuDesain();
            return back()->with('success', $berjalan
                ? 'Langkah produksi dihapus. Sampel waktu OP ini dicoret karena alurnya tidak sesuai standar.'
                : 'Langkah produksi dihapus.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Update gambar kerja (image_paths) — tambah upload baru &/atau hapus yang dipilih.
     * Boleh selama order belum final/dibatalkan, termasuk saat produksi berjalan.
     */
    public function updateImages(Request $request, int $id)
    {
        $request->validate([
            'images'   => 'nullable|array',
            'images.*' => 'image|max:5120',
            'remove'   => 'nullable|array',
        ]);

        $order = ProductionOrder::findOrFail($id);

        if (in_array($order->status, ['finalized', 'cancelled'])) {
            return back()->with('error', 'Gambar kerja tidak bisa diubah untuk order yang sudah selesai atau dibatalkan.');
        }

        $paths = $this->currentImagePaths($order);

        // Hapus gambar yang dipilih (file + entri)
        foreach ((array) $request->input('remove', []) as $r) {
            $key = array_search($r, $paths, true);
            if ($key !== false) {
                \Storage::disk('public')->delete($r);
                unset($paths[$key]);
            }
        }
        $paths = array_values($paths);

        // Tambah gambar baru
        if ($request->hasFile('images')) {
            foreach ($request->file('images') as $f) {
                $paths[] = $f->store('production-images', 'public');
            }
        }

        // Simpan dengan format yang sama seperti saat create (lihat ProductionOrderService::create)
        $order->image_paths = json_encode(array_values($paths));
        $order->save();

        return back()->with('success', 'Gambar kerja berhasil diperbarui.');
    }

    /**
     * Baca image_paths secara robust (data lama tersimpan double-encoded JSON).
     */
    private function currentImagePaths(ProductionOrder $order): array
    {
        $raw = $order->getRawOriginal('image_paths');
        if (!$raw) return [];
        $decoded = json_decode($raw, true);
        if (is_string($decoded)) $decoded = json_decode($decoded, true);
        return is_array($decoded) ? array_values(array_filter($decoded)) : [];
    }

    public function updatePriority(Request $request, int $id)
    {
        $request->validate([
            'value' => 'required|in:auto,low,medium,high,very_high,urgent',
        ]);

        $order = ProductionOrder::findOrFail($id);

        if (in_array($order->status, ['finalized', 'cancelled'])) {
            $msg = 'Prioritas tidak dapat diubah untuk order yang sudah selesai atau dibatalkan.';
            return $request->wantsJson()
                ? response()->json(['error' => $msg], 422)
                : back()->with('error', $msg);
        }

        $value = $request->input('value');
        if ($value === 'auto') {
            $order->score_type     = 'auto';
            $order->priority_level = null;
        } else {
            $order->score_type     = 'priority';
            $order->priority_level = $value;
        }
        $order->save();

        if ($request->wantsJson()) {
            return response()->json([
                'score_type'     => $order->score_type,
                'priority_level' => $order->priority_level,
                'priority_label' => $order->priority_label,
                'effective_score'=> $order->effective_score,
            ]);
        }

        return back()->with('success', 'Prioritas produksi diperbarui.');
    }

    public function completed(Request $request)
    {
        $search = trim((string) $request->input('search', ''));
        $from   = $request->input('from');
        $to     = $request->input('to');
        $type   = $request->input('type');

        $query = ProductionOrder::with([
                'bom', 'salesOrder', 'outputs.product', 'steps.department',
                'steps.executors.karyawan', 'steps.executor.karyawan', 'steps.timeLogs',
                // Modal Edit mengoreksi batch TERAKHIR saja — butuh rincian per batch.
                'activeFinalizations.items',
            ])
            ->where('status', 'finalized')
            // Task hasil penggabungan ikut berstatus Selesai mengikuti induknya, tapi tidak
            // ditampilkan di sini: hasil produksinya tercatat di induk (baris anak qty 0) dan
            // aksi Edit Finalisasi hanya boleh dijalankan pada induk.
            ->whereNull('merged_into_id');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $like = "%{$search}%";
                $q->where('order_number', 'like', $like)
                  ->orWhereHas('outputs.product',          fn($p) => $p->where('name', 'like', $like))
                  ->orWhereHas('steps.executors',          fn($e) => $e->where('name', 'like', $like))
                  ->orWhereHas('steps.executor',           fn($e) => $e->where('name', 'like', $like))
                  ->orWhereHas('steps.executors.karyawan', fn($k) => $k->where('name', 'like', $like))
                  ->orWhereHas('steps.executor.karyawan',  fn($k) => $k->where('name', 'like', $like));
            });
        }

        if ($from) $query->whereDate('finalized_at', '>=', $from);
        if ($to)   $query->whereDate('finalized_at', '<=', $to);
        if ($type) $query->where('type', $type);

        $finalized = $query->latest('finalized_at')->get();

        $awaitingConfirm = ProductionOrder::with(['bom', 'salesOrder', 'outputs.product'])
            ->whereIn('status', ['completed', 'pending'])
            ->latest()
            ->get();

        $warehouses         = Warehouse::orderBy('name')->get(['id', 'name']);
        $defaultWarehouseId = Warehouse::defaultId();

        return view('erp.production.completed.index', compact('finalized', 'awaitingConfirm', 'warehouses', 'defaultWarehouseId'));
    }

    private function validateSoOutputLimits(Request $request, ?int $excludeOrderId = null): ?string
    {
        $soId    = (int) $request->sales_order_id;
        $outputs = collect($request->input('outputs', []));
        if ($outputs->isEmpty()) return null;

        $so = SalesOrder::with('items.product')->find($soId);
        if (!$so) return null;

        $existing = DB::table('production_order_outputs as poo')
            ->join('production_orders as po', 'poo.production_order_id', '=', 'po.id')
            ->where('po.sales_order_id', $soId)
            ->whereNotIn('po.status', ['cancelled'])
            // Saat edit draft, rencana OP ini sendiri diganti isi form — jangan dihitung dua kali.
            ->when($excludeOrderId, fn ($q) => $q->where('po.id', '!=', $excludeOrderId))
            ->selectRaw('poo.product_id, SUM(poo.qty_planned) as total')
            ->groupBy('poo.product_id')
            ->pluck('total', 'product_id');

        $newByProduct = $outputs
            ->filter(fn($o) => !empty($o['product_id']))
            ->groupBy('product_id')
            ->map(fn($g) => collect($g)->sum(fn($r) => (float) ($r['qty_planned'] ?? 0)));

        // Produk custom bisa muncul di beberapa baris SO dgn product_id sama → batas = TOTAL qty
        // semua baris produk tsb (bukan hanya baris pertama).
        $orderedByProduct = $so->items->groupBy('product_id')->map(fn($g) => (float) $g->sum('qty'));

        foreach ($newByProduct as $productId => $newQty) {
            $pid = (int) $productId;
            if (!$orderedByProduct->has($pid)) continue;

            $ordered = (float) $orderedByProduct->get($pid);
            $planned = (float) ($existing[$productId] ?? 0);
            $after   = $planned + (float) $newQty;

            if ($after > $ordered + 0.0001) {
                $soItem = $so->items->firstWhere('product_id', $pid);
                $sku  = $soItem->product?->sku ?? '#'.$productId;
                $sisa = max(0, $ordered - $planned);
                return "Output untuk {$sku} melebihi batas SO. Dipesan: ".rtrim(rtrim(number_format($ordered, 4, '.', ''), '0'), '.').
                       ", sudah direncanakan: ".rtrim(rtrim(number_format($planned, 4, '.', ''), '0'), '.').
                       ", sisa yang dapat diproduksi: ".rtrim(rtrim(number_format($sisa, 4, '.', ''), '0'), '.').
                       ". Kurangi qty output.";
            }
        }

        return null;
    }

    public function searchSalesOrders(Request $request): \Illuminate\Http\JsonResponse
    {
        $q = trim((string) $request->get('q', ''));

        // Batas 25 dulu lalu disaring di PHP membuat SO lama yang masih menunggu OP tak
        // pernah tampil: 25 SO terbaru kebanyakan sudah berfaktur / sudah diproduksi, sisa
        // tayangnya cuma 2 (SO/2026/09/00012, 17 Okt 2026). Faktur kini disaring di SQL dan
        // kandidat dipindai per halaman sampai 25 hasil terkumpul.
        $base = SalesOrder::with(['customer', 'items.product'])
            ->where('status', 'confirmed')
            ->whereHas('items.product', fn($qp) => $qp->where('sale_type', 'preorder'))
            // SO yang sudah punya faktur (selain void) dianggap selesai → jangan ditampilkan.
            ->whereDoesntHave('invoices', fn($qi) => $qi->where('status', '!=', 'void'))
            // Tombol "Buat OP" kartu Desain gambar: langsung SO yang dimaksud.
            ->when($request->filled('so_id'), fn ($query) => $query->whereKey((int) $request->get('so_id')))
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($w) use ($q) {
                    $w->where('order_number', 'LIKE', "%{$q}%")
                      ->orWhereHas('customer', fn($c) => $c->where('name', 'LIKE', "%{$q}%"))
                      ->orWhereHas('items.product', function ($p) use ($q) {
                          $p->where('sale_type', 'preorder')
                            ->where(fn($x) => $x->where('sku', 'LIKE', "%{$q}%")
                                                 ->orWhere('name', 'LIKE', "%{$q}%"));
                      });
                });
            })
            ->latest('order_date')
            ->orderByDesc('id');

        $results = collect();
        for ($page = 1; $page <= 20 && $results->count() < 25; $page++) {
            $salesOrders = (clone $base)->forPage($page, 50)->get();
            if ($salesOrders->isEmpty()) {
                break;
            }
            $results = $results->concat($this->salesOrderCandidates($salesOrders));
        }

        return response()->json($results->take(25)->values());
    }

    /**
     * Bentuk baris hasil pencarian SO untuk Buat Order Produksi, hanya SO yang masih
     * punya item preorder dengan sisa qty yang belum direncanakan produksinya.
     */
    private function salesOrderCandidates(\Illuminate\Support\Collection $salesOrders): \Illuminate\Support\Collection
    {
        $soIds = $salesOrders->pluck('id')->all();
        $plannedByPair = DB::table('production_order_outputs as poo')
            ->join('production_orders as po', 'poo.production_order_id', '=', 'po.id')
            ->whereIn('po.sales_order_id', $soIds)
            ->whereNotIn('po.status', ['cancelled'])
            ->selectRaw('po.sales_order_id as so_id, poo.product_id, SUM(poo.qty_planned) as planned')
            ->groupBy('po.sales_order_id', 'poo.product_id')
            ->get()
            ->keyBy(fn($r) => $r->so_id . '-' . $r->product_id);

        return $salesOrders->map(function ($so) use ($plannedByPair) {
            // Gabung per product_id: produk custom bisa muncul di beberapa baris SO dgn nama beda
            // tapi 1 product_id. Produksi dilacak per product_id, jadi qty & sisa harus diakumulasi
            // per produk (kalau tidak, produksi sebagian salah hitung / SO salah disembunyikan).
            $items = $so->items
                ->filter(fn($i) => $i->product && $i->product->sale_type === 'preorder')
                ->groupBy('product_id')
                ->map(function ($group) use ($so, $plannedByPair) {
                    $first   = $group->first();
                    $ordered = (float) $group->sum('qty');
                    $key     = $so->id . '-' . $first->product_id;
                    $planned = (float) ($plannedByPair[$key]->planned ?? 0);
                    // Gabung nama yang diinput di SO (utamakan description, fallback nama master).
                    $name = $group->map(fn($i) => $i->description ?: $i->product->name)
                        ->filter()->unique()->implode(' + ');
                    return [
                        'product_id'    => $first->product_id,
                        'sku'           => $first->product->sku,
                        'name'          => $name !== '' ? $name : $first->product->name,
                        'qty_ordered'   => $ordered,
                        'qty_planned'   => $planned,
                        'qty_remaining' => max(0, round($ordered - $planned, 4)),
                    ];
                })
                ->values()
                ->all();

            return [
                'id'            => $so->id,
                'order_number'  => $so->order_number,
                'customer_name' => $so->customer?->name ?? '—',
                'order_date'    => optional($so->order_date)->format('d/m/Y') ?? '',
                'items'         => $items,
            ];
        })
        // Sembunyikan SO yang sudah selesai diproduksi
        // (tidak ada item preorder dengan sisa qty yang belum diproduksi).
        ->filter(fn($so) => collect($so['items'])->contains(fn($i) => $i['qty_remaining'] > 0))
        ->values();
    }

    public function getRepairSources(Request $request): \Illuminate\Http\JsonResponse
    {
        $sourceType = $request->get('source_type', '');
        $search     = $request->get('search', '');

        $results = match($sourceType) {
            'warranty'   => $this->fetchWarrantySources($search),
            'adjustment' => $this->fetchAdjustmentSources($search),
            'return'     => $this->fetchReturnSources($search),
            default      => [],
        };

        return response()->json($results);
    }

    /**
     * Daftar SKU yang sedang berada di Gudang Perbaikan (qty_on_hand > 0) untuk OP
     * tipe 'perbaikan'. Sumber kebenaran = stok fisik gudang perbaikan (diisi dari retur
     * kondisi 'repair' & penyesuaian 'perbaikan_rusak'), BUKAN nomor dokumen retur.
     */
    public function getRepairStock(Request $request): \Illuminate\Http\JsonResponse
    {
        $search = trim((string) $request->get('search', ''));
        $repairWarehouseId = Warehouse::repairId();

        if (!$repairWarehouseId) {
            return response()->json([]);
        }

        $stocks = ProductStock::with('product')
            ->where('warehouse_id', $repairWarehouseId)
            ->where('qty_on_hand', '>', 0)
            ->when($search, function ($q) use ($search) {
                $q->whereHas('product', fn($p) => $p
                    ->where('name', 'LIKE', "%{$search}%")
                    ->orWhere('sku', 'LIKE', "%{$search}%"));
            })
            ->get();

        $results = $stocks->filter(fn($s) => $s->product)->map(function ($s) use ($repairWarehouseId) {
            // HPP rata per SKU dari layer FIFO tersisa di gudang perbaikan (untuk info nilai).
            $layers = StockLayer::where('product_id', $s->product_id)
                ->where('warehouse_id', $repairWarehouseId)
                ->where('qty_remaining', '>', 0)
                ->get();
            $totalQty  = (float) $layers->sum('qty_remaining');
            $totalCost = (float) $layers->sum(fn($l) => (float) $l->qty_remaining * (float) $l->unit_cost);
            $avgCost   = $totalQty > 0 ? $totalCost / $totalQty : (float) ($s->product->last_cost ?? 0);

            return [
                'product_id' => (int) $s->product_id,
                'sku'        => $s->product->sku,
                'name'       => $s->product->name,
                'qty'        => (float) $s->qty_on_hand,
                'unit_cost'  => round($avgCost, 2),
            ];
        })->sortBy('name')->values()->toArray();

        return response()->json($results);
    }

    private function fetchWarrantySources(string $search): array
    {
        return WarrantyOrder::with(['items.product', 'customer'])
            ->whereIn('status', ['posted', 'repaired'])
            ->when($search, fn($q) => $q->where('warranty_number', 'LIKE', "%{$search}%"))
            ->latest('warranty_date')
            ->limit(20)
            ->get()
            ->map(fn($w) => $this->formatRepairSourceDoc(
                $w->id,
                $w->warranty_number,
                $w->customer?->name ?? '',
                $w->items
            ))
            ->toArray();
    }

    private function fetchAdjustmentSources(string $search): array
    {
        return InventoryAdjustment::with('items.product')
            ->where('purpose', 'perbaikan_rusak')
            ->where('status', 'posted')
            ->when($search, fn($q) => $q->where('number', 'LIKE', "%{$search}%"))
            ->latest('date')
            ->limit(20)
            ->get()
            ->map(fn($a) => $this->formatRepairSourceDoc(
                $a->id,
                $a->number,
                $a->responsible ?? '',
                $a->items,
                'adjustment'
            ))
            ->toArray();
    }

    private function fetchReturnSources(string $search): array
    {
        return SalesReturn::with(['items.product', 'customer'])
            ->where('status', 'posted')
            ->whereHas('items', fn($q) => $q->where('condition', 'repair'))
            ->when($search, fn($q) => $q->where('return_number', 'LIKE', "%{$search}%"))
            ->latest('return_date')
            ->limit(20)
            ->get()
            ->map(function ($r) {
                $damagedItems = $r->items->where('condition', 'repair')->values();
                return $this->formatRepairSourceDoc(
                    $r->id,
                    $r->return_number,
                    $r->customer?->name ?? '',
                    $damagedItems
                );
            })
            ->toArray();
    }

    private function formatRepairSourceDoc(int $id, string $number, string $suffix, $items, string $type = 'default'): array
    {
        $itemsData = collect($items)
            ->filter(fn($item) => $item->product_id && $item->product)
            ->values()
            ->map(function ($item) use ($type) {
                $qty = $type === 'adjustment'
                    ? abs((float) ($item->diff_qty ?? $item->system_qty ?? 0))
                    : (float) $item->qty;

                return [
                    'product_id' => $item->product_id,
                    'sku'        => $item->product->sku ?? '',
                    'name'       => $item->product->name ?? '',
                    'qty'        => $qty,
                    'last_cost'  => (float) ($item->product->last_cost ?? 0),
                ];
            })
            ->filter(fn($i) => $i['qty'] > 0)
            ->values();

        $totalValue = $itemsData->sum(fn($i) => $i['qty'] * $i['last_cost']);

        $itemsWithPct = $itemsData->map(function ($item, $idx) use ($totalValue) {
            $value = $item['qty'] * $item['last_cost'];
            $pct   = $totalValue > 0 ? round($value / $totalValue * 100, 2) : ($idx === 0 ? 100.0 : 0.0);
            return array_merge($item, [
                'output_type' => $idx === 0 ? 'main' : 'by_product',
                'percentage'  => $pct,
            ]);
        })->toArray();

        return [
            'id'    => $id,
            'number' => $number,
            'label' => $number . ($suffix ? ' — ' . $suffix : ''),
            'items' => $itemsWithPct,
        ];
    }
}
