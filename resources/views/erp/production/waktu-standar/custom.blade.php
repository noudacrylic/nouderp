@extends('layouts.erp')

@section('content')
@php
    $f = fn ($v, $d = 2) => $v === null ? '—' : number_format((float) $v, $d, ',', '.');
    $angka = fn ($v) => \App\Modules\Production\Services\WaktuCustomService::angka((float) $v);
    $teks  = fn ($m) => \App\Modules\Production\Services\PenilaianKinerjaService::teksMenit((float) $m);
    $op    = fn ($b) => route('production.orders.show', $b['order']->id) . '#ukuran-custom';
@endphp
<div class="w-full px-6 py-4">
    <h1 class="text-xl font-bold text-gray-800">Waktu Standar — Assembling</h1>
    @include('erp.production.waktu-standar._tab', ['aktif' => 'custom'])
    <p class="text-xs text-gray-500 max-w-4xl mb-3">
        Produk custom bebas (CS1–CS6) tidak punya waktu standar per SKU. Targetnya dihitung dari ukuran, memakai rumus rakit Harga Custom.
        Di sini rumus dibandingkan dengan timer nyata. Semua masih <b>pantauan</b>: OP custom belum ikut nilai dan bonus.
    </p>

    <form method="GET" class="mb-4 text-sm">
        <select name="hari" onchange="this.form.submit()" class="border border-gray-200 rounded-xl px-3 py-2">
            @foreach([60 => '2 bulan', 90 => '3 bulan', 150 => '5 bulan', 365 => '1 tahun'] as $v => $l)
                <option value="{{ $v }}" @selected($hari === $v)>{{ $l }} terakhir</option>
            @endforeach
        </select>
    </form>

    @foreach($kategori as $k)
        <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4 mb-4">
            <div class="flex flex-wrap items-center justify-between gap-3 mb-2">
                <div>
                    <h2 class="font-bold text-gray-800">{{ $k['kategori']->name }}</h2>
                    <p class="text-xs text-gray-500">
                        @if($k['usulan'] !== null)
                            Waktu nyata <b>{{ $f($k['usulan']) }}×</b> rumus, dari {{ $k['n'] }} OP acuan.
                            {{ $k['cukup'] ? 'Sampel sudah cukup untuk mengoreksi rumus.' : 'Sampel belum cukup (minimal ' . $minSampel . ').' }}
                        @else
                            Belum ada OP yang layak jadi acuan.
                        @endif
                        Faktor rakit yang dipakai sekarang: <b>{{ $f($k['faktor']) }}</b>
                        · <a href="{{ route('analisa.harga-custom.faktor', ['kategori' => $k['kategori']->code]) }}" class="text-blue-600 hover:underline">ubah faktor</a>
                        <span class="text-gray-400">(ikut mengubah harga custom jenis ini)</span>
                    </p>
                </div>
                <form method="POST" action="{{ route('production.waktu-standar.custom.target', $k['kategori']->id) }}">
                    @csrf
                    <input type="hidden" name="aktif" value="{{ $k['kategori']->target_waktu_aktif ? 0 : 1 }}">
                    <span class="text-xs {{ $k['kategori']->target_waktu_aktif ? 'text-emerald-700' : 'text-gray-500' }} font-semibold mr-2">
                        {{ $k['kategori']->target_waktu_aktif ? 'Target tampil di kartu' : 'Target belum tampil di kartu' }}</span>
                    <button class="border border-gray-300 text-gray-700 hover:bg-gray-50 px-3 py-1.5 rounded-lg text-xs font-semibold">
                        {{ $k['kategori']->target_waktu_aktif ? 'Sembunyikan' : 'Tampilkan' }}</button>
                </form>
            </div>
            <table class="w-full text-sm">
                <thead><tr class="text-xs text-gray-500 border-b border-gray-100">
                    <th class="text-left py-1">Order produksi</th><th class="text-left">Ukuran</th><th class="text-left">Pelaksana</th>
                    <th class="text-right">Rumus</th><th class="text-right">Timer</th><th class="text-right">Timer ÷ rumus</th><th class="text-left pl-4">Acuan</th><th></th>
                </tr></thead>
                <tbody class="divide-y divide-gray-50">
                    @foreach($k['baris'] as $b)
                        <tr class="{{ $b['acuan'] ? '' : 'text-gray-400' }}">
                            <td class="py-1.5 whitespace-nowrap"><a href="{{ $op($b) }}" class="text-blue-600 hover:underline">{{ $b['order']->order_number }}</a> <span class="text-xs text-gray-400">{{ $b['selesai']?->format('d/m') }}</span></td>
                            <td>{{ $b['baris']->map(fn ($x) => $angka($x['model']->qty) . ' × ' . $x['ukuran'])->implode('; ') }}</td>
                            <td>{{ $b['pelaksana'] ?: '—' }}</td>
                            <td class="text-right whitespace-nowrap">{{ $teks($b['rumus']) }}</td>
                            <td class="text-right whitespace-nowrap">{{ $teks($b['menit']) }}</td>
                            <td class="text-right font-semibold">{{ $b['rasio'] !== null ? $f($b['rasio']) . '×' : '—' }}</td>
                            <td class="pl-4 text-xs">{{ $b['acuan'] ? 'ya' : ($b['dicoret'] ? 'dicoret' : ($b['campur'] ? 'OP campur produk lain' : ($b['percobaan'] ? 'pelaksana percobaan' : 'tak wajar'))) }}</td>
                            <td class="text-right">
                                <form method="POST" action="{{ route('production.waktu-standar.sampel.coret', $b['step_ids'][0]) }}">
                                    @csrf
                                    <input type="hidden" name="coret" value="{{ $b['dicoret'] ? 0 : 1 }}">
                                    <button class="text-xs text-gray-500 hover:underline">{{ $b['dicoret'] ? 'pulihkan' : 'coret' }}</button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endforeach

    @if($belum->isNotEmpty())
        <div class="bg-white rounded-2xl border border-amber-200 shadow-sm p-4 mb-4">
            <h2 class="font-bold text-gray-800 mb-1">Ukuran belum diisi ({{ $belum->count() }})</h2>
            <p class="text-xs text-gray-500 mb-2">OP custom yang sudah selesai dirakit. Klik nomornya untuk mengisi; setelah terisi otomatis jadi bahan belajar.</p>
            <table class="w-full text-sm">
                <tbody class="divide-y divide-gray-50">
                    @foreach($belum as $b)
                        <tr>
                            <td class="py-1.5 pr-3 whitespace-nowrap"><a href="{{ $op($b) }}" class="text-blue-600 hover:underline">{{ $b['order']->order_number }}</a> <span class="text-xs text-gray-400">{{ $b['selesai']?->format('d/m') }}</span></td>
                            <td class="text-gray-700">{{ $b['pesanan'] ?: '—' }}</td>
                            <td class="whitespace-nowrap px-3">{{ $b['pelaksana'] }}</td>
                            <td class="text-right whitespace-nowrap">{{ $teks($b['menit']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if($tanpaRumus->isNotEmpty())
        <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4">
            <h2 class="font-bold text-gray-800 mb-1">Belum ada rumus waktunya</h2>
            <p class="text-xs text-gray-500 mb-2">Kalau namanya berulang dengan menit/pcs yang mirip, lebih tepat dibuatkan SKU dan waktu standar biasa.</p>
            <table class="w-full text-sm">
                <tbody class="divide-y divide-gray-50">
                    @foreach($tanpaRumus->sortBy(fn ($b) => mb_strtolower($b['baris']->pluck('ukuran')->implode('; '))) as $b)
                        <tr>
                            <td class="py-1.5">{{ $b['baris']->pluck('ukuran')->implode('; ') }}</td>
                            <td class="whitespace-nowrap"><a href="{{ $op($b) }}" class="text-blue-600 hover:underline">{{ $b['order']->order_number }}</a> <span class="text-xs text-gray-400">{{ $b['selesai']?->format('d/m') }}</span></td>
                            <td>{{ $b['pelaksana'] }}</td>
                            <td class="text-right whitespace-nowrap">{{ $angka($b['pcs']) }} pcs</td>
                            <td class="text-right whitespace-nowrap">{{ $teks($b['menit']) }}</td>
                            <td class="text-right whitespace-nowrap font-semibold">{{ $b['pcs'] > 0 ? $f($b['menit'] / $b['pcs'], 1) . ' mnt/pcs' : '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
