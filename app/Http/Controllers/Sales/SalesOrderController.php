<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\MenyimpanCabangPelanggan;
use Illuminate\Http\Request;
use App\Models\Customer;
use App\Core\Inventory\Product;
use App\Core\Inventory\Warehouse;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Models\SalesOrderItem;
use App\Modules\Sales\Services\SalesOrderService;
use App\Modules\Production\Models\ProductionOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Models\SalesQuotation;
use App\Modules\Sales\Models\SalesAdvance;
use App\Services\NumberGeneratorService;

use App\Enums\SalesOrderStatus;
use App\Http\Controllers\Concerns\InlinesPrintAssets;

class SalesOrderController extends Controller
{
    use MenyimpanCabangPelanggan;

    use InlinesPrintAssets;

    public function index(Request $request)
    {
        $query = SalesOrder::with([
                'customer',
                'customerBranch',
                'deliveries' => fn($q) => $q->whereIn('status', ['draft', 'posted'])->orderBy('id'),
            ])
            ->withExists('returns as has_return');

        if ($request->search) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('order_number', 'like', "%$search%")
                    ->orWhere('pickup_code', 'like', "%$search%")
                    ->orWhereHas('customer', function ($c) use ($search) {
                        $c->where('name', 'like', "%$search%");
                    });
            });
        }

        if ($request->from) {
            $query->whereDate('order_date', '>=', $request->from);
        }

        if ($request->to) {
            $query->whereDate('order_date', '<=', $request->to);
        }

        if ($request->marketplace === 'marketplace') {
            $query->whereHas('customer', fn ($c) => $c->where('is_marketplace', true));
        } elseif ($request->marketplace === 'non_marketplace') {
            $query->whereHas('customer', fn ($c) => $c->where('is_marketplace', false));
        }

        // FILTER UMUR DOKUMEN BELUM DIPROSES — selaras dengan age-badge (belum invoice & bukan void).
        // Bucket: < 1 minggu | 1 minggu–1 bulan | 1 bulan–3 bulan | > 3 bulan (umur dari order_date).
        if ($request->age) {
            $today = \Carbon\Carbon::today();
            $w1 = $today->copy()->subWeek();      // batas 1 minggu
            $m1 = $today->copy()->subMonth();     // batas 1 bulan
            $m3 = $today->copy()->subMonths(3);   // batas 3 bulan

            // Hanya yang "belum diproses": bukan void/cancelled & belum punya invoice (posted/draft).
            $query->whereNotIn('status', ['void', 'cancelled'])
                ->whereDoesntHave('invoices', fn ($q) => $q->whereIn('status', ['posted', 'draft']));

            if ($request->age === 'lt_1w') {
                $query->whereDate('order_date', '>=', $w1);
            } elseif ($request->age === '1w_1m') {
                $query->whereDate('order_date', '<', $w1)->whereDate('order_date', '>=', $m1);
            } elseif ($request->age === '1m_3m') {
                $query->whereDate('order_date', '<', $m1)->whereDate('order_date', '>=', $m3);
            } elseif ($request->age === 'gt_3m') {
                $query->whereDate('order_date', '<', $m3);
            }
        }

        // FILTER STATUS GABUNGAN — 6 nilai: draft | not_invoiced | partial | invoiced_full | retur | void
        if ($request->status) {
            $status = $request->status;

            if ($status === 'retur') {
                $query->whereHas('returns');
            } elseif ($status === 'void') {
                $query->whereIn('status', ['void', 'cancelled'])->whereDoesntHave('returns');
            } elseif ($status === 'draft') {
                $query->where('status', 'draft')->whereDoesntHave('returns');
            } else {
                // not_invoiced / partial / invoiced_full — hanya berlaku untuk SO confirmed tanpa retur
                $query->where('status', 'confirmed')->whereDoesntHave('returns');

                $query->addSelect(['total_so_qty' => \App\Modules\Sales\Models\SalesOrderItem::selectRaw('SUM(qty)')
                    ->whereColumn('sales_order_id', 'sales_orders.id')
                ]);

                // Draft invoice ikut dihitung sebagai "punya invoice"
                $query->addSelect(['total_inv_qty' => \App\Models\SalesInvoiceItem::selectRaw('SUM(qty)')
                    ->whereHas('invoice', function ($q) {
                        $q->whereColumn('sales_order_id', 'sales_orders.id')
                          ->whereIn('status', ['posted', 'draft']);
                    })
                ]);

                if ($status === 'not_invoiced') {
                    $query->havingRaw('COALESCE(total_inv_qty, 0) <= 0');
                } elseif ($status === 'partial') {
                    $query->havingRaw('COALESCE(total_inv_qty, 0) > 0 AND COALESCE(total_inv_qty, 0) < total_so_qty');
                } elseif ($status === 'invoiced_full') {
                    $query->havingRaw('COALESCE(total_inv_qty, 0) >= total_so_qty AND total_so_qty > 0');
                }
            }
        }

        $orders = $query->latest()->paginate(per_page_size())->withQueryString();

        return view('erp.sales.orders.index', compact('orders'));
    }

    /** Hapus hitungan custom dari pesanan. Salinan ukuran di OP tidak ikut terhapus. */
    public function destroyCustomCalc(int $id, int $calc)
    {
        \App\Modules\Sales\Models\SalesOrderCustomCalc::where('sales_order_id', $id)->findOrFail($calc)->delete();

        return back()->with('success', 'Hitungan custom dihapus dari pesanan.');
    }

    public function show($id)
    {
        $so = SalesOrder::with('items.product', 'customer')->findOrFail($id);

        $subtotal = $so->items()->sum('line_subtotal');
        $discountItem = $so->items()->sum('line_discount');

        $advancePaid = $so->getTotalAdvancePaid();

        $remaining = $so->grand_total - $advancePaid;
        $isPaid = $remaining <= 0;

        // 🔥 HITUNG PROGRESS INVOICE (BASED ON QTY) — draft invoice ikut dihitung sebagai "punya invoice"
        $totalSoQty = $so->items()->sum('qty');
        $totalInvoicedQty = \App\Models\SalesInvoiceItem::whereHas('invoice', function ($q) use ($so) {
            $q->where('sales_order_id', $so->id)
              ->whereIn('status', ['posted', 'draft']);
        })->sum('qty');

        if ($totalInvoicedQty >= $totalSoQty && $totalSoQty > 0) {
            $invoiceStatus = 'invoiced';
        } elseif ($totalInvoicedQty > 0 && $totalInvoicedQty < $totalSoQty) {
            $invoiceStatus = 'partial';
        } else {
            $invoiceStatus = 'not_invoiced';
        }

        // Simpan jumlah yang sudah di invoice untuk ditampilkan jika perlu (optional)
        $invoicedAmount = \App\Models\SalesInvoice::where('sales_order_id', $so->id)
            ->where('status', 'posted')
            ->sum('grand_total');

        // Kurir/ongkir hanya terkunci bila sudah ada faktur DIPOSTING (jurnal terbentuk).
        // Faktur draft masih boleh diubah & disinkronkan.
        $hasPostedInvoice = \App\Models\SalesInvoice::where('sales_order_id', $so->id)
            ->where('status', 'posted')
            ->exists();

        $delivery = \App\Modules\Sales\Models\SalesDelivery::where('sales_order_id', $so->id)
            ->where('status', '!=', 'cancelled')
            ->first();

        return view('erp.sales.orders.show', compact(
            'so', 
            'subtotal', 
            'discountItem', 
            'advancePaid', 
            'remaining', 
            'isPaid', 
            'delivery',
            'invoiceStatus',
            'invoicedAmount',
            'hasPostedInvoice'
        ));
    }

    /**
     * Baca kesepakatan batas DP dari form → kolom SO.
     *
     * Hanya SATU kolom yang diisi, mengikuti kotak mana yang terakhir diubah admin
     * (`min_dp_basis`): persen bila kesepakatannya "DP 30%" (ikut menyesuaikan saat total
     * SO berubah), nominal bila yang disepakati angka rupiah pasti. Keduanya dikosongkan
     * bila kolomnya dibiarkan kosong — artinya pakai bawaan 50%.
     *
     * Angka 0 BUKAN kosong: itu berarti sengaja tanpa batas minimal (pembeli boleh
     * membayar berapa pun sebagai DP).
     */
    private function minDpFromRequest(Request $request): array
    {
        $kosong = fn ($v) => $v === null || trim((string) $v) === '';

        $basis = $request->input('min_dp_basis') === 'nominal' ? 'nominal' : 'percent';
        $percent = $request->input('min_dp_percent');
        $amount = $request->input('min_dp_amount');

        if ($basis === 'nominal' && ! $kosong($amount)) {
            return [
                'min_dp_percent' => null,
                'min_dp_amount' => max(0, (float) clean_number($amount)),
            ];
        }

        if ($basis === 'percent' && ! $kosong($percent)) {
            return [
                'min_dp_percent' => min(100, max(0, (float) clean_number($percent))),
                'min_dp_amount' => null,
            ];
        }

        return ['min_dp_percent' => null, 'min_dp_amount' => null];
    }

    /**
     * Kesepakatan pembayaran tempo. Tanggal jatuh tempo DIHITUNG SEKALI di sini lalu disimpan,
     * bukan diturunkan ulang tiap dibaca — supaya termin yang sudah disepakati tidak diam-diam
     * bergeser kalau tanggal SO belakangan dikoreksi.
     *
     * Tempo tanpa termin tetap sah (ada pelanggan yang temponya tak berbatas waktu); yang hilang
     * hanya peringatan jatuh temponya.
     */
    private function tempoFromRequest(Request $request, $orderDate = null): array
    {
        if (! $request->boolean('is_tempo')) {
            return ['is_tempo' => false, 'tempo_days' => null, 'tempo_due_date' => null];
        }

        $days = $request->input('tempo_days');
        $days = ($days === null || trim((string) $days) === '') ? null : (int) clean_number($days);
        if ($days !== null && $days <= 0) {
            $days = null;
        }

        $basis = $orderDate ? \Carbon\Carbon::parse($orderDate) : now();

        return [
            'is_tempo'       => true,
            'tempo_days'     => $days,
            'tempo_due_date' => $days ? $basis->copy()->addDays($days)->toDateString() : null,
        ];
    }

    /**
     * "Desain gambar oleh Admin Desain" + brief-nya. Brief tanpa centang tidak disimpan supaya
     * kartu desain tidak pernah membawa brief lama dari pesanan yang sudah tidak didesainkan.
     */
    private function desainGambarFromRequest(Request $request): array
    {
        if (! $request->boolean('desain_gambar')) {
            return ['desain_gambar' => false, 'desain_brief' => null];
        }

        $brief = trim((string) $request->input('desain_brief', ''));

        return ['desain_gambar' => true, 'desain_brief' => $brief !== '' ? mb_substr($brief, 0, 5000) : null];
    }

    public function create(Request $request)
    {
        $customers = Customer::all();
        $products = Product::with('units')->get();
        $warehouses = Warehouse::all();

        $draftQuotations = SalesQuotation::with('customer')
            ->where('status', 'draft')
            ->orderByDesc('id')
            ->get();

        $quotation = null;

        if ($request->quotation_id) {
            $quotation = SalesQuotation::with('items')
                ->where('status', '!=', 'converted')
                ->findOrFail($request->quotation_id);
        }

        $quotationId = $request->quotation_id ?? null;

        // Prefill dari Cek Ongkir: customer + ongkir + dimensi + metode pengiriman.
        $prefill = null;
        if ($request->filled('customer_id') || $request->filled('shipping_courier_code') || $request->filled('shipping_gross')) {
            $cust = $request->filled('customer_id') ? Customer::find($request->integer('customer_id')) : null;
            $prefill = [
                'customer_id'     => $cust?->id,
                'customer_name'   => $cust?->name,
                'delivery_method' => in_array($request->delivery_method, ['kurir', 'instant', 'ambil_toko'], true) ? $request->delivery_method : null,
                'weight_gram'     => $request->integer('weight_gram') ?: null,
                'shipping'        => [
                    'gross'          => $request->input('shipping_gross'),
                    'courier_code'   => $request->input('shipping_courier_code'),
                    'service_code'   => $request->input('shipping_service_code'),
                    'service_name'   => $request->input('shipping_service_name'),
                    'provider'       => $request->input('shipping_provider'),
                    'package_length' => $request->input('package_length'),
                    'package_width'  => $request->input('package_width'),
                    'package_height' => $request->input('package_height'),
                ],
            ];
        }

        return view('erp.sales.orders.create', compact(
            'customers',
            'products',
            'warehouses',
            'draftQuotations',
            'quotation',
            'quotationId',
            'prefill'
        ));
    }

    public function edit($id)
    {
        $so = SalesOrder::with('items.product.units')->findOrFail($id);

        return view('erp.sales.orders.edit', [
            'so' => $so,
            'customers' => Customer::all(),
            'warehouses' => Warehouse::all(),
            'products' => Product::with('units')->get(),
        ]);
    }

    /**
     * Ganti Pesanan: form SO baru berisi salinan SO lama (yang sudah ada DP-nya).
     * Saat disimpan, store() memindahkan DP ke SO baru lalu mem-void SO lama
     * (SalesOrderReplacementService). Link bayar ikut baru.
     */
    public function replaceForm($id)
    {
        $old = SalesOrder::with(['items.product.units', 'customer'])->findOrFail($id);
        $replacement = app(\App\Modules\Sales\Services\SalesOrderReplacementService::class);
        if ($reason = $replacement->blocker($old)) {
            return back()->with('error', $reason);
        }

        // Salinan belum tersimpan: nomor & tanggal baru, penawaran dipindah oleh service.
        $draft = $old->replicate();
        $draft->order_number = null;
        $draft->order_date   = now()->toDateString();
        $draft->quotation_id = null;
        $draft->status       = SalesOrderStatus::DRAFT->value;
        $draft->setRelation('items', $old->items);
        $draft->setRelation('customer', $old->customer);

        $dpPaid = (float) \App\Models\CustomerPaymentAllocation::where('sales_order_id', $old->id)
            ->whereHas('payment', fn($q) => $q->where('status', 'posted'))
            ->sum('amount');

        return view('erp.sales.orders.replace', [
            'old'        => $old,
            'so'         => $draft,
            'dpPaid'     => $dpPaid,
            'customers'  => Customer::all(),
            'warehouses' => Warehouse::all(),
            'products'   => Product::with('units')->get(),
        ]);
    }

    public function createFromQuotation($quotationId)
    {
        $quotation = SalesQuotation::with('items.product')->findOrFail($quotationId);

        $customers = Customer::all();
        $warehouses = Warehouse::all();
        $products = Product::with('units')->get();

        return view('erp.sales.orders.create', compact(
            'quotation',
            'customers',
            'warehouses',
            'products'
        ));
    }

    public function store(Request $request)
    {
        // dd($request->all()); // Uncomment to debug form data
        $request->validate([
            'customer_id' => 'required_without:quotation_id|exists:customers,id',
            'warehouse_id' => 'required_without:quotation_id|exists:warehouses,id',
            'items' => 'required|array|min:1',
            'expense' => 'nullable|numeric',
        ]);

        $replacesId = $request->integer('replaces_sales_order_id') ?: null;
        if ($replacesId) {
            // Ganti Pesanan: SO baru + pindah DP + void SO lama dalam satu transaksi;
            // gagal di mana pun → batal semua & kembali ke form dengan isian utuh.
            try {
                return $this->storeTransaction($request, $replacesId);
            } catch (\Throwable $e) {
                return back()->withInput()->with('error', 'Gagal mengganti pesanan: ' . $e->getMessage());
            }
        }

        return $this->storeTransaction($request);
    }

    private function storeTransaction(Request $request, ?int $replacesId = null)
    {
        return DB::transaction(function () use ($request, $replacesId) {
            $date = $request->order_date ?? now()->toDateString();

            $customerId = $request->customer_id;
            $warehouseId = $request->warehouse_id;

            if ($request->filled('quotation_id')) {
                $exists = SalesOrder::where('quotation_id', $request->quotation_id)
                    ->whereNotIn('status', ['void', 'cancelled'])
                    ->exists();

                if ($exists) {
                    return redirect()
                        ->back()
                        ->with('error', 'Penawaran ini sudah pernah dibuat Sales Order.');
                }

                $quotation = SalesQuotation::findOrFail($request->quotation_id);
                $customerId = $quotation->customer_id;
                $warehouseId = $quotation->warehouse_id;
            }

            if (!$customerId) {
                throw new \Exception('Customer wajib dipilih.');
            }

            if (!$warehouseId) {
                throw new \Exception('Warehouse wajib dipilih.');
            }

            $customerPoNumber = trim((string) $request->customer_po_number) ?: null;

            $customerModel = Customer::find($customerId);
            if ($customerModel && $customerModel->is_marketplace && !$customerPoNumber) {
                throw new \Exception('No. Pesanan ' . $customerModel->name . ' wajib diisi (akan dipakai sebagai No. SO & Invoice).');
            }

            $deliveryMethod = $request->input('delivery_method', 'kurir');
            if (!array_key_exists($deliveryMethod, SalesOrder::DELIVERY_METHODS)) {
                $deliveryMethod = 'kurir';
            }
            // Tanggal pengambilan hanya relevan untuk Ambil di Toko.
            $pickupDate = $deliveryMethod === 'ambil_toko' ? ($request->input('pickup_date') ?: null) : null;

            $so = SalesOrder::create([
                'order_number' => NumberGeneratorService::forCustomer('SO', $customerId, $customerPoNumber),
                'customer_id' => $customerId,
                'customer_branch_id' => $this->cabangDariRequest($request, $customerId),
                'customer_po_number' => $customerPoNumber,
                'quotation_id' => $request->filled('quotation_id') ? $request->quotation_id : null,
                'warehouse_id' => $warehouseId,
                'delivery_method' => $deliveryMethod,
                'pickup_date' => $pickupDate,
                'order_date' => $date,
                'notes' => $request->notes,
                'status' => SalesOrderStatus::DRAFT->value,
                'grand_total' => 0 // Temporary
            ]);

            if ($request->filled('quotation_id')) {
                $quotation = SalesQuotation::findOrFail($request->quotation_id);
                $quotation->update([
                    'status' => 'converted',
                    'sales_order_id' => $so->id
                ]);
            }

            $subtotal = 0;
            $totalItemDiscount = 0;

            foreach ($request->items as $item) {
                if (empty($item['product_id'])) continue;

                $qty = (float) ($item['qty'] ?? 0);
                $unitPrice = clean_number($item['unit_price'] ?? 0);

                // Bulatkan ke rupiah penuh — hindari koma pada total akibat diskon persen.
                $lineSubtotal = round($qty * $unitPrice);

                $discountType = $item['discount_type'] ?? 'nominal';
                $discountValue = clean_number($item['discount_value'] ?? 0);

                if ($discountType == 'percent') {
                    $lineDiscount = round($lineSubtotal * ($discountValue / 100));
                } else {
                    // Diskon nominal = PER-UNIT (konsisten dgn SalesInvoiceService:111).
                    // Sebelumnya diperlakukan per-baris → total beda saat qty>1.
                    $lineDiscount = round($discountValue * $qty);
                }

                $lineTotal = $lineSubtotal - $lineDiscount;

                $unit = \App\Core\Inventory\ProductUnit::find($item['unit_id'] ?? null);

                SalesOrderItem::create([
                    'sales_order_id' => $so->id,
                    'product_id' => $item['product_id'],
                    'description' => trim((string) ($item['description'] ?? '')) ?: null,
                    'unit_id' => $unit?->id,
                    'unit_name' => $unit?->unit_name,
                    'conversion_to_base' => $unit?->conversion_to_base ?? 1,
                    'qty' => $qty,
                    'unit_price' => $unitPrice,
                    'discount_type' => $discountType,
                    'discount_value' => $discountValue,
                    'discount_per_unit' => $qty > 0 ? $lineDiscount / $qty : 0,
                    'net_unit_price' => $unitPrice - ($qty > 0 ? $lineDiscount / $qty : 0),
                    'line_subtotal' => $lineSubtotal,
                    'line_discount' => $lineDiscount,
                    'line_total' => $lineTotal,
                ]);

                $subtotal += $lineSubtotal;
                $totalItemDiscount += $lineDiscount;
            }

            $dpp = $subtotal - $totalItemDiscount;

            // GLOBAL
            $globalType = $request->global_discount_type ?? 'nominal';
            $globalValue = clean_number($request->global_discount_value ?? 0);

            if ($globalType === 'percent') {
                $globalDiscountAmount = round($dpp * ($globalValue / 100));
            } else {
                $globalDiscountAmount = round($globalValue);
            }

            $dpp = $dpp - $globalDiscountAmount;

            $ship = $this->resolveShipping($request, $deliveryMethod);
            $shipping = $ship['net'];
            $expense  = clean_number($request->selling_expense ?? 0);

            $ppnPercent = (float) ($request->ppn_percent ?? 0);
            $pphPercent = (float) ($request->pph_percent ?? 0);

            $ppnAmount = round($dpp * ($ppnPercent / 100));
            $pphAmount = round($dpp * ($pphPercent / 100));

            $grandTotal = round($dpp + $ppnAmount - $pphAmount + $shipping + $expense);

            $so->update([
                'subtotal' => $subtotal,
                'discount_total' => $totalItemDiscount,
                'global_discount_type' => $globalType,
                'global_discount_value' => $globalValue,
                'global_discount_amount' => $globalDiscountAmount,
                'shipping_cost'   => $shipping,
                'shipping_gross'  => $ship['gross'],
                'shipping_discount_type'  => $ship['disc_type'],
                'shipping_discount_value' => $ship['disc_value'],
                'shipping_courier_code'   => $ship['courier_code'],
                'shipping_service_code'   => $ship['service_code'],
                'shipping_service_name'   => $ship['service_name'],
                'shipping_provider'       => $ship['provider'] ?? null,
                'package_length'          => $ship['pkg_length'],
                'package_width'           => $ship['pkg_width'],
                'package_height'          => $ship['pkg_height'],
                'expense'         => $expense,
                'selling_expense' => $expense,
                'ppn_percent' => $ppnPercent,
                'ppn_amount' => $ppnAmount,
                'pph_percent' => $pphPercent,
                'pph_amount' => $pphAmount,
                'grand_total' => $grandTotal,
                'allow_backorder' => $request->boolean('allow_backorder'),
            ] + $this->minDpFromRequest($request) + $this->tempoFromRequest($request, $date)
              + $this->desainGambarFromRequest($request));

            if ($replacesId) {
                $old = SalesOrder::findOrFail($replacesId);
                $res = app(\App\Modules\Sales\Services\SalesOrderReplacementService::class)->replace($old, $so);
                $so->refresh();

                $fmt = fn($n) => 'Rp' . number_format($n, 0, ',', '.');
                $msg = "{$old->order_number} diganti {$so->order_number}. DP {$fmt($res['moved'])} dipindah ke SO baru";
                $sisa = round((float) $so->grand_total - (float) $so->paid_amount, 2);
                $msg .= $sisa > 0 ? "; sisa tagihan {$fmt($sisa)}." : '.';
                if ($res['to_balance'] > 0) {
                    $msg .= " Kelebihan DP {$fmt($res['to_balance'])} masuk Saldo Pelanggan.";
                }
                if (!empty($res['moved_production'])) {
                    $msg .= ' Order produksi ' . implode(', ', $res['moved_production']) . ' ikut dipindah ke SO baru.';
                }
                $redirect = redirect()->route('sales.orders.show', $so->id);
                if ($res['unfinished_production']) {
                    return $redirect->with('warning', $msg . ' Order produksi ' . implode(', ', $res['unfinished_production'])
                        . ' masih di SO lama (produknya tidak ada di SO baru / terlibat penggabungan) — bereskan manual.');
                }
                return $redirect->with('success', $msg);
            }

            $action = $request->input('_after_save', '');
            if (in_array($action, ['post', 'print'], true)) {
                try {
                    app(SalesOrderService::class)->confirm($so->id);
                } catch (\Exception $e) {
                    return redirect(list_url('sales.orders.index'))
                        ->with('error', 'Sales Order tersimpan sebagai draft. Gagal post: ' . $e->getMessage());
                }
            }

            if ($action === 'print') {
                return redirect()->route('sales.orders.print', $so->id);
            }

            return redirect(list_url('sales.orders.index'))
                ->with('success', $action === 'post' ? 'Sales Order berhasil disimpan & dipost.' : 'Sales Order berhasil disimpan sebagai draft.');
        });
    }

    public function update(Request $request, $id)
    {
        return DB::transaction(function () use ($request, $id) {
            $so = SalesOrder::findOrFail($id);

            // Update menghapus & membuat ulang item (ID baru). Pada SO yang sudah
            // dikonfirmasi hal ini me-reset qty_invoiced, meninggalkan reservasi stok
            // yatim, dan memutus link SalesInvoiceItem.sales_order_item_id. Karena itu
            // edit hanya diizinkan pada status draft — selain itu harus di-void dulu.
            if ($so->status !== SalesOrderStatus::DRAFT->value) {
                return back()->with('error', 'Sales Order yang sudah dikonfirmasi tidak dapat diedit. Lakukan Void terlebih dahulu bila ingin mengubah.');
            }

            $date = $request->order_date ?? now()->toDateString();

            $customerId = $request->customer_id;
            $warehouseId = $request->warehouse_id;

            if ($request->filled('quotation_id')) {
                $quotation = SalesQuotation::findOrFail($request->quotation_id);
                $customerId = $quotation->customer_id;
                $warehouseId = $quotation->warehouse_id;
            }

            $deliveryMethod = $request->input('delivery_method', $so->delivery_method ?? 'kurir');
            if (!array_key_exists($deliveryMethod, SalesOrder::DELIVERY_METHODS)) {
                $deliveryMethod = 'kurir';
            }
            // Tanggal pengambilan hanya relevan untuk Ambil di Toko.
            $pickupDate = $deliveryMethod === 'ambil_toko' ? ($request->input('pickup_date') ?: null) : null;

            $so->update([
                'customer_id' => $customerId,
                'customer_branch_id' => $this->cabangDariRequest($request, $customerId),
                'customer_po_number' => $request->customer_po_number,
                'quotation_id' => $request->filled('quotation_id') ? $request->quotation_id : null,
                'warehouse_id' => $warehouseId,
                'delivery_method' => $deliveryMethod,
                'pickup_date' => $pickupDate,
                'order_date' => $date,
                'notes' => $request->notes,
            ]);

            // Hapus items lama
            $so->items()->delete();

            $subtotal = 0;
            $totalItemDiscount = 0;

            foreach ($request->items as $item) {
                $qty = (float) ($item['qty'] ?? 0);
                $unitPrice = clean_number($item['unit_price'] ?? 0);

                // Bulatkan ke rupiah penuh — hindari koma pada total akibat diskon persen.
                $lineSubtotal = round($qty * $unitPrice);

                $discountType = $item['discount_type'] ?? 'nominal';
                $discountValue = clean_number($item['discount_value'] ?? 0);

                if ($discountType == 'percent') {
                    $lineDiscount = round($lineSubtotal * ($discountValue / 100));
                } else {
                    // Diskon nominal = PER-UNIT (konsisten dgn SalesInvoiceService:111).
                    // Sebelumnya diperlakukan per-baris → total beda saat qty>1.
                    $lineDiscount = round($discountValue * $qty);
                }

                $lineTotal = $lineSubtotal - $lineDiscount;

                $unit = \App\Core\Inventory\ProductUnit::find($item['unit_id'] ?? null);

                SalesOrderItem::create([
                    'sales_order_id' => $so->id,
                    'product_id' => $item['product_id'],
                    'description' => trim((string) ($item['description'] ?? '')) ?: null,
                    'unit_id' => $unit?->id,
                    'unit_name' => $unit?->unit_name,
                    'conversion_to_base' => $unit?->conversion_to_base ?? 1,
                    'qty' => $qty,
                    'unit_price' => $unitPrice,
                    'discount_type' => $discountType,
                    'discount_value' => $discountValue,
                    'discount_per_unit' => $qty > 0 ? $lineDiscount / $qty : 0,
                    'net_unit_price' => $unitPrice - ($qty > 0 ? $lineDiscount / $qty : 0),
                    'line_subtotal' => $lineSubtotal,
                    'line_discount' => $lineDiscount,
                    'line_total' => $lineTotal,
                ]);

                $subtotal += $lineSubtotal;
                $totalItemDiscount += $lineDiscount;
            }

            $dpp = $subtotal - $totalItemDiscount;

            // GLOBAL
            $globalType = $request->global_discount_type ?? 'nominal';
            $globalValue = clean_number($request->global_discount_value ?? 0);

            if ($globalType === 'percent') {
                $globalDiscountAmount = $dpp * ($globalValue / 100);
            } else {
                $globalDiscountAmount = $globalValue;
            }

            $dpp = $dpp - $globalDiscountAmount;

            $request->validate([
                'expense' => 'nullable|numeric',
            ]);

            $ship = $this->resolveShipping($request, $deliveryMethod);
            $shipping = $ship['net'];
            $expense  = clean_number($request->selling_expense ?? 0);

            $ppnPercent = (float) ($request->ppn_percent ?? 0);
            $pphPercent = (float) ($request->pph_percent ?? 0);

            $ppnAmount = $dpp * ($ppnPercent / 100);
            $pphAmount = $dpp * ($pphPercent / 100);

            $grandTotal = $dpp + $ppnAmount - $pphAmount + $shipping + $expense;

            $so->update([
                'subtotal' => $subtotal,
                'discount_total' => $totalItemDiscount,
                'global_discount_type' => $globalType,
                'global_discount_value' => $globalValue,
                'global_discount_amount' => $globalDiscountAmount,
                'shipping_cost'   => $shipping,
                'shipping_gross'  => $ship['gross'],
                'shipping_discount_type'  => $ship['disc_type'],
                'shipping_discount_value' => $ship['disc_value'],
                'shipping_courier_code'   => $ship['courier_code'],
                'shipping_service_code'   => $ship['service_code'],
                'shipping_service_name'   => $ship['service_name'],
                'shipping_provider'       => $ship['provider'] ?? null,
                'package_length'          => $ship['pkg_length'],
                'package_width'           => $ship['pkg_width'],
                'package_height'          => $ship['pkg_height'],
                'expense'         => $expense,
                'selling_expense' => $expense,
                'ppn_percent' => $ppnPercent,
                'ppn_amount' => $ppnAmount,
                'pph_percent' => $pphPercent,
                'pph_amount' => $pphAmount,
                'grand_total' => $grandTotal,
                'allow_backorder' => $request->boolean('allow_backorder'),
            ] + $this->minDpFromRequest($request) + $this->tempoFromRequest($request, $date)
              + $this->desainGambarFromRequest($request));

            $action = $request->input('_after_save', '');
            if (in_array($action, ['post', 'print'], true) && $so->status === SalesOrderStatus::DRAFT->value) {
                try {
                    app(SalesOrderService::class)->confirm($so->id);
                } catch (\Exception $e) {
                    return redirect(list_url('sales.orders.index'))
                        ->with('error', 'Sales Order tersimpan. Gagal post: ' . $e->getMessage());
                }
            }

            if ($action === 'print') {
                return redirect()->route('sales.orders.print', $so->id);
            }

            return redirect(list_url('sales.orders.index'))
                ->with('success', 'Sales Order berhasil diperbarui.');
        });
    }

    /**
     * Resolusi ongkir dari form embed: net = gross - diskon (otoritatif server).
     * Ambil di toko → semua 0/null.
     * @return array{gross:float, disc_type:string, disc_value:float, net:float, courier_code:?string, service_name:?string}
     */
    private function resolveShipping(Request $request, string $deliveryMethod): array
    {
        if ($deliveryMethod === 'ambil_toko') {
            return ['gross' => 0, 'disc_type' => 'nominal', 'disc_value' => 0, 'net' => 0, 'courier_code' => null, 'service_code' => null, 'service_name' => null,
                    'pkg_length' => null, 'pkg_width' => null, 'pkg_height' => null, 'pkg_weight' => null];
        }

        $gross    = clean_number($request->shipping_gross ?? $request->shipping_cost ?? 0);
        $discType = in_array($request->shipping_discount_type, ['nominal', 'percent'], true) ? $request->shipping_discount_type : 'nominal';
        $discVal  = clean_number($request->shipping_discount_value ?? 0);
        $discAmt  = $discType === 'percent' ? $gross * ($discVal / 100) : $discVal;
        $net      = max(0, $gross - $discAmt);
        $dim      = fn ($v) => ($v !== null && (float) clean_number($v) > 0) ? (float) clean_number($v) : null;

        return [
            'gross'        => $gross,
            'disc_type'    => $discType,
            'disc_value'   => $discVal,
            'net'          => $net,
            'courier_code' => ($request->shipping_courier_code ?: null),
            'service_code' => ($request->shipping_service_code ?: null),
            'service_name' => ($request->shipping_service_name ?: null),
            // Agregator pemilik tarif terpilih (kosong = kurir manual/tanpa API).
            'provider'     => ($request->shipping_provider ?: null),
            'pkg_length'   => $dim($request->package_length),
            'pkg_width'    => $dim($request->package_width),
            'pkg_height'   => $dim($request->package_height),
            // Berat yang dipakai saat cek ongkir ikut disimpan: kalau tidak, membuka form ini
            // lagi hanya memperlihatkan taksiran master produk, sementara ongkir yang sudah
            // tersimpan dihitung dari angka lain — dua angka yang tidak pernah bertemu.
            'pkg_weight'   => ($request->filled('weight_gram') && (int) clean_number($request->weight_gram) > 0)
                ? (int) clean_number($request->weight_gram)
                : null,
        ];
    }

    public function confirm($id)
    {
        app(SalesOrderService::class)->confirm($id);

        return redirect()->route('sales.orders.show', $id)
            ->with('success', 'Sales Order berhasil dipost');
    }

    /**
     * Antar ke halaman lacak pesanan milik pembeli (etalase web).
     *
     * Dulu tombol "Lacak" di Pemrosesan Pesanan menuju pelacakan Biteship, yang
     * buntu untuk pesanan berkurir Jubelio maupun marketplace — padahal justru
     * pesanan itulah yang paling sering dicek. Halaman pembeli sudah merangkum
     * semua: lini masa pesanan, resi, dan posisi paket, apa pun kurirnya.
     *
     * Token dibuat saat DIKLIK, bukan saat daftar dirender — satu halaman
     * Pemrosesan Pesanan memuat puluhan kartu, dan menyiapkan token untuk semua
     * berarti puluhan penulisan yang belum tentu terpakai.
     */
    public function publicTracking($id)
    {
        $order = SalesOrder::findOrFail($id);
        $order->ensurePublicToken();

        return redirect()->away($order->publicTrackUrl());
    }

    /**
     * Konfirmasi pengambilan barang di toko (Ambil di Toko).
     * Verifikasi booking code → terbit + post Surat Jalan (full sisa) → tandai diambil.
     */
    public function pickup(Request $request, $id, \App\Modules\Sales\Services\SalesDeliveryService $deliveryService)
    {
        $so = SalesOrder::findOrFail($id);

        if ($so->delivery_method !== 'ambil_toko') {
            return back()->with('error', 'SO ini bukan metode Ambil di Toko.');
        }
        if ($so->status !== SalesOrderStatus::CONFIRMED->value) {
            return back()->with('error', 'SO harus dikonfirmasi (post) dulu sebelum barang bisa diambil.');
        }
        if ($so->pickup_status === 'picked_up') {
            return back()->with('error', 'Barang SO ini sudah tercatat diambil.');
        }

        // Verifikasi booking code (staff memasukkan kode yang disebut customer).
        $input = strtoupper(trim((string) $request->input('pickup_code', '')));
        if ($input === '' || $input !== strtoupper((string) $so->pickup_code)) {
            return back()->with('error', 'Booking code tidak cocok. Periksa kembali kode yang diberikan customer.');
        }

        try {
            $delivery = DB::transaction(function () use ($so, $deliveryService) {
                $d = $deliveryService->createFromOrder($so, 'ambil_toko');
                if ($d) {
                    $deliveryService->post($d->id);
                }
                $so->update([
                    'pickup_status' => 'picked_up',
                    'picked_up_at'  => now(),
                ]);
                return $d;
            });
        } catch (\Throwable $e) {
            return back()->with('error', 'Gagal memproses pengambilan: ' . $e->getMessage());
        }

        if ($delivery) {
            return redirect()->route('sales.deliveries.show', $delivery->id)
                ->with('success', "Pengambilan dikonfirmasi. Surat Jalan {$delivery->delivery_number} terbit & diposting.");
        }

        return redirect()->route('sales.orders.show', $so->id)
            ->with('success', 'Pengambilan dikonfirmasi (barang sudah dikirim sebelumnya).');
    }

    /** Edit cepat Tanggal Pengambilan (Ambil di Toko) langsung dari halaman SO. */
    public function updatePickupDate(Request $request, $id)
    {
        $so = SalesOrder::findOrFail($id);

        if ($so->delivery_method !== 'ambil_toko') {
            return back()->with('error', 'SO ini bukan metode Ambil di Toko.');
        }

        $data = $request->validate([
            'pickup_date' => ['nullable', 'date'],
        ]);

        $so->update(['pickup_date' => $data['pickup_date'] ?: null]);

        return back()->with('success', 'Tanggal pengambilan diperbarui.');
    }

    /**
     * Edit cepat kurir & ongkir langsung dari halaman SO.
     *
     * Aman dilakukan pada SO yang sudah dikonfirmasi karena jurnal SO TIDAK
     * menyentuh ongkir (baru di-settle saat Faktur). Karena itu hanya diizinkan
     * selama SO belum punya Faktur (draft/posted) dan belum void. grand_total
     * dihitung ulang secara delta — ganti komponen ongkir lama dengan yang baru.
     */
    public function updateShipping(Request $request, $id)
    {
        $so = SalesOrder::findOrFail($id);

        if ($so->status === 'void') {
            return back()->with('error', 'SO sudah void — pengiriman tidak bisa diubah.');
        }

        // Hanya terkunci bila ada Faktur DIPOSTING (jurnal terbentuk). Faktur draft masih boleh diubah.
        $hasPostedInvoice = \App\Models\SalesInvoice::where('sales_order_id', $so->id)
            ->where('status', 'posted')
            ->exists();
        if ($hasPostedInvoice) {
            return back()->with('error', 'SO sudah difaktur (diposting) — kurir & ongkir tidak bisa diubah dari sini. Void faktur dulu bila perlu mengubah.');
        }

        // Metode pengiriman ikut boleh berganti di sini (termasuk Ambil di Toko ⇄ Kurir).
        // Yang berubah hanya jalur kirim & ongkir — item, reservasi stok, dan DP tidak
        // tersentuh, jadi tidak perlu lewat Edit SO yang khusus draft.
        $current = $so->delivery_method ?: 'kurir';
        $deliveryMethod = $request->input('delivery_method', $current);
        if (!array_key_exists($deliveryMethod, SalesOrder::DELIVERY_METHODS)) {
            $deliveryMethod = $current;
        }
        $gantiMetode = $deliveryMethod !== $current;

        // Barang sudah keluar → jalur kirimnya sudah terpakai, tidak ada yang bisa diatur ulang.
        if ($so->pickup_status === 'picked_up') {
            return back()->with('error', 'Pesanan sudah diambil pelanggan — pengiriman tidak bisa diubah lagi.');
        }
        if ($gantiMetode) {
            $adaSuratJalan = \App\Modules\Sales\Models\SalesDelivery::where('sales_order_id', $so->id)
                ->whereNotIn('status', ['void', 'cancelled'])
                ->exists();
            if ($adaSuratJalan) {
                return back()->with('error', 'Sudah ada Surat Jalan aktif — metode pengiriman tidak bisa diubah. Void surat jalannya dulu.');
            }
        }

        $ship = $this->resolveShipping($request, $deliveryMethod);

        // Recompute grand_total: buang ongkir lama, masukkan ongkir baru.
        $grandTotal = (float) $so->grand_total - (float) $so->shipping_cost + $ship['net'];

        $update = [
            'delivery_method'         => $deliveryMethod,
            'shipping_cost'           => $ship['net'],
            'shipping_gross'          => $ship['gross'],
            'shipping_discount_type'  => $ship['disc_type'],
            'shipping_discount_value' => $ship['disc_value'],
            'shipping_courier_code'   => $ship['courier_code'],
            'shipping_service_code'   => $ship['service_code'],
            'shipping_service_name'   => $ship['service_name'],
            'shipping_provider'       => $ship['provider'] ?? null,
            'package_length'          => $ship['pkg_length'],
            'package_width'           => $ship['pkg_width'],
            'package_height'          => $ship['pkg_height'],
            // Hasil timbang yang sudah ada tidak ditimpa nilai kosong dari form.
            'package_weight_gram'     => $ship['pkg_weight'] ?: $so->package_weight_gram,
            'grand_total'             => $grandTotal,
        ];

        if ($deliveryMethod === 'ambil_toko') {
            $update['pickup_date'] = $request->input('pickup_date') ?: null;
            // Booking code hanya untuk SO yang sudah di-post; SO draft dapat kodenya saat post.
            if ($so->status === SalesOrderStatus::CONFIRMED->value && empty($so->pickup_code)) {
                $update['pickup_code']   = app(SalesOrderService::class)->generatePickupCode();
                $update['pickup_status'] = 'pending';
            }
        } elseif ($gantiMetode) {
            // Pindah ke kurir → booking code & jadwal ambil tidak berlaku lagi.
            $update['pickup_code']   = null;
            $update['pickup_status'] = null;
            $update['pickup_date']   = null;
        }

        $so->update($update);

        // Sinkronkan faktur DRAFT (belum diposting) agar kurir/ongkir konsisten ke Surat Jalan nanti.
        $draftInvoices = \App\Models\SalesInvoice::where('sales_order_id', $so->id)
            ->where('status', 'draft')
            ->get();
        foreach ($draftInvoices as $inv) {
            $invGrand = (float) $inv->grand_total - (float) $inv->shipping_cost + $ship['net'];
            $inv->update([
                'delivery_method'         => $deliveryMethod,
                'shipping_cost'           => $ship['net'],
                'shipping_gross'          => $ship['gross'],
                'shipping_discount_type'  => $ship['disc_type'],
                'shipping_discount_value' => $ship['disc_value'],
                'shipping_courier_code'   => $ship['courier_code'],
                'shipping_service_code'   => $ship['service_code'],
                'shipping_service_name'   => $ship['service_name'],
                'shipping_provider'       => $ship['provider'] ?? null,
                'package_length'          => $ship['pkg_length'],
                'package_width'           => $ship['pkg_width'],
                'package_height'          => $ship['pkg_height'],
                'grand_total'             => $invGrand,
            ]);
        }

        $pesan = 'Kurir & ongkir berhasil diperbarui.';
        if ($gantiMetode) {
            $pesan = 'Metode pengiriman diubah ke ' . ($so->deliveryMethodLabel()) . '.';
            if ($deliveryMethod === 'ambil_toko' && $so->pickup_code) {
                $pesan .= ' Booking code: ' . $so->pickup_code . '.';
            }
        }

        return back()->with('success', $pesan);
    }

    /**
     * Hapus SO yang masih draft. SO yang sudah di-POST (confirmed) tidak boleh
     * dihapus — gunakan Void agar jejak akuntansi tetap terjaga.
     */
    public function destroy($id)
    {
        $so = SalesOrder::findOrFail($id);

        if ($so->status !== 'draft') {
            return back()->with('error', 'Hanya SO draft yang bisa dihapus. SO yang sudah di-POST gunakan Void.');
        }

        // ── Guard defensif: tolak hapus bila (entah bagaimana) sudah ada dokumen turunan ──
        $activeInvoice = \App\Models\SalesInvoice::where('sales_order_id', $so->id)
            ->whereNotIn('status', ['void', 'cancelled'])
            ->first();
        if ($activeInvoice) {
            return back()->with('error', "SO tidak bisa dihapus: masih ada Invoice {$activeInvoice->invoice_number} aktif.");
        }

        $activeDelivery = \App\Modules\Sales\Models\SalesDelivery::where('sales_order_id', $so->id)
            ->whereNotIn('status', ['void', 'cancelled'])
            ->first();
        if ($activeDelivery) {
            return back()->with('error', "SO tidak bisa dihapus: masih ada Surat Jalan {$activeDelivery->delivery_number} aktif.");
        }

        $activePayment = \App\Models\CustomerPaymentAllocation::where('sales_order_id', $so->id)
            ->whereHas('payment', fn($q) => $q->where('status', 'posted'))
            ->with('payment')
            ->first();
        if ($activePayment) {
            $payNum = $activePayment->payment->payment_number ?? '#' . $activePayment->customer_payment_id;
            return back()->with('error', "SO tidak bisa dihapus: masih ada Payment {$payNum} aktif.");
        }

        $orderNumber = $so->order_number;

        DB::transaction(function () use ($so) {
            // Lepas reservasi stok (draft normalnya belum ada, tapi aman bila ada).
            \App\Core\Inventory\StockReservation::where('sales_order_id', $so->id)
                ->update(['status' => 'cancelled']);
            // Mass-update di atas tidak memicu observer reservasi → tandai manual agar
            // "stok Jubelio" (= fisik − dipesan non-MP) bertambah lagi setelah reservasi lepas.
            $this->flagJubelioStockPending($so->id);

            // Batalkan PO produksi auto-preorder yang masih draft.
            $this->cancelAutoPreorderProductions($so);

            // Kembalikan Quotation sumber ke draft agar bisa di-convert ulang.
            if ($so->quotation_id) {
                $stillReferenced = SalesOrder::where('quotation_id', $so->quotation_id)
                    ->whereNotIn('status', ['void', 'cancelled'])
                    ->where('id', '!=', $so->id)
                    ->exists();
                if (!$stillReferenced) {
                    SalesQuotation::where('id', $so->quotation_id)
                        ->where('status', 'converted')
                        ->update(['status' => 'draft']);
                }
            }

            // Hapus child records lalu SO (items cascade, advances tanpa FK → hapus manual).
            $so->advances()->delete();
            $so->delete();
        });

        return redirect()->route('sales.orders.index')
            ->with('success', "SO {$orderNumber} berhasil dihapus");
    }

    public function void($id)
    {
        $so = SalesOrder::findOrFail($id);
        $service = app(SalesOrderService::class);

        // Dependency checks: tolak void bila masih ada dokumen turunan aktif.
        if ($blocker = $service->voidBlocker($so)) {
            return back()->with('error', $blocker);
        }

        $gagalBatal = $service->voidConfirmed($so);

        // Produksi yang tidak bisa dibatalkan HARUS disebut. Kalau cuma masuk log, barangnya
        // tetap dibuat tanpa ada yang tahu, lalu muncul sebagai stok tak terjelaskan berminggu
        // kemudian — persis cara deadstock selama ini terbentuk.
        if ($gagalBatal) {
            return back()->with('warning', 'SO berhasil di-void, tetapi order produksi '
                . implode(', ', $gagalBatal) . ' sudah dikerjakan sehingga tidak bisa dibatalkan. '
                . 'Barangnya tetap akan jadi dan masuk stok.');
        }

        return back()->with('success', 'SO berhasil di-void');
    }

    /** Lihat SalesOrderService::flagJubelioStockPending(). */
    private function flagJubelioStockPending(int $salesOrderId): void
    {
        app(SalesOrderService::class)->flagJubelioStockPending($salesOrderId);
    }

    /** Lihat SalesOrderService::cancelAutoPreorderProductions(). */
    private function cancelAutoPreorderProductions(SalesOrder $so): array
    {
        return app(SalesOrderService::class)->cancelAutoPreorderProductions($so);
    }

    public function print($id)
    {
        $order = SalesOrder::with(['customer', 'warehouse', 'items.product', 'advances'])->findOrFail($id);

        if ($order->status === 'void') {
            return redirect()->route('sales.orders.show', $order->id)
                ->with('error', 'Sales Order sudah di-void dan tidak boleh dicetak.');
        }

        $this->ensurePaymentLink($order);
        $profile = \App\Models\BusinessProfile::instance()->load('bankAccounts');

        return view('erp.sales.orders.print', compact('order', 'profile'));
    }

    /** Label pengiriman TANPA resi langsung dari SO (untuk order yang belum punya Surat Jalan). */
    public function printLabel($id)
    {
        $order = SalesOrder::with(['customer', 'warehouse', 'items.product'])->findOrFail($id);

        if (($order->delivery_method ?? 'kurir') === 'ambil_toko') {
            return redirect()->route('sales.orders.show', $order->id)
                ->with('error', 'Metode Ambil di Toko tidak perlu label pengiriman.');
        }

        $warehouse = $order->warehouse ?: Warehouse::find($order->warehouse_id);
        $profile   = \App\Models\BusinessProfile::instance();
        $customer  = $order->tujuan();

        $origin = [
            'name'    => $warehouse?->contact_name ?: $profile->name,
            'phone'   => $warehouse?->contact_phone ?: ($profile->phone ?: $profile->whatsapp),
            'address' => $warehouse
                ? collect([$warehouse->address, $warehouse->city, $warehouse->province, $warehouse->postal_code])->filter()->implode(', ')
                : collect([$profile->address, $profile->city, $profile->province, $profile->postal_code])->filter()->implode(', '),
        ];
        // Tujuan label = tujuan dokumen: cabang bila dipilih, kalau tidak induk.
        // Perakit alamatnya pun satu (CustomerBranch::fullAddress) supaya label
        // dan nota tidak pelan-pelan berbeda formatnya.
        $dest = [
            'name'    => $customer?->name ?: '-',
            'phone'   => $customer?->nomorPengiriman() ?: '-',
            'address' => $customer?->fullAddress() ?: '-',
        ];

        return view('erp.sales.orders.label', compact('order', 'origin', 'dest'));
    }

    /**
     * Pastikan SO punya link pembayaran Midtrans aktif (untuk QR di Print SO).
     * Untuk SO draft & confirmed yang belum lunas — draft sengaja ikut karena pesanan
     * boleh dikirim ke pembeli selagi draft (stok baru ditahan setelah DP masuk).
     * Cuma insert lokal (tanpa panggil API), idempotent (reuse link yang masih aktif).
     * Tidak boleh menggagalkan proses cetak.
     */
    private function ensurePaymentLink(SalesOrder $order): void
    {
        $remaining = $order->sisaTagihan();
        if (! in_array($order->status, ['draft', 'confirmed'], true) || $remaining <= 0) {
            return;
        }
        try {
            app(\App\Modules\Payment\Services\PaymentLinkService::class)
                ->getOrCreateForSalesOrder($order, auth()->id());
        } catch (\Throwable $e) {
            // Abaikan — kalau gagal, Print SO tetap tampil tanpa QR.
        }
    }

    /** Cetak banyak SO sekaligus dalam 1 halaman (page-break per dokumen). */
    public function printBulk(Request $request)
    {
        $ids = collect(explode(',', (string) $request->query('ids')))
            ->map(fn ($v) => (int) trim($v))->filter()->unique()->values();

        if ($ids->isEmpty()) {
            return redirect()->route('sales.orders.index')->with('error', 'Tidak ada pesanan yang dipilih untuk dicetak.');
        }

        $orders = SalesOrder::with(['customer', 'warehouse', 'items.product', 'advances'])
            ->whereIn('id', $ids)
            ->where('status', '!=', 'void')
            ->get()
            ->sortBy(fn ($o) => $ids->search($o->id))
            ->values();

        if ($orders->isEmpty()) {
            return redirect()->route('sales.orders.index')->with('error', 'Pesanan terpilih tidak dapat dicetak.');
        }

        $profile  = \App\Models\BusinessProfile::instance()->load('bankAccounts');
        $indexUrl = url()->previous() ?: route('sales.orders.index');

        return view('erp.sales.orders.print-bulk', compact('orders', 'profile', 'indexUrl'));
    }

    public function downloadPdf($id, \App\Modules\Sales\Services\SalesOrderPdfService $pdfService)
    {
        $order = SalesOrder::findOrFail($id);

        if ($order->status === 'void') {
            return redirect()->route('sales.orders.show', $order->id)
                ->with('error', 'Sales Order sudah di-void dan tidak boleh dicetak.');
        }

        $pdf = $pdfService->render($order);

        return response($pdf, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $pdfService->filename($order) . '"',
        ]);
    }

    /**
     * Nyalakan/matikan kesepakatan keep stock dari halaman SO.
     *
     * Ada di halaman lihat (bukan hanya form) karena kesepakatannya sering lahir
     * belakangan: pembeli menelepon setelah tautan dikirim dan pembayarannya tertahan
     * karena stok kurang. SO yang sudah dikonfirmasi tidak bisa diedit lewat form, jadi
     * tanpa ini satu-satunya jalan adalah void — terlalu mahal untuk satu centang.
     */
    public function updateBackorder(Request $request, $id)
    {
        $so = SalesOrder::findOrFail($id);

        if (in_array($so->status, ['void', 'cancelled'], true)) {
            return back()->with('error', 'Sales Order ini sudah dibatalkan.');
        }

        $so->allow_backorder = $request->boolean('allow_backorder');
        $so->save();

        return back()->with('success', $so->allow_backorder
            ? 'Kesepakatan keep stock diaktifkan — pembayaran tetap diterima walau stok kurang.'
            : 'Kesepakatan keep stock dimatikan — pembayaran ditolak bila stok tidak cukup.');
    }

    /**
     * Nyalakan/matikan kesepakatan tempo dari halaman SO — alasannya sama dengan keep stock:
     * kesepakatan tempo sering lahir setelah SO dikonfirmasi, dan SO terkonfirmasi tidak bisa
     * diedit lewat form.
     *
     * Jatuh tempo dihitung dari TANGGAL SO, bukan hari ini, supaya angkanya sama dengan yang
     * muncul di form dan tidak bergeser hanya karena disepakatinya belakangan.
     */
    /**
     * Centang "Desain gambar oleh Admin Desain" + brief dari halaman SO — SO yang sudah
     * dikonfirmasi tidak bisa diedit lewat form, padahal keputusan menyerahkan desain sering
     * lahir setelah pesanan jadi. Dilepas = kartu desain yang masih terbuka ikut batal.
     */
    public function updateDesainGambar(Request $request, $id)
    {
        $so = SalesOrder::findOrFail($id);

        if (in_array($so->status, ['void', 'cancelled'], true)) {
            return back()->with('error', 'Sales Order ini sudah dibatalkan.');
        }

        $so->fill($this->desainGambarFromRequest($request))->save();

        return back()->with('success', $so->desain_gambar
            ? 'Desain gambar diserahkan ke Admin Desain — kartunya muncul setelah pembeli membayar (atau SO tempo).'
            : 'Desain gambar tidak lagi diserahkan ke Admin Desain.');
    }

    /** Ambil ulang rincian potongan marketplace pesanan ini dari Jubelio (hanya membaca Jubelio). */
    public function ambilBiayaMarketplace($id)
    {
        $so = SalesOrder::findOrFail($id);

        // Pesanan Shopee: langsung dari Shopee (angka Seller Centre + penyesuaian retur).
        $shopee = app(\App\Modules\Marketplace\Shopee\Services\ShopeeRincianDanaService::class);
        if (\App\Modules\Marketplace\Shopee\Services\ShopeeRincianDanaService::orderSn($so) && $shopee->toko()) {
            try {
                $row = $shopee->ambil($so);
            } catch (\Throwable $e) {
                return back()->with('error', 'Gagal menghubungi Shopee: ' . $e->getMessage());
            }

            return $row
                ? back()->with('success', 'Rincian potongan diambil dari Shopee' . ($row->final ? '.' : ' (pesanan belum selesai — angka masih bisa berubah).'))
                : back()->with('error', 'Shopee belum membawa rincian dana untuk pesanan ini.');
        }

        $link = \App\Modules\Marketplace\Jubelio\Models\JubelioOrderLink::where('sales_order_id', $so->id)->first();
        if (!$link) {
            return back()->with('error', 'Pesanan ini tidak tertaut ke Jubelio.');
        }

        $ok = app(\App\Modules\Marketplace\Jubelio\Services\JubelioOrderSyncService::class)->ambilRincianBiaya($link);

        return back()->with($ok ? 'success' : 'error', $ok
            ? 'Rincian potongan marketplace diambil ulang dari Jubelio.'
            : 'Gagal menghubungi Jubelio. Coba lagi nanti.');
    }

    public function updateTempo(Request $request, $id)
    {
        $so = SalesOrder::findOrFail($id);

        if (in_array($so->status, ['void', 'cancelled'], true)) {
            return back()->with('error', 'Sales Order ini sudah dibatalkan.');
        }

        $so->fill($this->tempoFromRequest($request, $so->order_date))->save();

        if (! $so->is_tempo) {
            return back()->with('success', 'Kesepakatan tempo dimatikan — pesanan kembali menunggu pembayaran.');
        }

        return back()->with('success', $so->tempo_due_date
            ? 'Kesepakatan tempo aktif — jatuh tempo ' . $so->tempo_due_date->format('d/m/Y') . '.'
            : 'Kesepakatan tempo aktif tanpa batas waktu.');
    }

    public function updateNotes(Request $request, $id)
    {
        $request->validate(['notes' => 'nullable|string|max:2000']);

        $so = SalesOrder::findOrFail($id);
        $so->notes = $request->notes;
        $so->save();

        return response()->json(['success' => true]);
    }


    public function showApi($id)
    {
        // Load DUA relasi bundle: bundleComponents (tabel bundle_components, qty)
        // dan bundleItems (tabel product_bundles, qty_required) — data bisa ada di salah satunya.
        $so = SalesOrder::with([
            'customer',
            'items.product.bundleComponents.componentProduct',
            'items.product.bundleItems.componentProduct',
        ])->findOrFail($id);

        $items = [];
        foreach ($so->items as $item) {
            // 🔥 HITUNG SISA QTY (ERP STANDARD)
            $qtyInvoiced = \App\Models\SalesInvoiceItem::whereHas('invoice', function ($q) use ($so) {
                $q->where('sales_order_id', $so->id)
                  ->where('status', 'posted');
            })
            ->where('sales_order_item_id', $item->id)
            ->sum('qty');

            $remainingQty = (float)($item->qty - $qtyInvoiced);

            if ($remainingQty <= 0) continue; // Skip if fully invoiced

            $product = $item->product;

            $row = [
                'id' => $item->id, // legacy
                'sales_order_item_id' => $item->id, // 🔥 MANDATORY FOR INVOICE MAPPING
                'product_id' => $product->id,
                'sku' => $product->sku ?? '-',
                'name' => $product->name ?? '-',
                'description' => $item->description ?? $product->name ?? '-',
                'qty' => $remainingQty,
                'price' => (float)($item->unit_price ?? $item->price ?? 0),
                'discount_type' => $item->discount_type ?? 'percent',
                'discount_value' => (float)($item->discount_value ?? 0),
                'type' => $product->type,
                'is_bundle_component' => false,
                'components' => []
            ];

            if ($product->type === 'bundle') {
                // Prioritas: bundle_components (kolom qty). Fallback: product_bundles (kolom qty_required).
                $bundleRows = $product->bundleComponents->isNotEmpty()
                    ? $product->bundleComponents
                    : $product->bundleItems;

                foreach ($bundleRows as $bundle) {
                    $component = $bundle->componentProduct;
                    if (!$component) continue;
                    // BundleComponent pakai 'qty', ProductBundle pakai 'qty_required'.
                    $perBundle = (float) ($bundle->qty_required ?? $bundle->qty ?? 0);
                    $row['components'][] = [
                        'product_id'   => $component->id,
                        'sku'          => $component->sku ?? '-',
                        'name'         => $component->name ?? '-',
                        'qty_required' => $perBundle,
                        'qty'          => $perBundle * $remainingQty,
                    ];
                }
            }

            $items[] = $row;
        }

        return response()->json([
            'id' => $so->id,
            'customer_id' => $so->customer_id,
            'customer_name' => $so->customer->name,
            'warehouse_id' => $so->warehouse_id,
            'delivery_method' => $so->delivery_method ?? 'kurir',
            'customer_po_number' => $so->customer_po_number,
            'global_discount_type' => $so->global_discount_type ?? 'nominal',
            'global_discount_value' => (float)($so->global_discount_value ?? 0),
            'shipping_cost' => (float)($so->shipping_cost ?? 0),
            'shipping_gross' => (float)($so->shipping_gross ?? 0),
            'shipping_discount_type' => $so->shipping_discount_type ?? 'nominal',
            'shipping_discount_value' => (float)($so->shipping_discount_value ?? 0),
            'shipping_courier_code' => $so->shipping_courier_code,
            'shipping_service_code' => $so->shipping_service_code,
            'shipping_service_name' => $so->shipping_service_name,
            'shipping_provider' => $so->shipping_provider,
            'package_length' => $so->package_length,
            'package_width'  => $so->package_width,
            'package_height' => $so->package_height,
            'expense' => (float)($so->expense ?? 0),
            'ppn_percent' => (float)($so->ppn_percent ?? 0),
            'advance' => (float) $so->getTotalAdvancePaid(),
            'delivery' => $so->deliveries->first(),
            'items' => $items
        ]);
    }

}
