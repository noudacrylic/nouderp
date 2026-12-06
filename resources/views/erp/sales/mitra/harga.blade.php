@extends('layouts.erp')

@section('content')
<div class="flex items-center justify-between mb-4">
    <div>
        <h1 class="text-lg font-semibold">Harga Beli — {{ $mitra->nama_toko }}</h1>
        <p class="text-xs text-gray-500 mt-0.5">
            Harga yang ditagihkan ke partner per produk. Partner bebas menentukan harga jual di tokonya.
            Mengubah harga membuat riwayat baru mulai tanggal berlaku — pesanan lama tetap memakai harga saat itu.
        </p>
    </div>
    <a href="{{ route('sales.mitra.show', $mitra->id) }}" class="text-sm text-gray-500 hover:underline">← Kembali</a>
</div>

<form method="GET" class="bg-white rounded shadow p-3 mb-3 flex gap-3 items-end text-sm flex-wrap">
    @include('erp.purchasing._partials.search-input', ['name' => 'search', 'placeholder' => 'Cari SKU / nama produk...'])
    <div>
        <label class="block text-xs text-gray-500 mb-1">Tampilkan</label>
        <select name="filter" class="filter-auto border rounded px-2 py-1.5">
            <option value="">Produk Jubelio + yang berharga</option>
            <option value="kosong" @selected(request('filter') === 'kosong')>Produk Jubelio tanpa harga beli</option>
            <option value="semua" @selected(request('filter') === 'semua')>Semua produk dijual</option>
        </select>
    </div>
    @include('erp._partials.per-page-select')
</form>

<form method="POST" action="{{ route('sales.mitra.harga.simpan', $mitra->id) }}">
    @csrf
    <div class="bg-white rounded shadow overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-gray-50 border-b text-gray-600">
                <tr>
                    <th class="px-3 py-2 text-left">SKU</th>
                    <th class="px-3 py-2 text-left">Produk</th>
                    <th class="px-3 py-2 text-right">Harga dasar Noud</th>
                    <th class="px-3 py-2 text-right">Harga beli berlaku</th>
                    <th class="px-3 py-2 text-right w-44">Harga beli baru</th>
                </tr>
            </thead>
            <tbody>
                @forelse($products as $p)
                    @php $b = $berlaku[$p->id] ?? null; @endphp
                    <tr class="border-b hover:bg-gray-50">
                        <td class="px-3 py-2 font-mono text-xs">{{ $p->sku }}</td>
                        <td class="px-3 py-2">{{ $p->name }}</td>
                        <td class="px-3 py-2 text-right text-gray-500">{{ (float) $p->base_price ? 'Rp ' . number_format($p->base_price, 0, ',', '.') : '—' }}</td>
                        <td class="px-3 py-2 text-right">
                            @if($b)
                                Rp {{ number_format($b['harga'], 0, ',', '.') }}
                                <div class="text-[11px] text-gray-400">sejak {{ \Illuminate\Support\Carbon::parse($b['berlaku_mulai'])->format('d/m/Y') }}</div>
                            @else
                                <span class="text-red-500 text-xs">belum diisi</span>
                            @endif
                        </td>
                        <td class="px-3 py-2 text-right">
                            <input type="text" name="harga[{{ $p->id }}]" placeholder="—"
                                   class="rupiah-input w-full border rounded px-2 py-1 text-right">
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="px-3 py-6 text-center text-gray-400">Tidak ada produk.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="flex items-end justify-between mt-3 gap-3 flex-wrap">
        <div>{{ $products->links() }}</div>
        <div class="flex items-end gap-2 text-sm">
            <div>
                <label class="block text-xs text-gray-500 mb-1">Berlaku mulai</label>
                <input type="date" name="berlaku_mulai" required value="{{ now()->toDateString() }}" class="border rounded px-2 py-1.5">
            </div>
            <button class="bg-blue-600 text-white px-4 py-2 rounded">Simpan harga yang diisi</button>
        </div>
    </div>
    <p class="text-xs text-gray-400 mt-2 text-right">Hanya kolom yang diisi yang disimpan. Simpan dulu sebelum pindah halaman.</p>
</form>

@include('erp.purchasing._partials.list-scripts')
@endsection
