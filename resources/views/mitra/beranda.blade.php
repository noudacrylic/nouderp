@extends('layouts.mitra')
@php $rp = fn ($v) => 'Rp ' . number_format((float) $v, 0, ',', '.'); @endphp

@section('title', 'Beranda — NOUD Mitra')
@section('judul', 'Halo, ' . auth()->user()->name)
@section('sub', 'Ringkasan toko Anda hari ini')

@section('content')
<div class="space-y-3">
    <div class="grid grid-cols-2 gap-3">
        <a href="{{ route('mitra.pesanan', ['status' => 'proses']) }}" class="bg-white rounded-2xl shadow-sm p-4">
            <p class="text-xs text-slate-500">Sedang diproses</p>
            <p class="text-2xl font-bold text-violet-700">{{ $diproses }}</p>
            <p class="text-[11px] text-slate-400">pesanan</p>
        </a>
        <a href="{{ route('mitra.pesanan', ['status' => 'kirim']) }}" class="bg-white rounded-2xl shadow-sm p-4">
            <p class="text-xs text-slate-500">Dalam pengiriman</p>
            <p class="text-2xl font-bold text-sky-700">{{ $dikirim }}</p>
            <p class="text-[11px] text-slate-400">pesanan</p>
        </a>
    </div>

    <a href="{{ route('mitra.laporan') }}" class="block bg-white rounded-2xl shadow-sm p-4">
        <p class="text-xs text-slate-500">Bulan ini</p>
        <div class="grid grid-cols-3 gap-2 mt-1">
            <div>
                <p class="text-[11px] text-slate-400">Omzet toko</p>
                <p class="font-bold">{{ $rp($bulanIni['jual'] ?? 0) }}</p>
            </div>
            <div>
                <p class="text-[11px] text-slate-400">Pesanan</p>
                <p class="font-bold">{{ $bulanIni['pesanan'] ?? 0 }}</p>
            </div>
            <div>
                <p class="text-[11px] text-slate-400">Est. untung</p>
                <p class="font-bold {{ ($bulanIni['untung'] ?? 0) < 0 ? 'text-red-600' : 'text-emerald-700' }}">{{ $rp($bulanIni['untung'] ?? 0) }}</p>
            </div>
        </div>
    </a>

    <a href="{{ route('mitra.tagihan') }}" class="block bg-white rounded-2xl shadow-sm p-4">
        <div class="flex items-center justify-between">
            <div>
                <p class="text-xs text-slate-500">Perlu disetor ke Noud</p>
                <p class="text-xl font-bold text-slate-800">{{ $rp($ringkasan['piutang'] + $modal['belum_disetor']) }}</p>
            </div>
            <span class="text-[11px] bg-blue-50 text-blue-800 rounded-full px-3 py-1">Setor tiap {{ \App\Modules\Sales\Models\MitraDropship::HARI[$mitra->hari_setor] ?? '—' }}</span>
        </div>
        @if($ringkasan['sisa_kredit'] !== null)
            <p class="text-xs mt-2 {{ $ringkasan['sisa_kredit'] < 0 ? 'text-red-600 font-semibold' : 'text-slate-500' }}">
                Sisa batas kredit: {{ $rp($ringkasan['sisa_kredit']) }}
                @if($ringkasan['sisa_kredit'] < 0) — mohon segera setor agar pesanan baru tidak tertahan. @endif
            </p>
        @endif
    </a>

    @if($modal['dicairkan'] > 0 || $modal['tabungan'] > 0)
        <a href="{{ route('mitra.tagihan') }}" class="grid grid-cols-2 gap-2 bg-white rounded-2xl shadow-sm p-4">
            <div>
                <p class="text-xs text-slate-500">Sisa pinjaman iklan</p>
                <p class="font-bold text-amber-700">{{ $rp($modal['sisa_pinjaman']) }}</p>
            </div>
            <div>
                <p class="text-xs text-slate-500">Tabungan modal</p>
                <p class="font-bold text-emerald-700">{{ $rp($modal['tabungan']) }}</p>
            </div>
        </a>
    @endif

    <a href="{{ route('mitra.katalog') }}" class="flex items-center justify-between bg-blue-800 text-white rounded-2xl shadow-sm p-4">
        <div>
            <p class="font-semibold">Katalog &amp; harga beli</p>
            <p class="text-xs text-blue-100">Lihat harga beli dan estimasi untung per produk</p>
        </div>
        <span class="text-2xl">›</span>
    </a>
</div>
@endsection
