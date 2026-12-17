@extends('layouts.erp')

@section('content')
<div class="max-w-6xl mx-auto py-4">

    <div class="mb-5">
        <h1 class="text-lg font-semibold text-gray-800">Integrasi</h1>
        <p class="text-sm text-gray-500 mt-0.5">Aplikasi pihak ketiga yang terhubung dengan Noud ERP. Klik <b>Konfigurasi</b> untuk mengatur kredensial tiap layanan.</p>
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
        @foreach($integrations as $i)
            @include('erp.settings.integrations._card', ['i' => $i])
        @endforeach
    </div>
</div>
@endsection
