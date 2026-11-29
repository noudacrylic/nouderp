@extends('layouts.erp')

@php
    $warnaTingkat = function ($t) use ($tingkat) {
        $i = $t ? $tingkat->search(fn ($x) => $x['label'] === $t['label']) : false;
        return ['bg-emerald-100 text-emerald-800', 'bg-blue-100 text-blue-800', 'bg-amber-100 text-amber-800', 'bg-red-100 text-red-800'][$i === false ? 9 : $i] ?? 'bg-gray-200 text-gray-800';
    };
@endphp

@section('content')
<div class="w-full max-w-5xl px-6 py-4 space-y-4">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-xl font-bold text-gray-800">Penilaian Karyawan — Ringkasan</h1>
            <p class="text-xs text-gray-500">Semua karyawan yang sudah punya penilaian. Klik nama untuk rapor rinci. Divisi lain menyusul.</p>
        </div>
        <form method="GET">
            <label class="block text-xs font-semibold text-gray-600 mb-1">Bulan</label>
            <input type="month" name="bulan" value="{{ $bulan->format('Y-m') }}" onchange="this.form.submit()" class="border border-gray-200 rounded-xl px-3 py-1.5 text-sm">
        </form>
    </div>

    <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4">
        <div class="text-sm text-gray-500 mb-2">{{ $bulan->translatedFormat('F Y') }}
            @if($berjalan)<span class="text-amber-700">· bulan berjalan, nilai masih bisa berubah</span>@endif
        </div>
        @if($baris->isEmpty())
            <p class="text-sm text-gray-400">Belum ada penilaian di bulan ini.</p>
        @else
            <table class="w-full text-sm">
                <thead class="text-xs text-gray-400 border-b border-gray-100">
                    <tr><th class="text-left font-normal py-1">Divisi</th><th class="text-left font-normal">Nama</th>
                        <th class="text-right font-normal">Nilai</th><th class="text-left font-normal pl-4">Tingkat</th><th class="text-left font-normal">Dasar</th></tr>
                </thead>
                <tbody>
                @foreach($baris as $b)
                    <tr class="border-b border-gray-50">
                        <td class="py-2 text-gray-500">{{ $b['divisi'] }}</td>
                        <td class="font-semibold"><a href="{{ $b['url'] }}" class="text-blue-700 hover:underline">{{ $b['nama'] }}</a></td>
                        <td class="text-right font-black">{{ $b['nilai'] === null ? '—' : number_format($b['nilai'], 2, ',', '.') }}</td>
                        <td class="pl-4">@if($b['tingkat'])<span class="px-2 py-0.5 rounded-lg text-xs font-bold {{ $warnaTingkat($b['tingkat']) }}">{{ $b['tingkat']['label'] }}</span>@endif</td>
                        <td class="text-xs text-gray-500">{{ $b['ukuran'] }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </div>
</div>
@endsection
