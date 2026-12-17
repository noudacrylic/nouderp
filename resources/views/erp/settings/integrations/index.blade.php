@extends('layouts.erp')

@section('content')
<div class="max-w-6xl mx-auto py-4">

    <div class="mb-5">
        <h1 class="text-lg font-semibold text-gray-800">Integrasi</h1>
        <p class="text-sm text-gray-500 mt-0.5">Aplikasi pihak ketiga yang terhubung dengan Noud ERP. Klik <b>Konfigurasi</b> untuk mengatur kredensial tiap layanan.</p>
    </div>

    @php
        // Kartu nonaktif (QRISLY, RajaOngkir, Biteship, KiriminAja, ...) dilipat ke bawah
        // supaya halaman fokus ke yang dipakai; tetap bisa dibuka bila suatu saat perlu.
        [$dipakai, $tidakDipakai] = collect($integrations)->partition(fn ($i) => $i['active']);
    @endphp

    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
        @foreach($dipakai as $i)
            @include('erp.settings.integrations._card', ['i' => $i])
        @endforeach
    </div>

    @if($tidakDipakai->isNotEmpty())
        <details class="mt-6">
            <summary class="cursor-pointer select-none text-sm font-semibold text-gray-500 hover:text-gray-700">
                Tidak dipakai ({{ $tidakDipakai->count() }})
                <span class="font-normal text-xs text-gray-400">— {{ $tidakDipakai->pluck('name')->join(', ') }}</span>
            </summary>
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 mt-3 opacity-75">
                @foreach($tidakDipakai as $i)
                    @include('erp.settings.integrations._card', ['i' => $i])
                @endforeach
            </div>
        </details>
    @endif
</div>
@endsection
