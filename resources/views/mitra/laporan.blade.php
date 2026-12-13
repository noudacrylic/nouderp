@extends('layouts.mitra')
@php $rp = fn ($v) => 'Rp ' . number_format((float) $v, 0, ',', '.'); @endphp

@section('title', 'Laporan — NOUD Mitra')
@section('judul', 'Laporan Penjualan')
@section('sub', '6 bulan terakhir · pesanan batal tidak dihitung')

@section('content')
<div class="space-y-2">
    @forelse($bulanan as $b)
        <div class="bg-white rounded-2xl shadow-sm p-4">
            <div class="flex items-center justify-between">
                <p class="font-semibold">{{ \Illuminate\Support\Carbon::parse($b['bulan'] . '-01')->translatedFormat('F Y') }}</p>
                <span class="text-xs text-slate-500">{{ $b['pesanan'] }} pesanan</span>
            </div>
            <dl class="mt-2 text-sm space-y-1">
                <div class="flex justify-between"><dt class="text-slate-500">Omzet toko</dt><dd class="font-semibold">{{ $rp($b['jual']) }}</dd></div>
                <div class="flex justify-between"><dt class="text-slate-500">Potongan marketplace (est.)</dt><dd>− {{ $rp($b['fee']) }}</dd></div>
                <div class="flex justify-between"><dt class="text-slate-500">Harga beli ke Noud</dt><dd>− {{ $rp($b['beli']) }}</dd></div>
                <div class="flex justify-between pt-1 border-t border-slate-100">
                    <dt class="font-semibold">Estimasi untung</dt>
                    <dd class="font-bold {{ $b['untung'] < 0 ? 'text-red-600' : 'text-emerald-700' }}">{{ $rp($b['untung']) }}</dd>
                </div>
            </dl>
        </div>
    @empty
        <div class="bg-white rounded-2xl shadow-sm p-6 text-center text-sm text-slate-400">Belum ada penjualan.</div>
    @endforelse
</div>

<p class="text-[11px] text-slate-400 mt-2 px-1">
    Potongan marketplace adalah taksiran ±{{ rtrim(rtrim(number_format($mitra->estimasi_fee_persen, 2, ',', '.'), '0'), ',') }}%@if((float) $mitra->estimasi_fee_tetap > 0) + {{ $rp($mitra->estimasi_fee_tetap) }}/pesanan @endif.
    Angka pastinya ada di Seller Centre toko Anda; biaya iklan belum termasuk.
</p>

<h2 class="font-semibold text-sm mt-5 mb-2 px-1">Produk terlaris · 30 hari</h2>
<div class="bg-white rounded-2xl shadow-sm divide-y divide-slate-100">
    @forelse($terlaris as $i => $t)
        <div class="flex items-center gap-3 p-3">
            <span class="w-6 text-center text-sm font-bold text-slate-400">{{ $i + 1 }}</span>
            <div class="min-w-0 flex-1">
                <p class="text-sm truncate">{{ $t['nama'] }}</p>
                <p class="text-[11px] text-slate-400 font-mono">{{ $t['sku'] }}</p>
            </div>
            <span class="text-sm font-semibold">{{ rtrim(rtrim(number_format($t['qty'], 2, ',', '.'), '0'), ',') }} pcs</span>
        </div>
    @empty
        <p class="p-4 text-center text-sm text-slate-400">Belum ada.</p>
    @endforelse
</div>
@endsection
