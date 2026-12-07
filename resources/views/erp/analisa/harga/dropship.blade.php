@extends('layouts.erp')

@php
    $rp    = fn (?float $v) => $v === null ? '—' : 'Rp' . number_format((float) $v, 0, ',', '.');
    $angka = fn (?float $v, int $d = 1) => $v === null ? '—' : number_format($v, $d, ',', '.');
@endphp

@section('content')
<div class="w-full px-6 py-4">

    <div class="flex flex-wrap justify-between items-start gap-3 mb-5">
        <div>
            <h1 class="text-xl font-bold text-slate-800">Harga Dropship</h1>
            <p class="text-xs text-slate-500 mt-0.5 max-w-3xl">
                Harga beli <strong>standar</strong> untuk semua partner dropship &mdash; yang ditagihkan Noud saat pesanan
                partner selesai. Partner tertentu bisa diberi harga khusus di <em>Sales ▸ Mitra Dropship ▸ Harga</em>.
                Hanya produk yang diberi harga di sini (atau harga khusus) yang tampil di aplikasi partner.
            </p>
            <p class="text-xs text-slate-500 mt-1 max-w-3xl">
                <strong>Saran jual</strong> = harga produk yang sama di toko Shopee Noud. Untung partner dihitung setelah
                potongan Shopee {{ $angka($shopee['fee']['percent']) }}%
                @if($shopee['fee']['fixed'] > 0) + {{ $rp($shopee['fee']['fixed']) }}/pesanan @endif
                (perkiraan, memakai potongan toko Shopee Noud). Sudah {{ $jumlahStandar }} produk berharga dropship.
            </p>
        </div>
        <a href="{{ route('sales.mitra.index') }}"
           class="border border-slate-200 text-slate-600 hover:bg-slate-50 px-4 py-2 rounded-xl text-sm font-semibold">Mitra Dropship</a>
    </div>

    @include('erp.analisa._mode-asumsi')

    <form method="GET" class="bg-white border border-slate-100 rounded-2xl shadow-sm p-4 mb-4 flex flex-wrap items-end gap-3">
        @if(request()->boolean('asumsi'))<input type="hidden" name="asumsi" value="1">@endif
        <div>
            <label class="block text-xs font-bold text-slate-500 mb-1">Cari Produk</label>
            <input type="text" name="search" value="{{ request('search') }}" placeholder="Nama / SKU…"
                   class="border border-slate-200 rounded-xl px-3 py-2 text-sm w-56">
        </div>
        <div>
            <label class="block text-xs font-bold text-slate-500 mb-1">Tampilkan</label>
            <select name="tampil" class="border border-slate-200 rounded-xl px-3 py-2 text-sm">
                <option value="semua"  @selected($tampil === 'semua')>Semua produk</option>
                <option value="ada"    @selected($tampil === 'ada')>Sudah ada harga dropship</option>
                <option value="kosong" @selected($tampil === 'kosong')>Belum ada harga dropship</option>
            </select>
        </div>
        <div>
            <label class="block text-xs font-bold text-slate-500 mb-1">Urutkan</label>
            <select name="sort" class="border border-slate-200 rounded-xl px-3 py-2 text-sm">
                <option value="nama"    @selected($sort === 'nama')>Nama produk</option>
                <option value="noud"    @selected($sort === 'noud')>Untung Noud terkecil dulu</option>
                <option value="partner" @selected($sort === 'partner')>Untung partner terkecil dulu</option>
            </select>
        </div>
        <button class="bg-blue-600 hover:bg-blue-700 text-white px-4 py-2 rounded-xl text-sm font-semibold">Terapkan</button>
        @if(request()->hasAny(['search', 'sort', 'tampil']))
            <a href="{{ route('analisa.harga.dropship') }}" class="text-xs text-slate-500 hover:underline py-2">Reset</a>
        @endif
        <div class="ml-auto">@include('erp._partials.per-page-select')</div>
    </form>

    <div class="bg-white border border-slate-100 rounded-2xl shadow-sm overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-sm" style="min-width:1100px">
                <thead class="bg-slate-50 border-b border-slate-100 text-[10px] uppercase tracking-widest text-slate-400">
                    <tr>
                        <th class="px-5 py-3 text-left font-black">Produk</th>
                        <th class="px-3 py-3 text-right font-black">HPP</th>
                        <th class="px-3 py-3 text-right font-black bg-indigo-50">Harga<br>Dropship</th>
                        <th class="px-3 py-3 text-right font-black">Untung<br>Noud</th>
                        <th class="px-3 py-3 text-right font-black bg-amber-50">Saran Jual<br>Shopee</th>
                        <th class="px-3 py-3 text-right font-black bg-amber-50">Potongan<br>Shopee</th>
                        <th class="px-5 py-3 text-right font-black bg-emerald-50">Untung<br>Partner</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-50">
                    @forelse($rows as $row)
                        @php $pid = $row['product']['id']; $n = $row['noud']; $pt = $row['partner']; @endphp
                        <tr class="hover:bg-blue-50/40 align-top">
                            <td class="px-5 py-3">
                                <div class="font-semibold text-slate-800">{{ $row['product']['name'] }}</div>
                                <div class="text-xs font-mono font-semibold text-blue-600">{{ $row['product']['sku'] }}</div>
                            </td>

                            <td class="px-3 py-3 text-right tabular-nums font-bold text-slate-800">{{ $rp($row['hpp']) }}</td>

                            <td class="px-3 py-3 text-right bg-indigo-50/60">
                                <form method="POST" action="{{ route('analisa.harga.dropship.save', $pid) }}" class="flex items-center justify-end gap-1">
                                    @csrf
                                    <input type="text" name="price" inputmode="numeric"
                                           value="{{ $row['dropship'] ? number_format($row['dropship'], 0, ',', '.') : '' }}" placeholder="—"
                                           class="rupiah-input border border-slate-200 rounded-lg px-2 py-1 text-sm w-28 text-right">
                                    <button class="text-indigo-700 hover:text-indigo-900 text-xs font-bold" title="Simpan (kosongkan untuk menghapus)">✓</button>
                                </form>
                            </td>

                            <td class="px-3 py-3 text-right tabular-nums">
                                @if($n['profit'] !== null)
                                    <span class="font-black {{ $n['profit'] < 0 ? 'text-red-600' : 'text-slate-800' }}">{{ $rp($n['profit']) }}</span>
                                    <span class="block text-[10px] text-slate-400">markup {{ $angka($n['markup_percent']) }}%</span>
                                @elseif($row['dropship'] !== null)
                                    <span class="text-slate-300" title="HPP belum terukur">—</span>
                                @else
                                    <span class="text-slate-300">—</span>
                                @endif
                            </td>

                            <td class="px-3 py-3 text-right tabular-nums bg-amber-50/60 text-slate-700">{{ $rp($row['price']) }}</td>

                            <td class="px-3 py-3 text-right tabular-nums bg-amber-50/60 text-slate-500">
                                {{ $pt['deduction'] === null ? '—' : $rp($pt['deduction']) }}
                            </td>

                            <td class="px-5 py-3 text-right tabular-nums bg-emerald-50/60">
                                @if($pt['profit'] !== null)
                                    <span class="font-black {{ $pt['profit'] < 0 ? 'text-red-600' : 'text-emerald-700' }}">{{ $rp($pt['profit']) }}</span>
                                    <span class="block text-[10px] text-slate-400">{{ $angka($pt['margin_percent']) }}% dari harga jual</span>
                                @else
                                    <span class="text-slate-300">—</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="px-5 py-12 text-center text-slate-400">Tidak ada produk.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="mt-3 flex flex-wrap items-center justify-between gap-3">
        <div class="text-xs text-slate-500 max-w-3xl">
            Harga dropship <strong>tidak dikirim ke marketplace</strong>. Pesanan partner yang sudah masuk tetap memakai
            harga saat pesanannya masuk; perubahan di sini berlaku untuk pesanan berikutnya.
        </div>
        {{ $rows->links() }}
    </div>
</div>
@endsection
