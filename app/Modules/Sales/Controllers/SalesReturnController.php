<?php

namespace App\Modules\Sales\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\SalesInvoice;
use App\Models\Customer;
use App\DTO\SalesReturnDTO;
use App\Modules\Sales\Services\SalesReturnService;
use App\Modules\Sales\Services\CustomerCreditPaymentService;
use App\Modules\Sales\Models\SalesReturn;
use App\Core\Accounting\Account;
use App\Enums\AccountCodeEnum;
use Illuminate\Support\Facades\DB;

class SalesReturnController extends Controller
{
    /**
     * Batas baris daftar dokumen (faktur/SO) per permintaan. Tiap baris membawa item + surat
     * jalan + komponen bundle; pelanggan marketplace punya ribuan faktur (Shopee 7.685 per
     * 22/9/26 → 198 MB, 31 dtk, tembus memory_limit 128M). Dokumen lama dicari lewat `?q=`.
     */
    private const DOC_LIST_LIMIT = 50;

    public function index(Request $request)
    {
        $search = trim((string) $request->get('search', ''));
        $status = $request->get('status');

        /*
         * TANPA tab tahap. Halaman ini riwayat, bukan antrean kerja: pekerjaannya
         * sendiri — mengisi kasus, membanding, menyelesaikan — pindah seluruhnya ke
         * Pemrosesan Pesanan > Retur supaya CS tidak perlu tahu dokumen retur itu
         * tinggal di modul mana.
         */
        $returns = SalesReturn::with(['customer', 'invoice', 'salesOrder'])
            ->withCount(['items as repair_items_count' => fn($q) => $q->where('condition', 'repair')])
            ->when($status !== null && $status !== '', fn($q) => $q->where('status', $status))
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($sub) use ($search) {
                    // Nomor retur marketplace ikut dicari: paket retur fisik datang membawa
                    // nomor itu, bukan nomor pesanan — itulah yang diketik orang gudang.
                    $sub->where('return_number', 'like', "%{$search}%")
                        ->orWhere('external_return_number', 'like', "%{$search}%")
                        ->orWhereHas('customer', fn($c) => $c->where('name', 'like', "%{$search}%"))
                        ->orWhereHas('invoice', fn($i) => $i->where('invoice_number', 'like', "%{$search}%"))
                        ->orWhereHas('salesOrder', fn($s) => $s->where('order_number', 'like', "%{$search}%"));
                });
            })
            ->latest('return_date')
            ->latest('id')
            ->paginate(per_page_size())
            ->withQueryString();

        // Status pengajuan retur di Shopee (salinan shopee:tarik-retur, 15 menit sekali)
        // supaya terlihat mana yang masih bisa dibanding dan sampai kapan.
        // Banyak retur hanya menempel ke faktur (sales_order_id kosong) — nomor faktur
        // marketplace juga "SP-<order_sn>".
        $snRetur = $returns->getCollection()
            ->map(fn($r) => $r->orderSnShopee())
            ->filter()->unique()->values();
        $shopee = $snRetur->isEmpty() ? collect() : \App\Modules\Marketplace\Shopee\Models\ShopeeReturn::whereIn('order_sn', $snRetur)
            ->where('env', 'live')->get()->groupBy('order_sn')
            ->map(fn($list) => \App\Modules\Marketplace\Shopee\Models\ShopeeReturn::ringkasan($list));

        return view('erp.sales.returns.index', compact('returns', 'shopee'));
    }

    /**
     * Form retur baru. Bisa dibuka polos, atau SUDAH TERISI lewat `?sales_order_id=`
     * / `?invoice_id=` — dipakai tombol "+ Buat Retur" di Pemrosesan Pesanan > Retur.
     *
     * Kartu di sana sudah memegang pelanggan dan fakturnya; menyuruh CS mengetik ulang
     * keduanya di layar berikutnya cuma undangan salah pilih dokumen — pelanggan
     * marketplace punya ribuan faktur yang nomornya mirip satu sama lain.
     */
    public function create(Request $request)
    {
        $customers = Customer::orderBy('name')->get(['id', 'name']);

        return view('erp.sales.returns.create', [
            'customers'    => $customers,
            'cashAccounts' => $this->cashAccounts(),
            'prefill'      => $this->prefill($request),
            'akunJurnal'   => $this->akunJurnal(),
        ]);
    }

    /**
     * Pelanggan + faktur yang dipakai mengisi form retur di muka.
     *
     * Retur SELALU atas faktur — sejak faktur terbit saat pengiriman, barang yang pernah
     * keluar pasti punya faktur. Karena itu `sales_order_id` pun diterjemahkan ke faktur
     * terakhirnya yang tidak void; kalau pesanan itu belum berfaktur, tak ada yang bisa
     * diretur dan form dibuka polos seperti biasa.
     *
     * @return array{customer_id:int, invoice_id:int, customer:array, invoice:array}|null
     */
    private function prefill(Request $request): ?array
    {
        $invoiceId = (int) $request->get('invoice_id');
        $soId      = (int) $request->get('sales_order_id');

        if (!$invoiceId && !$soId) {
            return null;
        }

        $invoice = SalesInvoice::query()
            // marketplace_hold_name itu accessor (menengok MarketplaceConfig), bukan kolom.
            ->with('customer:id,name,is_marketplace')
            ->whereNotIn('status', ['void', 'cancelled'])
            ->when($invoiceId, fn ($q) => $q->where('id', $invoiceId))
            ->when(!$invoiceId, fn ($q) => $q->where('sales_order_id', $soId))
            ->latest('id')
            ->first();

        if (!$invoice || !$invoice->customer_id) {
            return null;
        }

        return [
            'customer_id' => $invoice->customer_id,
            'invoice_id'  => $invoice->id,
            'customer'    => [
                'name'                  => $invoice->customer->name ?? '',
                'is_marketplace'        => (bool) ($invoice->customer->is_marketplace ?? false),
                'marketplace_hold_name' => $invoice->customer->marketplace_hold_name ?? '',
            ],
            'invoice'     => ['invoice_number' => $invoice->invoice_number],
        ];
    }

    /**
     * Baris jurnal dana yang diketik sendiri, dibersihkan dari baris kosong.
     *
     * NULL bila tak ada satu pun baris terisi — itulah tanda "pakai hitungan sistem".
     * Tanpa pembedaan ini, form yang dibuka lalu disimpan apa adanya akan mengirim
     * deretan baris kosong dan diam-diam mematikan jurnal otomatisnya.
     *
     * @return array<int,array{account_id:int,debit:float,credit:float,memo:?string}>|null
     */
    private function barisJurnal(Request $request): ?array
    {
        $baris = collect($request->input('journal', []))
            ->map(fn ($r) => [
                'account_id' => (int) ($r['account_id'] ?? 0),
                'debit'      => (float) clean_number($r['debit'] ?? 0),
                'credit'     => (float) clean_number($r['credit'] ?? 0),
                'memo'       => trim((string) ($r['memo'] ?? '')) ?: null,
            ])
            ->filter(fn ($r) => $r['account_id'] > 0 && ($r['debit'] > 0 || $r['credit'] > 0))
            ->values()
            ->all();

        return $baris ?: null;
    }

    /**
     * Baris satu blok jurnal (`jurnal[pembalikan][..]` / `jurnal[penyelesaian][..]`).
     * NULL bila bloknya tidak dikirim sama sekali; array kosong bila dikirim tanpa baris terisi.
     */
    private function barisBlok(Request $request, string $blok): ?array
    {
        if (!$request->boolean('tiga_blok') || !$request->has("jurnal_ada.{$blok}")) {
            return null;
        }

        return collect($request->input("jurnal.{$blok}", []))
            ->map(fn ($r) => [
                'account_id' => (int) ($r['account_id'] ?? 0),
                'debit'      => (float) clean_number($r['debit'] ?? 0),
                'credit'     => (float) clean_number($r['credit'] ?? 0),
                'memo'       => trim((string) ($r['memo'] ?? '')) ?: null,
            ])
            ->filter(fn ($r) => $r['account_id'] > 0 && ($r['debit'] > 0 || $r['credit'] > 0))
            ->values()
            ->all();
    }

    /**
     * API: isi bawaan blok Pembalikan & Penyelesaian — SATU sumber hitungan untuk form,
     * posting dari daftar, dan tes (SalesReturnService::jurnalBawaan).
     */
    public function jurnalBawaan(Request $request, SalesReturnService $svc)
    {
        $request->validate([
            'invoice_id'        => 'required|exists:sales_invoices,id',
            'items'             => 'nullable|array',
            'return_type'       => 'nullable|string',
            'appeal_result'     => 'nullable|in:' . implode(',', array_keys(SalesReturn::APPEAL_RESULTS)),
            'refund_target'     => 'nullable|in:' . implode(',', array_keys(SalesReturn::REFUND_TARGETS)),
            'refund_account_id' => 'nullable|exists:accounts,id',
            'dibalik'           => 'nullable|numeric|min:0',
        ]);

        $inv = SalesInvoice::with('items', 'customer')->findOrFail($request->invoice_id);

        return response()->json($svc->jurnalBawaan(
            $inv,
            (array) $request->input('items', []),
            $request->return_type ?: null,
            $request->appeal_result ?: null,
            $request->refund_target ?: null,
            $request->refund_account_id ? (int) $request->refund_account_id : null,
            $request->filled('dibalik') ? (float) $request->dibalik : null,
        ));
    }

    /**
     * Akun yang boleh dipakai saat jurnal dana retur ditulis tangan.
     *
     * Akun induk (control account) sengaja tidak ikut: menjurnal ke sana membuat saldo
     * anaknya tak pernah berjumlah sama dengan induknya, dan laporan berhenti bisa
     * ditelusuri. Selebihnya dibiarkan terbuka — yang menjaga kewarasan angkanya adalah
     * syarat seimbang saat posting, bukan daftar akun yang dipersempit.
     */
    private function akunJurnal()
    {
        return Account::where('is_active', true)
            ->where(fn ($q) => $q->whereNull('is_control_account')->orWhere('is_control_account', false))
            ->orderBy('code')
            ->get(['id', 'code', 'name']);
    }

    /** Akun kas/bank yang boleh jadi sumber pengembalian dana tunai. */
    private function cashAccounts()
    {
        return Account::where('is_cash_account', true)
            ->where('is_active', true)
            ->orderBy('code')
            ->get(['id', 'code', 'name']);
    }

    public function edit($id)
    {
        $return = SalesReturn::with(['items.product', 'customer', 'invoice.items.product', 'salesOrder.items.product'])->findOrFail($id);
        
        if ($return->status !== 'draft') {
            return redirect(list_url('sales.returns.index'))->with('error', 'Hanya retur draf yang dapat diedit.');
        }

        // Retur lama yang masih menempel ke SO padahal SO-nya sudah berfaktur → tawarkan pindah.
        $pindahFaktur = $return->sales_order_id && !$return->invoice_id
            ? app(SalesReturnService::class)->fakturUntukReturSO($return)
            : null;

        $customers = Customer::orderBy('name')->get(['id', 'name']);
        return view('erp.sales.returns.create', [
            'customers'    => $customers,
            'return'       => $return,
            'pindahFaktur' => $pindahFaktur,
            'kirimBalik'   => $this->kirimBalikShopee($return),
            'cashAccounts' => $this->cashAccounts(),
            'akunJurnal'   => $this->akunJurnal(),
        ]);
    }

    /**
     * API: Get confirmed/closed SOs belonging to a customer.
     *
     * Dengan `?id=` hanya SATU SO yang dikembalikan dan seluruh saringan kelayakan dilewati.
     * Dipakai saat MEMBUKA draft retur: dokumennya sudah terpilih, jadi menarik seluruh daftar
     * pesanan pelanggan cuma untuk mencari satu baris itu pemborosan — untuk pelanggan
     * marketplace (ribuan pesanan, item + surat jalan ikut di-eager-load) halamannya jadi
     * menggantung lama di "Memuat Sales Order...". Saringan dilewati karena dokumennya memang
     * sudah melekat pada retur itu; menyaringnya lagi malah bisa membuatnya hilang.
     */
    public function getSalesOrders(Request $request)
    {
        $customerId = $request->get('customer_id');
        $onlyId     = $request->get('id');
        $search     = trim((string) $request->get('q', ''));

        $orders = \App\Modules\Sales\Models\SalesOrder::query()
            ->with(['items.product', 'deliveries.items']) // Eager load SJ items for COGS calculation
            ->where('customer_id', $customerId)
            ->when($onlyId, fn ($q) => $q->whereKey($onlyId))
            ->unless($onlyId, function ($q) {
                // 1. Harus punya SJ (Pengiriman) yang sudah posted
                $q->whereHas('deliveries', function ($d) {
                    $d->where('status', 'posted');
                })
                // 2. Harus sudah lunas (Uang Muka / Payment penuh)
                ->whereRaw('COALESCE(paid_amount, 0) >= grand_total')
                // 3. Menghindari double retur (hanya retur yang sudah POSTED yang memblokir;
                //    draft tidak diblokir agar SO-nya tetap muncul saat draft retur diedit —
                //    selaras dengan getInvoices()).
                ->whereDoesntHave('returns', fn ($r) => $r->where('status', 'posted'))
                ->when($search, fn ($q) => $q->where('order_number', 'like', '%' . $search . '%'))
                ->limit(self::DOC_LIST_LIMIT);
            })
            ->latest('order_date')
            ->latest('id')
            ->get()
            ->map(function ($so) {
                return [
                    'id'             => $so->id,
                    'number'         => $so->order_number,
                    'date'           => $so->order_date ? \Carbon\Carbon::parse($so->order_date)->format('d/m/Y') : '-',
                    'grand_total'    => (float) $so->grand_total,
                    'status'         => strtoupper($so->status),
                    'delivery_count' => $so->deliveries->where('status', 'posted')->count(),
                    'akun'           => app(SalesReturnService::class)->akunDana($so->customer_id),
                    'items'          => $so->items->map(function($item) use ($so) {
                        // Ambil COGS dari SJ yang sudah terkirim
                        $cogsTotal = $so->deliveries->where('status', 'posted')->flatMap->items
                                       ->where('sales_order_item_id', $item->id)
                                       ->sum('cogs_total');

                        return [
                            'id'              => $item->id,
                            'product_id'      => $item->product_id,
                            'name'            => $item->product->name ?? $item->description,
                            'qty'             => (float) $item->qty,
                            'unit_price'      => (float) $item->unit_price,
                            'discount_amount' => (float) ($item->line_discount ?? 0),
                            'subtotal'        => (float) ($item->line_total ?? 0), // NET total
                            'cogs_total'      => (float) $cogsTotal,
                            'components'      => $this->bundleComponentsPayload(
                                $item->product_id,
                                $so->deliveries->where('status', 'posted')->flatMap->items
                            ),
                        ];
                    }),
                ];
            });

        return response()->json($orders);
    }

    /**
     * Daftar komponen sebuah produk bundle beserta COGS-nya (dari SJ), untuk retur.
     * Kosong bila produk bukan bundle. Dipakai form retur agar kondisi (utuh/perbaikan/rusak)
     * bisa diset PER KOMPONEN — routing stok & Gudang Perbaikan mengikuti komponen.
     */
    private function bundleComponentsPayload(?int $productId, $deliveryItems): array
    {
        $product = $productId ? \App\Core\Inventory\Product::find($productId) : null;
        if (!$product || $product->sale_type !== 'bundle') {
            return [];
        }

        $components = \App\Core\Inventory\BundleComponent::where('bundle_product_id', $productId)->get();
        $qtyField = 'qty';
        if ($components->isEmpty()) {
            $components = \App\Core\Inventory\ProductBundle::where('bundle_product_id', $productId)->get();
            $qtyField = 'qty_required';
        }

        $deliveryItems = $deliveryItems ?? collect();

        return $components->map(function ($c) use ($deliveryItems, $qtyField) {
            $prod = \App\Core\Inventory\Product::find($c->component_product_id);
            $di   = $deliveryItems->firstWhere('product_id', $c->component_product_id);
            return [
                'product_id'     => (int) $c->component_product_id,
                'sku'            => $prod->sku ?? '',
                'name'           => $prod->name ?? '—',
                'qty_per_bundle' => (float) ($c->{$qtyField} ?? 1),
                'cogs_total'     => (float) ($di->cogs_total ?? 0),
            ];
        })->values()->toArray();
    }

    /**
     * API: Get posted/partial invoices belonging to a customer.
     *
     * `?id=` → satu faktur saja, tanpa saringan kelayakan. Alasannya sama dgn getSalesOrders().
     * Tanpa `?id=`: paling banyak DOC_LIST_LIMIT faktur terbaru, disaring `?q=` (nomor faktur).
     */
    public function getInvoices(Request $request)
    {
        $customerId = $request->get('customer_id');
        $onlyId     = $request->get('id');
        $search     = trim((string) $request->get('q', ''));

        $invoices = SalesInvoice::with(['customer', 'items.product', 'delivery.items'])
            ->where('customer_id', $customerId)
            ->when($onlyId, fn ($q) => $q->whereKey($onlyId))
            ->unless($onlyId, fn ($q) => $q
                ->whereIn('status', ['posted', 'partial'])
                ->whereDoesntHave('returns', fn ($r) => $r->where('status', 'posted'))
                ->when($search, fn ($q) => $q->where('invoice_number', 'like', '%' . $search . '%'))
                ->limit(self::DOC_LIST_LIMIT))
            ->latest('invoice_date')
            ->latest('id')
            ->get()
            ->map(function ($inv) {
                $deliveryItems = $inv->delivery?->items ?? collect();

                $svc = app(SalesReturnService::class);

                return [
                    'id'             => $inv->id,
                    'number'         => $inv->invoice_number,
                    'date'           => $inv->invoice_date ? \Carbon\Carbon::parse($inv->invoice_date)->format('d/m/Y') : '-',
                    'grand_total'    => (float) $inv->grand_total,
                    'status'         => $inv->status_label,
                    // Keadaan dana faktur — dipakai form untuk menyimpulkan jenis retur &
                    // mengisi bawaan tujuan dana + nilai pengembalian. Server tetap yang
                    // berwenang: SalesReturnService::hitungUang() menghitung ulang saat posting.
                    'jenis'          => $svc->jenisRetur($inv),
                    'tujuan_bawaan'  => $svc->tujuanDanaBawaan($inv),
                    'sisa_tagihan'   => round(max(0, (float) $inv->remaining_amount), 2),
                    'fee'            => round((float) ($inv->marketplace_fee ?? 0), 2),
                    'is_marketplace' => (bool) $inv->customer?->is_marketplace,
                    // Akun sisi dana + titipan yang masih ditahan — agar pratinjau & isian
                    // jurnal manual mencerminkan SalesReturnService, bukan menebak.
                    'akun'           => $svc->akunDana($inv->customer_id),
                    'sisa_ditahan'   => $svc->sisaDitahan($inv),
                    // Faktur gaya baru yang dananya belum cair: posting retur ikut mencairkan
                    // sisa titipan ke Saldo Penjualan (SalesReturnService::selesaikanFakturBelumCair).
                    'akan_dicairkan' => (bool) $inv->fee_at_settlement && !$inv->marketplace_processed,
                    'items'          => $inv->items->map(function ($item) use ($deliveryItems) {
                        $cogsTotal = (float) $item->cogs_total;

                        // For bundle items where cogs was stored as 0, recalculate from delivery components
                        if ($cogsTotal == 0 && $item->product && $item->product->sale_type === 'bundle') {
                            $components = \App\Core\Inventory\BundleComponent::where('bundle_product_id', $item->product_id)->get();
                            if ($components->isEmpty()) {
                                $components = \App\Core\Inventory\ProductBundle::where('bundle_product_id', $item->product_id)->get();
                            }
                            foreach ($components as $comp) {
                                $di = $deliveryItems->firstWhere('product_id', $comp->component_product_id);
                                if ($di) $cogsTotal += (float) $di->cogs_total;
                            }
                        }

                        return [
                            'id'              => $item->id,
                            'product_id'      => $item->product_id,
                            'name'            => $item->description,
                            'qty'             => (float) $item->qty,
                            'unit_price'      => (float) $item->unit_price,
                            'discount_amount' => (float) $item->discount_amount,
                            'subtotal'        => (float) $item->subtotal,
                            'cogs_total'      => $cogsTotal,
                            'components'      => $this->bundleComponentsPayload($item->product_id, $deliveryItems),
                        ];
                    }),
                ];
            });

        return response()->json($invoices);
    }

    /**
     * API: Get real-time customer credit balance (2106)
     */
    public function getCustomerBalance(Request $request)
    {
        $customerId = $request->get('customer_id');
        $service = app(CustomerCreditPaymentService::class);
        $balance = $service->getCustomerCreditBalance($customerId);

        return response()->json(['balance' => (float) $balance]);
    }

    /**
     * POST: Store or Update the return
     */
    public function store(Request $request, SalesReturnService $returnService)
    {
        $request->validate([
            'return_id'         => 'nullable|exists:sales_returns,id',
            'status'            => 'required|in:draft,posted',
            'invoice_id'        => 'required_without:sales_order_id|nullable|exists:sales_invoices,id',
            'sales_order_id'    => 'required_without:invoice_id|nullable|exists:sales_orders,id',
            'customer_id'       => 'required|exists:customers,id',
            'return_date'       => 'required|date',
            'items'             => 'required|array|min:1',
            'items.*.invoice_item_id' => 'required|integer',
            'items.*.qty'       => 'required|numeric|min:0',
            'items.*.condition' => 'required|in:good,damaged,repair,hilang,tidak_kembali,tetap',
            // Bundle: kondisi per komponen { "<product_id>": "good|repair|damaged" }.
            'items.*.component_conditions'   => 'nullable|array',
            'items.*.component_conditions.*' => 'in:good,damaged,repair,hilang,tidak_kembali,tetap',
            'return_type'            => 'nullable|in:' . implode(',', array_keys(SalesReturn::RETURN_TYPES)),
            'external_return_number' => 'nullable|string|max:60',
            'notes'                  => 'nullable|string|max:5000',
            // Tujuan dana: dibiarkan kosong = sistem yang memilih dari keadaan dana faktur.
            'refund_target'      => 'nullable|in:' . implode(',', array_keys(SalesReturn::REFUND_TARGETS)),
            'refund_account_id'  => 'nullable|exists:accounts,id',
            'refund_customer_id' => 'nullable|exists:customers,id',
            'refund_amount'      => 'nullable|string',
            // Jurnal dana yang diketik sendiri. Hadir hanya bila penggunanya memang
            // menyalakannya; keseimbangan & keabsahan akunnya diuji di service.
            'journal'                => 'nullable|array|max:20',
            'journal.*.account_id'   => 'nullable|exists:accounts,id',
            'journal.*.debit'        => 'nullable|string',
            'journal.*.credit'       => 'nullable|string',
            'journal.*.memo'         => 'nullable|string|max:190',
            // Jurnal tiga blok. Blok yang TIDAK dikirim (draft yang bloknya belum diubah) = NULL,
            // artinya "pakai bawaan sistem" — supaya draft tak membekukan angka yang masih bisa
            // berubah saat kondisi barang dicek belakangan.
            'appeal_result'                  => 'nullable|in:' . implode(',', array_keys(SalesReturn::APPEAL_RESULTS)),
            'return_case'                    => 'nullable|string|max:10',
            'tiga_blok'                      => 'nullable|boolean',
            'jurnal'                         => 'nullable|array',
            'jurnal.*'                       => 'nullable|array|max:30',
            'jurnal.*.*.account_id'          => 'nullable|exists:accounts,id',
            'jurnal.*.*.debit'               => 'nullable|string',
            'jurnal.*.*.credit'              => 'nullable|string',
            'jurnal.*.*.memo'                => 'nullable|string|max:190',
        ]);

        // Retur hanya boleh diselesaikan setelah kasusnya didefinisikan — tahap "Retur Baru"
        // justru ada untuk memaksa itu. Tanpa jenis, perlakuan barang & uangnya tak tentu.
        if ($request->status === 'posted' && empty($request->return_type)) {
            return back()->with('error', 'Tentukan Jenis Retur dulu sebelum menyelesaikan retur.')->withInput();
        }

        $items = collect($request->items)
            ->filter(fn($i) => (float)($i['qty'] ?? 0) > 0)
            // Kondisi lama (hilang / tetap) kini satu: Tidak Kembali.
            ->map(fn ($i) => array_merge($i, [
                'condition' => in_array($i['condition'] ?? null, SalesReturn::CONDITIONS_LAMA, true)
                    ? SalesReturn::CONDITION_NO_RETURN : $i['condition'],
            ]))
            ->values()
            ->toArray();

        if (empty($items)) {
            return back()->with('error', 'Tidak ada item dengan qty yang valid.')->withInput();
        }

        // Kasus hanya sah bila memang milik jenis yang dipilih.
        $kasus = isset(SalesReturn::CASES[$request->return_type][$request->return_case]) ? $request->return_case : null;

        // Form tiga blok: kasus menentukan dibalik-tidaknya penjualan — wajib sebelum selesai.
        if ($request->status === 'posted' && $request->boolean('tiga_blok') && !$kasus) {
            return back()->with('error', 'Pilih Kasus dulu sebelum menyelesaikan retur.')->withInput();
        }

        $dto = new SalesReturnDTO(
            customer_id:    (int) $request->customer_id,
            items:          $items,
            date:           $request->return_date,
            invoice_id:     $request->invoice_id ? (int)$request->invoice_id : null,
            sales_order_id: $request->sales_order_id ? (int)$request->sales_order_id : null,
            return_type:            $request->return_type ?: null,
            external_return_number: trim((string) $request->external_return_number) ?: null,
            notes:                  trim((string) $request->notes) ?: null,
            refund_target:      $request->refund_target ?: null,
            refund_account_id:  $request->refund_account_id ? (int) $request->refund_account_id : null,
            refund_customer_id: $request->refund_customer_id ? (int) $request->refund_customer_id : null,
            // Nominal rupiah datang berformat Indonesia — jangan pernah di-cast langsung.
            refund_amount:      $request->filled('refund_amount') ? (float) clean_number($request->refund_amount) : null,
            // Nominalnya juga berformat Indonesia — lewat clean_number, bukan cast.
            journal_override:   $request->boolean('tiga_blok') ? null : $this->barisJurnal($request),
            // Kasus menentukan hasil banding; tanpa kasus (dokumen lama) pakai isian langsung.
            appeal_result:      $kasus ? (SalesReturn::CASE_APPEAL[$kasus] ?? null) : ($request->appeal_result ?: null),
            return_case:        $kasus,
            journal_reversal:   $this->barisBlok($request, 'pembalikan'),
            journal_settlement: $this->barisBlok($request, 'penyelesaian'),
        );

        // Menyelesaikan dari form = jurnal yang terlihat di layar itulah yang diposting,
        // termasuk blok Pembalikan yang memang kosong (paket hilang).
        if ($request->status === 'posted' && $request->boolean('tiga_blok') && $dto->journal_reversal === null) {
            $dto->journal_reversal = [];
        }

        try {
            if ($request->status === 'draft') {
                if ($request->return_id) {
                    $draft = $returnService->updateDraft((int)$request->return_id, $dto);
                    $msg = 'Draft retur berhasil diperbarui.';
                } else {
                    $draft = $returnService->saveDraft($dto);
                    $msg = 'Draft retur berhasil disimpan.';
                }

                // Tombol Ajukan Banding / Kembalikan: isian tersimpan dulu, baru tahapnya
                // pindah — lalu langsung ke tab tujuannya di Pemrosesan Pesanan.
                $tahap = $request->input('pindah_tahap');
                if (in_array($tahap, SalesReturn::STAGES_AKTIF, true)) {
                    $draft->update(['stage' => $tahap]);

                    return redirect()->route('pos.fulfillment.retur', ['tahap' => $tahap])
                        ->with('success', "Draft {$draft->return_number} tersimpan & " . ($tahap === 'banding'
                            ? 'dipindahkan ke Banding.' : 'dikembalikan ke Retur Baru.'));
                }
            } else {
                $returnService->post($dto, $request->return_id ? (int)$request->return_id : null);
                $msg = 'Retur berhasil diproses. Saldo customer telah diperbarui.';
            }

            return redirect(list_url('sales.returns.index'))->with('success', $msg);
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage())->withInput();
        }
    }
    /** Resi pengembalian & status paket retur Shopee untuk retur ini (kosong bila bukan Shopee). */
    private function kirimBalikShopee(SalesReturn $return): array
    {
        $sn = $return->orderSnShopee();

        return $sn ? (\App\Modules\Marketplace\Shopee\Models\ShopeeReturn::kirimBalikPerPesanan([$sn])[$sn] ?? []) : [];
    }

    /**
     * Penyebab retur (5 Des 2026) — boleh diisi/diubah kapan saja, terpisah dari jurnal.
     * "packing" mengurangi nilai petugas Packing (PenilaianPackingService).
     */
    public function simpanPenyebab(Request $request, $id)
    {
        $return = SalesReturn::findOrFail($id);
        $data = $request->validate([
            'penyebab'         => 'nullable|in:' . implode(',', array_keys(SalesReturn::PENYEBAB)),
            'penyebab_catatan' => 'nullable|string|max:255',
        ]);
        $return->update(['penyebab' => $data['penyebab'] ?? null, 'penyebab_catatan' => $data['penyebab_catatan'] ?? null]);

        return back()->with('success', 'Penyebab retur disimpan.');
    }

    public function show($id)
    {
        $return = SalesReturn::with([
            'items.product',
            'customer',
            'invoice',
            'salesOrder',
        ])->findOrFail($id);

        $journal = \App\Core\Journal\Journal::where('reference_type', 'sales_return')
            ->where('reference_id', $return->id)
            ->with('lines.account')
            ->first();

        $pencairan = $return->settlement_journal_id
            ? \App\Core\Journal\Journal::with('lines.account')->find($return->settlement_journal_id)
            : null;

        $kirimBalik = $this->kirimBalikShopee($return);

        return view('erp.sales.returns.show', compact('return', 'journal', 'pencairan', 'kirimBalik'));
    }

    public function destroy($id)
    {
        $return = SalesReturn::findOrFail($id);
        if ($return->status !== 'draft') {
            return back()->with('error', 'Hanya retur draf yang dapat dihapus.');
        }
        $return->items()->delete();
        $return->delete();
        
        return back()->with('success', 'Draft retur berhasil dihapus.');
    }

    /** Retur tidak jadi: tutup draft tanpa jurnal & cairkan faktur marketplace yang belum cair. */
    public function batal(Request $request, $id, SalesReturnService $returnService)
    {
        $data = $request->validate(['alasan' => 'required|string|min:5|max:500']);
        $return = SalesReturn::findOrFail($id);

        try {
            $hasil = $returnService->batalkanDraft($return, trim($data['alasan']));
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }

        $info = collect($hasil['faktur'])->map(fn ($f) => $f['dicairkan']
            ? "{$f['nomor']} dicairkan (biaya admin taksiran Rp " . number_format($f['admin'], 0, ',', '.') . ')'
            : "{$f['nomor']} " . ($f['sudah_cair'] ? 'sudah cair sebelumnya' : 'tidak dicairkan'))->implode('; ');

        return redirect()->route('pos.fulfillment.retur')
            ->with('success', "Retur {$return->return_number} dinyatakan tidak jadi." . ($info ? " Faktur: {$info}." : ''));
    }

    public function post($id, SalesReturnService $returnService)
    {
        $return = SalesReturn::with('items')->findOrFail($id);
        
        if ($return->status !== 'draft') {
            return back()->with('error', 'Hanya retur draf yang dapat diposting.');
        }

        // Kasusnya harus sudah didefinisikan — jenis menentukan perlakuan barang & uang,
        // dan untuk paket hilang hasil banding menentukan jurnalnya dibalik atau tidak.
        if (empty($return->return_type)) {
            return back()->with('error', 'Tentukan Jenis Retur dulu sebelum menyelesaikan retur.');
        }

        $items = $return->items->map(function ($i) {
            return [
                'invoice_item_id' => $i->reference_item_id,
                'qty' => $i->qty,
                'condition' => $i->condition,
                'component_conditions' => $i->component_conditions,
            ];
        })->toArray();

        [$pembalikan, $penyelesaian] = $returnService->blokUntukPosting($return);

        $dto = new SalesReturnDTO(
            customer_id: $return->customer_id,
            items: $items,
            date: $return->return_date->format('Y-m-d'),
            invoice_id: $return->invoice_id,
            sales_order_id: $return->sales_order_id,
            return_type:            $return->return_type,
            external_return_number: $return->external_return_number,
            notes:                  $return->notes,
            refund_target:          $return->refund_target,
            refund_account_id:      $return->refund_account_id,
            refund_customer_id:     $return->refund_customer_id,
            appeal_result:          $return->appeal_result,
            return_case:            $return->return_case,
            journal_reversal:       $pembalikan,
            journal_settlement:     $penyelesaian,
        );

        try {
            $returnService->post($dto, $return->id);
            return back()->with('success', 'Retur berhasil diposting. Saldo customer telah diperbarui.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Pindahkan retur draft dari SO ke faktur SO tersebut. Tanggal retur tetap.
     * Logika di SalesReturnService — dipakai juga saat faktur marketplace terbit & oleh
     * command `retur:pindah-ke-faktur`.
     */
    public function pindahKeFaktur($id, SalesReturnService $returnService)
    {
        $return = SalesReturn::with('items')->findOrFail($id);

        try {
            $invoice = $returnService->pindahkanReturKeFaktur($return);
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('sales.returns.edit', $return->id)
            ->with('success', "Retur {$return->return_number} kini atas faktur {$invoice->invoice_number}. Tanggal retur tidak berubah.");
    }

    public function void($id)
    {
        $return = SalesReturn::with('items')->findOrFail($id);
        if ($return->status !== 'posted') {
            return back()->with('error', 'Hanya retur posted yang dapat di-void.');
        }

        // ── Dependency check: customer overpayment dari retur sudah dipakai sebagian/seluruhnya ──
        $overpay = \App\Models\CustomerOverpayment::where('reference', $return->return_number)->first();
        if ($overpay) {
            $originalAmount = (float) ($return->refund_target === 'credit' && $return->refund_amount !== null
                ? $return->refund_amount
                : $return->grand_total);
            $remainingAmount = (float) $overpay->amount;
            // Bila amount di overpayment sudah berkurang dari nilai awal retur → sudah dipakai di payment
            if ($remainingAmount + 0.0001 < $originalAmount) {
                return back()->with('error', "Retur tidak bisa di-void: saldo customer overpayment dari retur ini sudah dipakai di Payment. Void payment terkait terlebih dahulu.");
            }
        }

        try {
            DB::transaction(function () use ($return) {
                // 1. Mark journal void
                \App\Core\Journal\Journal::where('reference_type', 'sales_return')
                    ->where('reference_id', $return->id)
                    ->update(['status' => 'void', 'voided_at' => now()]);

                // 2. Hapus customer overpayment yang dibuat saat retur post
                \App\Models\CustomerOverpayment::where('reference', $return->return_number)->delete();

                // 3. Reverse stok yang dimasukkan via FIFO saat retur post (kondisi good/repair)
                $engine = app(\App\Core\Inventory\InventoryEngine::class);
                foreach ($return->items as $item) {
                    if ((float) $item->qty <= 0) continue;
                    $product = \App\Core\Inventory\Product::find($item->product_id);
                    if (!$product || in_array($product->sale_type ?? null, ['service', 'non_stock'], true)) {
                        continue;
                    }

                    // Stok yang ditambahkan saat retur dapat dilacak via reference_type='sales_return'
                    $layers = \App\Core\Inventory\StockLayer::where('source_type', 'sales_return')
                        ->where('source_id', $return->id)
                        ->where('product_id', $item->product_id)
                        ->get();

                    foreach ($layers as $layer) {
                        $remaining = (float) $layer->qty_remaining;
                        if ($remaining < (float) $layer->qty_in - 0.0001) {
                            throw new \Exception("Stok dari retur {$return->return_number} sudah dipakai (terjual). Tidak bisa void.");
                        }
                    }

                    $totalQty = (float) $layers->sum('qty_in');
                    if ($totalQty <= 0) continue;

                    // Catat ledger qty_out untuk balikkan
                    $whId = $layers->first()->warehouse_id ?? null;
                    if ($whId) {
                        $engine->ledger(
                            $item->product_id,
                            $whId,
                            0,
                            $totalQty,
                            'sales_return_void',
                            $return->return_number,
                            'Void retur ' . $return->return_number,
                            $return->id
                        );
                    }

                    // Hapus FIFO layers
                    \App\Core\Inventory\StockLayer::where('source_type', 'sales_return')
                        ->where('source_id', $return->id)
                        ->where('product_id', $item->product_id)
                        ->delete();
                    \App\Models\InventoryCostLayer::where('reference_type', 'sales_return')
                        ->where('reference_id', $return->id)
                        ->where('product_id', $item->product_id)
                        ->delete();
                }

                // 4. Faktur kembali ke keadaan sebelum retur: piutang dibuka lagi dan
                //    pencairan Saldo Ditahan yang dipicu retur ini ikut dibatalkan.
                app(SalesReturnService::class)->batalkanPenyelesaian($return);

                $return->status = 'void';
                $return->stage  = 'batal';
                $return->save();
            });
        } catch (\Throwable $e) {
            return back()->with('error', 'Gagal void retur: ' . $e->getMessage());
        }

        return back()->with('success', 'Retur berhasil di-void.');
    }

    public function print($id)
    {
        return "Print page (to be implemented) for Return ID: " . $id;
    }
}

