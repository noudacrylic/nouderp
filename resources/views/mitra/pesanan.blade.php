@extends('layouts.mitra')
@php $rp = fn ($v) => 'Rp ' . number_format((float) $v, 0, ',', '.'); @endphp

@section('title', 'Pesanan — NOUD Mitra')
@section('judul', 'Pesanan Toko')
@section('sub', 'Status produksi & pengiriman pesanan dari toko Anda')

@section('content')
<div class="flex gap-2 overflow-x-auto pb-2 mb-1 -mx-1 px-1">
    <a href="{{ route('mitra.pesanan') }}"
       class="shrink-0 rounded-full px-3 py-1.5 text-xs font-semibold {{ $filter ? 'bg-white text-slate-600 shadow-sm' : 'bg-blue-800 text-white' }}">Semua</a>
    @foreach(\App\Modules\Sales\Services\MitraDropshipService::FILTER_PESANAN as $key => $label)
        <a href="{{ route('mitra.pesanan', ['status' => $key]) }}"
           class="shrink-0 rounded-full px-3 py-1.5 text-xs font-semibold {{ $filter === $key ? 'bg-blue-800 text-white' : 'bg-white text-slate-600 shadow-sm' }}">{{ $label }}</a>
    @endforeach
</div>

<div class="space-y-2">
    @forelse($orders as $so)
        @php
            $link = $pelengkap['links'][$so->id] ?? null;
            [$label, $warna] = app(\App\Modules\Sales\Services\MitraDropshipService::class)
                ->statusPesanan($so, $link, isset($pelengkap['berfaktur'][$so->id]));
        @endphp
        <div class="bg-white rounded-2xl shadow-sm p-3">
            <div class="flex items-start justify-between gap-2">
                <div class="min-w-0">
                    <p class="font-semibold text-sm truncate">{{ $link?->jubelio_salesorder_no ?: $so->customer_po_number ?: $so->order_number }}</p>
                    <p class="text-[11px] text-slate-400">{{ \Illuminate\Support\Carbon::parse($so->order_date)->translatedFormat('d M Y') }}</p>
                </div>
                <span class="shrink-0 rounded-full px-2.5 py-0.5 text-[11px] font-semibold {{ $warna }}">{{ $label }}</span>
            </div>
            @if(!empty($tahan[$so->id]))
                <p class="mt-2 rounded-lg bg-red-50 text-red-700 text-[11px] p-2">⏸ Ditahan — tagihan Anda melewati batas kredit. Pesanan diproses setelah setoran diterima.</p>
            @endif
            <ul class="mt-2 space-y-0.5 text-xs text-slate-600">
                @foreach($so->items as $it)
                    <li class="flex justify-between gap-2">
                        <span class="min-w-0 truncate">{{ $it->description ?: $it->product?->name }} × {{ rtrim(rtrim(number_format($it->qty, 2, ',', '.'), '0'), ',') }}</span>
                        <span class="shrink-0">{{ (float) $it->unit_price > 0 ? $rp($it->line_total) : 'harga menyusul' }}</span>
                    </li>
                @endforeach
            </ul>
            <div class="flex justify-between mt-2 pt-2 border-t border-slate-100 text-xs">
                <span class="text-slate-500">Harga jual toko: <b class="text-slate-700">{{ $link?->mitra_nilai_jual !== null ? $rp($link->mitra_nilai_jual) : '—' }}</b></span>
                <span class="text-slate-500">Tagihan Noud: <b class="text-blue-800">{{ $rp($so->grand_total) }}</b></span>
            </div>
        </div>
    @empty
        <div class="bg-white rounded-2xl shadow-sm p-6 text-center text-sm text-slate-400">Belum ada pesanan.</div>
    @endforelse
</div>

<div class="mt-3">{{ $orders->links() }}</div>
@endsection
