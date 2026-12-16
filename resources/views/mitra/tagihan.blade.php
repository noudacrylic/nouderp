@extends('layouts.mitra')
@php $rp = fn ($v) => 'Rp ' . number_format((float) $v, 0, ',', '.'); @endphp

@section('title', 'Tagihan — NOUD Mitra')
@section('judul', 'Tagihan ke Noud')
@section('sub', 'Yang ditagih hanya pesanan yang sudah selesai')

@section('content')
<div class="bg-white rounded-2xl shadow-sm p-4 mb-3">
    @php $totalSetor = $ringkasan['piutang'] + $modal['belum_disetor']; @endphp
    <p class="text-xs text-slate-500">Total yang perlu disetor</p>
    <p class="text-2xl font-bold text-slate-800">{{ $rp($totalSetor) }}</p>
    @if($modal['belum_disetor'] > 0)
        <div class="mt-1 text-xs text-slate-500 space-y-0.5">
            <p class="flex justify-between"><span>Faktur dropship</span><span>{{ $rp($ringkasan['piutang']) }}</span></p>
            <p class="flex justify-between"><span>Disisihkan ({{ $modal['sisa_pinjaman'] > 0 ? 'cicilan pinjaman iklan' : 'tabungan modal' }})</span><span>{{ $rp($modal['belum_disetor']) }}</span></p>
        </div>
    @endif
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

<details class="bg-white rounded-2xl shadow-sm p-4 mb-3" @if($errors->any()) open @endif>
    <summary class="font-semibold text-sm text-blue-800 cursor-pointer list-none flex justify-between items-center">
        <span>⬆ Kirim bukti setor</span><span class="text-slate-400">›</span>
    </summary>
    <form method="POST" action="{{ route('mitra.setoran') }}" enctype="multipart/form-data" class="mt-3 space-y-3 text-sm">
        @csrf
        <div class="grid grid-cols-2 gap-2">
            <label class="block">
                <span class="text-xs text-slate-500">Tanggal transfer</span>
                <input type="date" name="tanggal" required max="{{ now()->toDateString() }}" value="{{ old('tanggal', now()->toDateString()) }}"
                       class="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2">
            </label>
            <label class="block">
                <span class="text-xs text-slate-500">Jumlah (Rp)</span>
                <input type="text" name="jumlah" required inputmode="numeric" value="{{ old('jumlah', $totalSetor > 0 ? number_format($totalSetor, 0, ',', '.') : '') }}"
                       class="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2 text-right">
            </label>
        </div>
        <label class="block">
            <span class="text-xs text-slate-500">Foto / PDF bukti transfer</span>
            <input type="file" name="bukti" required accept="image/*,application/pdf" class="mt-1 block w-full text-xs">
        </label>
        <label class="block">
            <span class="text-xs text-slate-500">Catatan (opsional)</span>
            <input type="text" name="catatan" maxlength="500" value="{{ old('catatan') }}" class="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2">
        </label>
        @if($errors->any())
            <p class="text-xs text-red-600">{{ $errors->first() }}</p>
        @endif
        <button class="w-full bg-blue-800 text-white font-semibold rounded-xl py-2.5">Kirim</button>
    </form>
</details>

@if($modal['dicairkan'] > 0 || $modal['tabungan'] > 0)
    <div class="bg-white rounded-2xl shadow-sm p-4 mb-3">
        <h2 class="font-semibold text-sm mb-2">Pinjaman iklan &amp; tabungan modal</h2>
        <div class="grid grid-cols-2 gap-2 text-xs">
            <div class="rounded-xl bg-amber-50 p-2">
                <p class="text-slate-500">Sisa pinjaman iklan</p>
                <p class="font-bold text-amber-800">{{ $rp($modal['sisa_pinjaman']) }}</p>
                <p class="text-[10px] text-slate-400">dari {{ $rp($modal['dicairkan']) }}</p>
            </div>
            <div class="rounded-xl bg-emerald-50 p-2">
                <p class="text-slate-500">Tabungan modal Anda</p>
                <p class="font-bold text-emerald-800">{{ $rp($modal['tabungan']) }}</p>
                <p class="text-[10px] text-slate-400">untuk modal usaha Anda nanti</p>
            </div>
        </div>
        @if($mutasi->isNotEmpty())
            <ul class="mt-3 divide-y divide-slate-100 text-xs">
                @foreach($mutasi as $m)
                    <li class="flex justify-between py-1.5">
                        <span>{{ $m->tanggal->translatedFormat('d M Y') }} · {{ (\App\Modules\Sales\Models\MitraModalMutasi::JENIS[$m->jenis] ?? [$m->jenis])[0] }}</span>
                        <span class="font-semibold">{{ $rp($m->jumlah) }}</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
@endif

@if($setoran->isNotEmpty())
    <h2 class="font-semibold text-sm mb-2 px-1">Riwayat setor</h2>
    <div class="bg-white rounded-2xl shadow-sm divide-y divide-slate-100 mb-4">
        @foreach($setoran as $st)
            @php [$stLabel, $stWarna] = \App\Modules\Sales\Models\MitraSetoran::STATUS[$st->status] ?? [$st->status, 'bg-slate-100']; @endphp
            <div class="p-3 text-sm">
                <div class="flex justify-between items-center gap-2">
                    <div>
                        <p class="font-semibold">{{ $rp($st->jumlah) }}</p>
                        <p class="text-[11px] text-slate-400">{{ $st->tanggal->translatedFormat('d M Y') }} · <a href="{{ route('mitra.setoran.bukti', $st->id) }}" class="underline" target="_blank">bukti</a></p>
                    </div>
                    <span class="rounded-full px-2.5 py-0.5 text-[11px] font-semibold {{ $stWarna }}">{{ $stLabel }}</span>
                </div>
                @if($st->status === 'ditolak' && $st->alasan_tolak)
                    <p class="mt-1 text-xs text-red-600">Alasan: {{ $st->alasan_tolak }}</p>
                @endif
            </div>
        @endforeach
    </div>
@endif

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
