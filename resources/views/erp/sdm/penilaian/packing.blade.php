@extends('layouts.erp')

@php
    $durasi = fn ($d) => \App\Modules\POS\Services\MejaPackingService::teksDurasi($d);
    $angka = fn ($v, $des = 1) => $v === null ? '—' : number_format($v, $des, ',', '.');
@endphp

@section('content')
<div class="w-full max-w-6xl px-6 py-4 space-y-4">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-xl font-bold text-gray-800">Penilaian Packing</h1>
            <p class="text-xs text-gray-500">Dari catatan Meja Packing (scan resi), Surat Jalan, absensi, dan retur ber-penyebab packing.
                Bulan pertama hanya pantauan — belum ada nilai akhir & bonus.</p>
        </div>
        <form method="GET">
            <label class="block text-xs font-semibold text-gray-600 mb-1">Bulan</label>
            <input type="month" name="bulan" value="{{ $bulan->format('Y-m') }}" onchange="this.form.submit()" class="border border-gray-200 rounded-xl px-3 py-1.5 text-sm">
        </form>
    </div>

    {{-- Ringkasan tim --}}
    <div class="grid grid-cols-2 md:grid-cols-4 gap-3">
        <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4">
            <div class="text-xs text-gray-500">Paket di-scan</div>
            <div class="text-2xl font-black">{{ $data['tim']['paket'] }}</div>
        </div>
        <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4">
            <div class="text-xs text-gray-500">Terkirim tanpa scan (pelanggaran)</div>
            <div class="text-2xl font-black {{ $data['tim']['pelanggaran'] ? 'text-red-600' : '' }}">{{ $data['mulai'] ? $data['tim']['pelanggaran'] : '—' }}</div>
        </div>
        <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4">
            <div class="text-xs text-gray-500">Pencatatan (syarat ≥ 95%)</div>
            <div class="text-2xl font-black {{ $data['tim']['pencatatan'] !== null && $data['tim']['pencatatan'] < 95 ? 'text-red-600' : 'text-emerald-700' }}">
                {{ $data['mulai'] && $data['tim']['pencatatan'] !== null ? $angka($data['tim']['pencatatan']) . '%' : '—' }}</div>
        </div>
        <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4">
            <div class="text-xs text-gray-500">Retur salah packing</div>
            <div class="text-2xl font-black {{ $data['tim']['salah'] ? 'text-red-600' : '' }}">{{ $data['tim']['salah'] }}</div>
        </div>
    </div>

    @if(!$data['mulai'])
        <div class="bg-amber-50 border border-amber-200 rounded-xl px-4 py-3 text-sm text-amber-800">
            <strong>Pelanggaran belum dihitung.</strong> Isi "Mulai berlaku" di Pengaturan bawah (tanggal kedua HP kamera terpasang) —
            sejak tanggal itu paket yang terkirim tanpa scan dibebankan ke petugas Packing yang masuk hari itu.
        </div>
    @endif

    {{-- Per petugas --}}
    <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4">
        <div class="text-sm text-gray-500 mb-2">{{ $bulan->translatedFormat('F Y') }}
            @if($berjalan)<span class="text-amber-700">· bulan berjalan, angka masih bisa berubah</span>@endif
        </div>
        @if($data['petugas']->isEmpty())
            <p class="text-sm text-gray-400">Belum ada data di bulan ini.</p>
        @else
            <table class="w-full text-sm">
                <thead class="text-xs text-gray-400 border-b border-gray-100">
                    <tr>
                        <th class="text-left font-normal py-1">Petugas</th>
                        <th class="text-right font-normal">Paket di-scan</th>
                        <th class="text-right font-normal">Tanpa scan</th>
                        <th class="text-right font-normal">Pencatatan</th>
                        <th class="text-right font-normal">Salah packing</th>
                        <th class="text-right font-normal" title="Rata-rata (waktu standar ÷ lama nyata). 1,00 = tepat standar, di atas 1 = lebih cepat.">Kecepatan</th>
                        <th class="text-left font-normal pl-4">Lama per jenis (median)</th>
                    </tr>
                </thead>
                <tbody>
                @foreach($data['petugas'] as $p)
                    <tr class="border-b border-gray-50 align-top">
                        <td class="py-2 font-semibold">{{ $p['nama'] }}</td>
                        <td class="text-right">{{ $p['paket'] }}</td>
                        <td class="text-right {{ $p['pelanggaran'] ? 'text-red-600 font-bold' : '' }}">{{ $data['mulai'] ? $p['pelanggaran'] : '—' }}</td>
                        <td class="text-right {{ $p['pencatatan'] !== null && $p['pencatatan'] < 95 ? 'text-red-600 font-bold' : '' }}">{{ $data['mulai'] && $p['pencatatan'] !== null ? $angka($p['pencatatan']) . '%' : '—' }}</td>
                        <td class="text-right {{ $p['salah'] ? 'text-red-600 font-bold' : '' }}">{{ $p['salah'] }}</td>
                        <td class="text-right font-black">{{ $p['kecepatan'] === null ? '—' : $angka($p['kecepatan'], 2) }}
                            @if($p['dinilai'])<div class="text-[10px] text-gray-400 font-normal">{{ $p['dinilai'] }} paket</div>@endif</td>
                        <td class="pl-4 text-xs text-gray-600">
                            @foreach($p['per_jenis']->where('n', '>', 0) as $j)
                                <div>{{ $j['label'] }}: <b>{{ $durasi($j['median']) }}</b> <span class="text-gray-400">({{ $j['n'] }} paket)</span></div>
                            @endforeach
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            <p class="text-[11px] text-gray-400 mt-2">Kecepatan hanya dari paket yang ditutup dengan scan kedua / tombol Selesai dan jenisnya sudah punya waktu standar.
                Paket yang ditutup karena scan paket berikutnya (lupa ditutup) tidak dipakai.</p>
        @endif
    </div>

    {{-- Pelanggaran --}}
    @if($data['pelanggaran']->isNotEmpty())
    <details class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4">
        <summary class="cursor-pointer font-semibold text-gray-700">Paket terkirim tanpa scan ({{ $data['pelanggaran']->count() }})</summary>
        <table class="w-full text-sm mt-2">
            <thead class="text-xs text-gray-400 border-b border-gray-100">
                <tr><th class="text-left font-normal py-1">Tgl Surat Jalan</th><th class="text-left font-normal">Pesanan</th><th class="text-left font-normal">Surat Jalan</th><th class="text-left font-normal">Dibebankan ke</th></tr>
            </thead>
            <tbody>
            @foreach($data['pelanggaran'] as $r)
                <tr class="border-b border-gray-50">
                    <td class="py-1">{{ \Carbon\Carbon::parse($r['tanggal'])->format('d/m') }}</td>
                    <td><a href="{{ route('sales.orders.show', $r['so_id']) }}" class="text-blue-700 hover:underline">{{ $r['order_number'] }}</a></td>
                    <td class="text-gray-500">{{ $r['delivery_number'] }}</td>
                    <td class="text-gray-600">{{ $r['petugas'] ? implode(', ', $r['petugas']) : 'tak ada petugas Packing yang absen' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </details>
    @endif

    {{-- Salah packing --}}
    @if($data['salah']->isNotEmpty())
    <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4">
        <div class="font-semibold text-gray-700 mb-2">Retur karena kesalahan packing</div>
        <table class="w-full text-sm">
            <thead class="text-xs text-gray-400 border-b border-gray-100">
                <tr><th class="text-left font-normal py-1">Tgl retur</th><th class="text-left font-normal">Retur</th><th class="text-left font-normal">Pesanan</th><th class="text-left font-normal">Keterangan</th><th class="text-left font-normal">Petugas</th></tr>
            </thead>
            <tbody>
            @foreach($data['salah'] as $s)
                <tr class="border-b border-gray-50">
                    <td class="py-1">{{ $s['retur']->return_date->format('d/m') }}</td>
                    <td><a href="{{ route('sales.returns.show', $s['retur']->id) }}" class="text-blue-700 hover:underline">{{ $s['retur']->return_number }}</a></td>
                    <td>{{ $s['retur']->salesOrder?->order_number ?? '—' }}</td>
                    <td class="text-xs text-gray-600">{{ $s['retur']->penyebab_catatan ?: '—' }}</td>
                    <td class="text-gray-600">{{ $s['petugas'] ? implode(', ', $s['petugas']) : '—' }} <span class="text-[10px] text-gray-400">({{ $s['dari'] }})</span></td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    @endif

    {{-- Pengaturan: mulai berlaku + waktu standar per jenis --}}
    <form method="POST" action="{{ route('sdm.penilaian.packing.simpan') }}" class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4 space-y-3">
        @csrf
        <div class="font-semibold text-gray-700">Pengaturan</div>
        <div>
            <label class="block text-xs font-semibold text-gray-600 mb-1">Mulai berlaku (pelanggaran tanpa scan dihitung sejak)</label>
            <input type="date" name="mulai" value="{{ $atur['mulai'] }}" class="border border-gray-200 rounded-xl px-3 py-1.5 text-sm">
        </div>
        <table class="w-full text-sm">
            <thead class="text-xs text-gray-400 border-b border-gray-100">
                <tr><th class="text-left font-normal py-1">Jenis paket</th><th class="text-right font-normal">Paket bulan ini</th>
                    <th class="text-right font-normal">Median lama (usulan)</th><th class="text-right font-normal">Waktu standar (menit)</th></tr>
            </thead>
            <tbody>
            @foreach($data['jenis'] as $j)
                <tr class="border-b border-gray-50">
                    <td class="py-1.5">{{ $j['label'] }}</td>
                    <td class="text-right">{{ $j['n'] }}</td>
                    <td class="text-right">{{ $durasi($j['median']) }}
                        @if($j['median'])<span class="text-gray-400 text-xs">≈ {{ $angka($j['median'] / 60) }} mnt</span>@endif</td>
                    <td class="text-right"><input type="text" inputmode="decimal" name="standar[{{ $j['jenis'] }}]"
                        value="{{ $atur['standar'][$j['jenis']] !== null ? str_replace('.', ',', $atur['standar'][$j['jenis']]) : '' }}"
                        class="w-24 border border-gray-200 rounded-lg px-2 py-1 text-right text-sm" placeholder="belum"></td>
                </tr>
            @endforeach
            </tbody>
        </table>
        <p class="text-[11px] text-gray-400">Jenis paket dari SKU pesanan (pesanan campuran = jenis terberat): Buble only = AS, KOIN · Buble + Kardus = TBKD, KN, TB-…T1P, RP, TS, FF ·
            Kardus sesuai produk = AM, KS · Kardus custom = NM, TH, AF, TO, BC, TB lain, CS · Packing kayu = SKU berakhiran PK / "Jasa Packing Kayu".
            Pesanan ambil di toko tidak dihitung pelanggaran.</p>
        <button class="px-4 py-2 rounded-xl bg-blue-600 text-white text-sm font-semibold">Simpan pengaturan</button>
    </form>
</div>
@endsection
