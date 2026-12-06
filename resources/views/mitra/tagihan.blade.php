@extends('layouts.mitra')
@php $rp = fn ($v) => 'Rp ' . number_format((float) $v, 0, ',', '.'); @endphp

@section('title', 'Tagihan — NOUD Mitra')
@section('judul', 'Tagihan ke Noud')
@section('sub', 'Yang ditagih hanya pesanan yang sudah selesai')

@section('content')
<div class="bg-white rounded-2xl shadow-sm p-4 mb-3">
    <p class="text-xs text-slate-500">Total yang perlu disetor</p>
    <p class="text-2xl font-bold text-slate-800">{{ $rp($ringkasan['piutang']) }}</p>
    <p class="text-xs text-slate-500 mt-1">Setor setiap <b>{{ \App\Modules\Sales\Models\MitraDropship::HARI[$mitra->hari_setor] ?? '—' }}</b> untuk pesanan yang selesai pekan sebelumnya.</p>
    @if($mitra->info_setor)
        <div class="mt-3 rounded-xl bg-blue-50 text-blue-900 text-xs p-3 whitespace-pre-line">{{ $mitra->info_setor }}</div>
    @endif
    <div class="grid grid-cols-2 gap-2 mt-3 text-xs">
        <div class="rounded-xl bg-slate-50 p-2">
            <p class="text-slate-400">Pesanan berjalan</p>
            <p class="font-semibold">{{ $ringkasan['berjalan_jumlah'] }} · {{ $rp($ringkasan['berjalan_nilai']) }}</p>
        </div>
        <div class="rounded-xl bg-slate-50 p-2">
            <p class="text-slate-400">Sisa batas kredit</p>
            <p class="font-semibold {{ ($ringkasan['sisa_kredit'] ?? 0) < 0 ? 'text-red-600' : '' }}">{{ $ringkasan['sisa_kredit'] === null ? 'Tanpa batas' : $rp($ringkasan['sisa_kredit']) }}</p>
        </div>
    </div>
</div>

<h2 class="font-semibold text-sm mb-2 px-1">Faktur belum lunas</h2>
<div class="space-y-2">
    @forelse($faktur as $f)
        <details class="bg-white rounded-2xl shadow-sm p-3">
            <summary class="flex items-center justify-between cursor-pointer list-none">
                <div>
                    <p class="font-semibold text-sm">{{ $f->invoice_number }}</p>
                    <p class="text-[11px] text-slate-400">{{ \Illuminate\Support\Carbon::parse($f->invoice_date)->translatedFormat('d M Y') }}{{ $f->notes ? ' · ' . \Illuminate\Support\Str::after($f->notes, '— ') : '' }}</p>
                </div>
                <div class="text-right">
                    <p class="font-bold text-blue-800">{{ $rp($f->remaining_amount) }}</p>
                    @if(abs($f->remaining_amount - $f->grand_total) > 0.5)
                        <p class="text-[10px] text-slate-400">dari {{ $rp($f->grand_total) }}</p>
                    @endif
                </div>
            </summary>
            <ul class="mt-2 pt-2 border-t border-slate-100 text-xs text-slate-600 space-y-0.5">
                @foreach($f->items as $it)
                    <li class="flex justify-between gap-2">
                        <span class="min-w-0 truncate">{{ $it->description }} × {{ rtrim(rtrim(number_format($it->qty, 2, ',', '.'), '0'), ',') }}</span>
                        <span class="shrink-0">{{ $rp($it->qty * $it->unit_price) }}</span>
                    </li>
                @endforeach
            </ul>
        </details>
    @empty
        <div class="bg-white rounded-2xl shadow-sm p-6 text-center text-sm text-slate-400">Tidak ada tagihan. 🎉</div>
    @endforelse
</div>

@if($akanDitagih->isNotEmpty())
    <h2 class="font-semibold text-sm mt-5 mb-2 px-1">Selesai, menunggu faktur</h2>
    <div class="bg-white rounded-2xl shadow-sm divide-y divide-slate-100">
        @foreach($akanDitagih as $l)
            <div class="flex justify-between p-3 text-sm">
                <span>{{ $l->jubelio_salesorder_no ?: $l->jubelio_salesorder_id }}</span>
                <span class="text-slate-500">{{ $rp($l->salesOrder->grand_total ?? 0) }}</span>
            </div>
        @endforeach
    </div>
@endif
@endsection
