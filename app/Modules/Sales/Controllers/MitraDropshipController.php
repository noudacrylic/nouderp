<?php

namespace App\Modules\Sales\Controllers;

use App\Core\Inventory\Product;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\MarketplaceConfig;
use App\Modules\Marketplace\Jubelio\Models\JubelioChannelMap;
use App\Modules\Marketplace\Jubelio\Models\JubelioOrderLink;
use App\Modules\Marketplace\Jubelio\Services\JubelioOrderSyncService;
use App\Modules\Sales\Models\MitraDropship;
use App\Modules\Sales\Services\MitraDropshipService;
use Illuminate\Http\Request;

/**
 * Mitra Dropship — pengaturan partner, harga beli per produk, dan pemantauan pesanan/tagihan.
 * Aturan pencatatannya ada di MitraDropshipService & JubelioOrderSyncService.
 */
class MitraDropshipController extends Controller
{
    public function __construct(private MitraDropshipService $svc) {}

    public function index()
    {
        $mitra = MitraDropship::with('customer:id,name')->orderByDesc('is_active')->orderBy('nama_toko')->get();
        $ringkasan = $mitra->mapWithKeys(fn ($m) => [$m->id => $this->svc->ringkasan($m)]);

        return view('erp.sales.mitra.index', compact('mitra', 'ringkasan'));
    }

    public function create()
    {
        return view('erp.sales.mitra.form', ['mitra' => new MitraDropship(['hari_setor' => 1, 'is_active' => true]), 'customers' => $this->pilihanCustomer()]);
    }

    public function store(Request $request)
    {
        $data = $this->validasi($request);
        $mitra = MitraDropship::create($data);
        $this->tandaiCustomerMarketplace($mitra);

        return redirect()->route('sales.mitra.show', $mitra->id)->with('success', 'Mitra ' . $mitra->nama_toko . ' disimpan.');
    }

    public function edit(int $id)
    {
        return view('erp.sales.mitra.form', ['mitra' => MitraDropship::findOrFail($id), 'customers' => $this->pilihanCustomer()]);
    }

    public function update(Request $request, int $id)
    {
        $mitra = MitraDropship::findOrFail($id);
        $mitra->update($this->validasi($request, $mitra->id));
        $this->tandaiCustomerMarketplace($mitra);

        return redirect()->route('sales.mitra.show', $mitra->id)->with('success', 'Mitra ' . $mitra->nama_toko . ' diperbarui.');
    }

    public function show(int $id)
    {
        $mitra = MitraDropship::with('customer:id,name')->findOrFail($id);

        return view('erp.sales.mitra.show', [
            'mitra'       => $mitra,
            'ringkasan'   => $this->svc->ringkasan($mitra),
            'omzet'       => $this->svc->omzetBulanan($mitra),
            'belumTagih'  => $this->svc->belumDitagih($mitra),
            'faktur'      => $this->svc->fakturTerbuka($mitra)->limit(50)->get(),
            'toko'        => JubelioChannelMap::where('customer_id', $mitra->customer_id)->get(),
            'jumlahHarga' => count($this->svc->hargaBerlaku($mitra)),
            'akun'        => $mitra->users()->orderBy('username')->get(['id', 'username', 'name', 'is_active', 'last_login_at']),
        ]);
    }

    public function harga(Request $request, int $id)
    {
        $mitra = MitraDropship::findOrFail($id);
        $berlaku = $this->svc->hargaBerlaku($mitra);

        $query = Product::query()
            ->where('is_active', true)
            ->where('is_sellable', true)
            ->select(['id', 'sku', 'name', 'base_price']);

        if ($cari = trim((string) $request->search)) {
            $query->where(fn ($q) => $q->where('sku', 'like', "%$cari%")->orWhere('name', 'like', "%$cari%"));
        }
        if ($request->filter === 'kosong') {
            $query->where('sync_to_jubelio', true)->whereNotIn('id', array_keys($berlaku));
        } elseif ($request->filter === 'semua') {
            // semua produk dijual
        } else {
            // bawaan: produk yang tersinkron ke Jubelio (yang bisa dipesan lewat toko) + yang sudah berharga
            $query->where(fn ($q) => $q->where('sync_to_jubelio', true)->orWhereIn('id', array_keys($berlaku)));
        }

        $products = $query->orderBy('sku')->paginate(per_page_size())->withQueryString();

        return view('erp.sales.mitra.harga', compact('mitra', 'berlaku', 'products'));
    }

    public function simpanHarga(Request $request, int $id)
    {
        $mitra = MitraDropship::findOrFail($id);
        $request->validate([
            'berlaku_mulai' => 'required|date',
            'harga'         => 'array',
        ]);

        $harga = [];
        foreach ((array) $request->input('harga', []) as $productId => $nilai) {
            $angka = (float) clean_number((string) $nilai);
            if ($angka > 0) {
                $harga[(int) $productId] = $angka;
            }
        }

        $n = $this->svc->simpanHarga($mitra, $harga, $request->berlaku_mulai, auth()->id());

        return back()->with('success', $n ? "$n harga beli disimpan." : 'Tidak ada harga yang berubah.');
    }

    /**
     * Akun login partner (role 'mitra') — hanya bisa membuka Aplikasi Mitra (/mitra).
     * Username yang sudah ada & milik mitra ini = ganti kata sandi.
     */
    public function simpanAkun(Request $request, int $id)
    {
        $mitra = MitraDropship::findOrFail($id);
        $data = $request->validate([
            'username' => 'required|string|max:60|regex:/^[A-Za-z0-9._-]+$/',
            'name'     => 'required|string|max:100',
            'password' => 'required|string|min:6|max:60',
        ], ['username.regex' => 'Username hanya huruf, angka, titik, minus, garis bawah.']);

        $user = \App\Models\User::where('username', $data['username'])->first();
        if ($user && (int) $user->mitra_dropship_id !== $mitra->id) {
            return back()->withInput()->withErrors(['username' => 'Username sudah dipakai akun lain.']);
        }

        if ($user) {
            $user->update(['name' => $data['name'], 'password' => $data['password'], 'is_active' => true]);
            return back()->with('success', 'Kata sandi akun ' . $user->username . ' diperbarui.');
        }

        \App\Models\User::create([
            'username'          => $data['username'],
            'name'              => $data['name'],
            'password'          => $data['password'],
            'role'              => 'mitra',
            'is_active'         => true,
            'mitra_dropship_id' => $mitra->id,
        ]);

        return back()->with('success', 'Akun ' . $data['username'] . ' dibuat. Partner masuk lewat halaman login biasa lalu diarahkan ke /mitra.');
    }

    public function aktifAkun(int $id, int $userId)
    {
        $user = \App\Models\User::where('mitra_dropship_id', $id)->where('role', 'mitra')->findOrFail($userId);
        $user->update(['is_active' => !$user->is_active]);

        return back()->with('success', 'Akun ' . $user->username . ($user->is_active ? ' diaktifkan.' : ' dinonaktifkan.'));
    }

    /** Tagihkan manual pesanan yang barangnya sudah keluar (mis. retur tanggungan partner). */
    public function tagihkan(int $id, int $linkId, JubelioOrderSyncService $sync)
    {
        $mitra = MitraDropship::findOrFail($id);
        $link = JubelioOrderLink::findOrFail($linkId);

        $ok = $sync->tagihkanPesananMitra($link);
        if (!$ok) {
            return back()->with('error', 'Pesanan ' . ($link->jubelio_salesorder_no ?: $link->id)
                . ' belum bisa ditagihkan — cek harga beli produknya di daftar harga ' . $mitra->nama_toko . '.');
        }

        return back()->with('success', 'Pesanan ' . ($link->jubelio_salesorder_no ?: $link->id) . ' ditagihkan.');
    }

    /** Coba terbitkan semua faktur pesanan selesai yang masih tertunda. */
    public function tagihkanTertunda(int $id, JubelioOrderSyncService $sync)
    {
        $mitra = MitraDropship::findOrFail($id);
        $n = $sync->terbitkanFakturMitraTertunda((int) $mitra->customer_id);

        return back()->with($n ? 'success' : 'error', $n ? "$n pesanan selesai ditagihkan." : 'Tidak ada pesanan selesai yang bisa ditagihkan (cek harga beli yang kosong).');
    }

    private function validasi(Request $request, ?int $kecualiId = null): array
    {
        $data = $request->validate([
            'customer_id'  => 'required|exists:customers,id|unique:mitra_dropship,customer_id' . ($kecualiId ? ',' . $kecualiId : ''),
            'nama_toko'    => 'required|string|max:100',
            'batas_kredit' => 'nullable|string',
            'hari_setor'   => 'required|integer|between:1,7',
            'estimasi_fee_persen' => 'nullable|numeric|between:0,60',
            'info_setor'   => 'nullable|string|max:1000',
            'catatan'      => 'nullable|string|max:2000',
            'is_active'    => 'nullable|boolean',
        ], [
            'customer_id.unique' => 'Pelanggan ini sudah terdaftar sebagai mitra.',
        ], [
            'customer_id' => 'Pelanggan',
        ]);

        // Pelanggan ber-MarketplaceConfig akan dibukukan sebagai penjualan marketplace Noud
        // (DP ke saldo ditahan, fee, settlement) — justru yang tidak boleh untuk mitra.
        if (MarketplaceConfig::where('customer_id', $data['customer_id'])->exists()) {
            abort(back()->withInput()->withErrors(['customer_id' => 'Pelanggan ini punya pengaturan akuntansi marketplace (dipakai toko Noud sendiri). Buat pelanggan khusus untuk mitra.']));
        }

        $data['batas_kredit'] = (float) clean_number((string) ($data['batas_kredit'] ?? '0'));
        $data['is_active'] = $request->boolean('is_active');
        $data['estimasi_fee_persen'] = (float) ($data['estimasi_fee_persen'] ?? 14);

        return $data;
    }

    /**
     * Pesanan mitra diproses lewat jalur marketplace di Pemrosesan Pesanan (resi & label dari
     * Jubelio), dan jalur itu dipilih dari customers.is_marketplace. Akuntansinya tetap biasa
     * karena customer mitra tidak punya MarketplaceConfig.
     */
    private function tandaiCustomerMarketplace(MitraDropship $mitra): void
    {
        Customer::whereKey($mitra->customer_id)->update(['is_marketplace' => true]);
    }

    private function pilihanCustomer()
    {
        return Customer::aktif()
            ->whereNotIn('id', MarketplaceConfig::query()->select('customer_id'))
            ->where(fn ($q) => $q->where('customer_type', 'reseller')->orWhere('is_marketplace', true)
                ->orWhereIn('id', MitraDropship::query()->select('customer_id')))
            ->orderBy('name')
            ->get(['id', 'name', 'code']);
    }
}
