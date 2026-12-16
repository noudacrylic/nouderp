@extends('layouts.mitra')
@php $rp = fn ($v) => 'Rp ' . number_format((float) $v, 0, ',', '.'); @endphp

@section('title', 'Katalog — NOUD Mitra')
@section('judul', 'Katalog & Harga Beli')
@section('sub', 'Harga beli = yang ditagihkan Noud. Harga jual di toko Anda bebas Anda tentukan.')

@section('content')
<form method="GET" class="mb-3">
    <input type="search" name="q" value="{{ request('q') }}" placeholder="Cari nama / SKU…"
           class="w-full rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm shadow-sm focus:outline-none focus:ring-2 focus:ring-blue-300">
</form>

<p class="text-[11px] text-slate-500 mb-2 px-1">
    <b>Saran jual</b> hanya saran — harga toko Anda bebas Anda tentukan.
    Estimasi untung = saran jual − potongan marketplace ±{{ rtrim(rtrim(number_format($mitra->estimasi_fee_persen, 2, ',', '.'), '0'), ',') }}%@if((float) $mitra->estimasi_fee_tetap > 0) + {{ $rp($mitra->estimasi_fee_tetap) }}/pesanan @endif − harga beli, per 1 pcs.
    <b>Disisihkan</b> = bagian per barang yang disetor bersama tagihan untuk melunasi pinjaman iklan, lalu menjadi tabungan modal Anda.
</p>

<div class="space-y-2">
    @forelse($katalog as $k)
        <div class="bg-white rounded-2xl shadow-sm p-3">
            <p class="font-semibold text-sm leading-snug">{{ $k['nama'] }}</p>
            <p class="text-[11px] text-slate-400 font-mono">{{ $k['sku'] }}</p>
            <div class="grid grid-cols-3 gap-2 mt-2 text-xs">
                <div>
                    <p class="text-slate-400">Harga beli</p>
                    <p class="font-bold text-blue-800">{{ $rp($k['beli']) }}</p>
                </div>
                <div>
                    <p class="text-slate-400">Saran jual Shopee</p>
                    <p class="font-semibold">{{ $k['acuan'] ? $rp($k['acuan']) : '—' }}</p>
                    @if($k['potongan'] !== null)<p class="text-[10px] text-slate-400">potongan ±{{ $rp($k['potongan']) }}</p>@endif
                </div>
                <div>
                    <p class="text-slate-400">Est. untung</p>
                    @if($k['untung'] !== null)
                        <p class="font-bold {{ $k['untung'] < 0 ? 'text-red-600' : 'text-emerald-700' }}">{{ $rp($k['untung']) }}</p>
                        <p class="text-[10px] text-slate-400">{{ $k['margin'] }}% dari harga jual</p>
                        @if($k['disisihkan'])
                            <p class="text-[10px] text-slate-500">disisihkan {{ $rp($k['disisihkan']) }}</p>
                        @endif
                    @else
                        <p class="text-slate-400">—</p>
                    @endif
                </div>
            </div>
        </div>
    @empty
        <div class="bg-white rounded-2xl shadow-sm p-6 text-center text-sm text-slate-400">
            {{ request('q') ? 'Produk tidak ditemukan.' : 'Belum ada produk dengan harga beli. Hubungi Noud Acrylic.' }}
        </div>
    @endforelse
</div>
@endsection
