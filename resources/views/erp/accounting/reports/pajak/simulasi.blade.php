@extends('layouts.erp')

@php
    $fmt = fn ($n) => $n < 0 ? '(' . number_format(abs($n), 0, ',', '.') . ')' : number_format($n, 0, ',', '.');
    $jt = fn ($n) => number_format($n / 1_000_000, 1, ',', '.') . ' jt';
    $persen = fn ($a, $b) => $b > 0 ? number_format($a / $b * 100, 1, ',', '.') . '%' : '—';
    $labaDasar = $tahunan['laba_sebelum_pajak'];
    $selisih = $pilihan['total_dengan_ppn'] - $sekarang;
    $ppnLabel = ['tidak' => 'Tidak dihitung', 'harga_tetap' => 'Harga jual tetap (PPN memotong laba)', 'harga_naik' => 'Harga jual naik 11% (PPN dibayar pembeli)'];
    $qs = fn (array $ubah) => route('accounting.reports.pajak.simulasi', array_merge(request()->query(), $ubah));
@endphp

@section('content')
<div class="flex items-center justify-between mb-4 gap-3 flex-wrap">
    <div>
        <h1 class="text-lg font-semibold">Simulasi Pajak Normal · PT Perorangan</h1>
        <div class="text-xs text-gray-500 mt-0.5 max-w-3xl">
            Seandainya Noud memakai pajak normal (PPh badan atas laba) dengan data ERP saat ini, dibanding PPh final 0,5% sekarang.
            Prive pemilik dianggap pengambilan dividen. Data {{ $n }} bulan ({{ $dari->translatedFormat('M Y') }} – {{ $sampai->translatedFormat('M Y') }}) disetahunkan × {{ number_format(12 / $n, 2, ',', '.') }}.
        </div>
    </div>
    <a href="{{ route('accounting.reports.pajak.index') }}" class="text-sm text-blue-600 hover:underline print:hidden">← Laporan Pajak</a>
</div>

<form method="GET" class="bg-white rounded shadow p-3 mb-4 grid grid-cols-2 md:grid-cols-4 lg:grid-cols-8 gap-3 items-end print:hidden">
    <div>
        <label class="block text-xs text-gray-500 mb-1">Dari bulan</label>
        <input type="month" name="dari" value="{{ $dari->format('Y-m') }}" min="{{ $awalData->format('Y-m') }}" class="border rounded px-2 py-1.5 text-sm w-full">
    </div>
    <div>
        <label class="block text-xs text-gray-500 mb-1">Sampai bulan</label>
        <input type="month" name="sampai" value="{{ $sampai->format('Y-m') }}" class="border rounded px-2 py-1.5 text-sm w-full">
    </div>
    <div>
        <label class="block text-xs text-gray-500 mb-1">Status PTKP</label>
        <select name="ptkp" class="border rounded px-2 py-1.5 text-sm w-full">
            @foreach(\App\Modules\Finance\Services\SimulasiPajakNormalService::PTKP as $kode => $nilai)
                <option value="{{ $kode }}" @selected($kode === $ptkpKode)>{{ $kode }} ({{ $jt($nilai) }})</option>
            @endforeach
        </select>
    </div>
    <div>
        <label class="block text-xs text-gray-500 mb-1">Gaji direktur / bulan</label>
        <input type="text" name="gaji" value="{{ $gajiDiisi ? number_format($pilihan['gaji_bulan'], 0, ',', '.') : '' }}" placeholder="otomatis (paling hemat)" class="rupiah-input border rounded px-2 py-1.5 text-sm w-full">
    </div>
    <div>
        <label class="block text-xs text-gray-500 mb-1">Pasal 31E</label>
        <select name="pasal31e" class="border rounded px-2 py-1.5 text-sm w-full">
            <option value="1" @selected($opsi['pakai_31e'])>Berlaku</option>
            <option value="0" @selected(!$opsi['pakai_31e'])>Tidak berlaku</option>
        </select>
    </div>
    <div>
        <label class="block text-xs text-gray-500 mb-1">Dividen</label>
        <select name="investasi" class="border rounded px-2 py-1.5 text-sm w-full">
            <option value="0" @selected(!$opsi['investasi'])>Dipakai pribadi (10%)</option>
            <option value="1" @selected($opsi['investasi'])>Diinvestasikan kembali (0%)</option>
        </select>
    </div>
    <div>
        <label class="block text-xs text-gray-500 mb-1">PPN (jadi PKP)</label>
        <select name="ppn" class="border rounded px-2 py-1.5 text-sm w-full">
            @foreach($ppnLabel as $k => $l)
                <option value="{{ $k }}" @selected($opsi['ppn'] === $k)>{{ $l }}</option>
            @endforeach
        </select>
    </div>
    <div class="flex gap-2 items-end">
        <div class="flex-1">
            <label class="block text-xs text-gray-500 mb-1" title="Bagian pembelian (HPP) dari supplier yang menerbitkan faktur pajak">HPP berfaktur %</label>
            <input type="text" inputmode="decimal" name="masukan" value="{{ rtrim(rtrim(number_format($opsi['masukan_persen'], 2, ',', ''), '0'), ',') }}" class="border rounded px-2 py-1.5 text-sm w-full">
        </div>
        <button class="bg-blue-600 text-white rounded px-3 py-1.5 text-sm">Hitung</button>
    </div>
</form>

{{-- Kartu ringkas --}}
<div class="grid grid-cols-2 lg:grid-cols-4 gap-3 mb-4">
    <div class="bg-white rounded shadow p-3">
        <div class="text-xs text-gray-500">Pajak sekarang (PPh final 0,5%)</div>
        <div class="text-lg font-semibold tabular-nums">{{ $fmt($sekarang) }}</div>
        <div class="text-[11px] text-gray-500 mt-1">setahun · {{ $persen($sekarang, $labaDasar) }} dari laba</div>
    </div>
    <div class="bg-white rounded shadow p-3">
        <div class="text-xs text-gray-500">Pajak normal (gaji {{ $jt($pilihan['gaji_bulan']) }}/bln)</div>
        <div class="text-lg font-semibold tabular-nums">{{ $fmt($pilihan['total_dengan_ppn']) }}</div>
        <div class="text-[11px] text-gray-500 mt-1">setahun · {{ $persen($pilihan['total_dengan_ppn'], $labaDasar) }} dari laba</div>
    </div>
    <div class="bg-white rounded shadow p-3">
        <div class="text-xs text-gray-500">Selisih per tahun</div>
        <div class="text-lg font-semibold tabular-nums {{ $selisih > 0 ? 'text-red-600' : 'text-green-700' }}">{{ $selisih > 0 ? '+' : '' }}{{ $fmt($selisih) }}</div>
        <div class="text-[11px] text-gray-500 mt-1">{{ $selisih > 0 ? 'lebih mahal' : 'lebih murah' }} dari sekarang · {{ $fmt($selisih / 12) }}/bln</div>
    </div>
    <div class="bg-white rounded shadow p-3">
        <div class="text-xs text-gray-500">Gaji paling hemat</div>
        <div class="text-lg font-semibold tabular-nums">{{ $jt($terbaik['gaji_bulan']) }}/bln</div>
        <div class="text-[11px] text-gray-500 mt-1">total pajak {{ $fmt($terbaik['total']) }}/thn{{ $opsi['ppn'] !== 'tidak' ? ' di luar PPN' : '' }}
            @if(abs($pilihan['gaji_bulan'] - $terbaik['gaji_bulan']) > 1)
                · <a href="{{ $qs(['gaji' => number_format($terbaik['gaji_bulan'], 0, ',', '.')]) }}" class="text-blue-600 hover:underline">pakai</a>
            @endif
        </div>
    </div>
</div>

<div class="grid lg:grid-cols-5 gap-4 mb-4">
    {{-- Perbandingan rinci --}}
    <div class="bg-white rounded shadow lg:col-span-3 overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-gray-50 text-xs text-gray-500">
                <tr>
                    <th class="text-left px-3 py-2">Setahun</th>
                    <th class="text-right px-3 py-2">Sekarang<br><span class="font-normal">orang pribadi 0,5%</span></th>
                    <th class="text-right px-3 py-2">PT, tanpa gaji<br><span class="font-normal">prive = dividen</span></th>
                    <th class="text-right px-3 py-2">PT, gaji {{ $jt($pilihan['gaji_bulan']) }}/bln</th>
                </tr>
            </thead>
            <tbody class="divide-y tabular-nums">
                <tr><td class="px-3 py-1.5">Omzet</td><td class="text-right px-3" colspan="3">{{ $fmt($tahunan['omzet']) }}</td></tr>
                <tr><td class="px-3 py-1.5">Laba sebelum pajak <span class="text-xs text-gray-400">(tanpa gaji pemilik)</span></td><td class="text-right px-3" colspan="3">{{ $fmt($labaDasar) }}</td></tr>
                @if($opsi['ppn'] !== 'tidak')
                    <tr><td class="px-3 py-1.5">Efek PPN ke laba</td><td class="text-right px-3 text-gray-400">—</td><td class="text-right px-3">{{ $fmt($tanpaGaji['efek_ppn_laba']) }}</td><td class="text-right px-3">{{ $fmt($pilihan['efek_ppn_laba']) }}</td></tr>
                @endif
                <tr><td class="px-3 py-1.5">Gaji direktur (pemilik)</td><td class="text-right px-3 text-gray-400">—</td><td class="text-right px-3">0</td><td class="text-right px-3">{{ $fmt($pilihan['gaji']) }}</td></tr>
                <tr><td class="px-3 py-1.5">Laba kena pajak</td><td class="text-right px-3 text-gray-400">—</td><td class="text-right px-3">{{ $fmt($tanpaGaji['laba_fiskal']) }}</td><td class="text-right px-3">{{ $fmt($pilihan['laba_fiskal']) }}</td></tr>
                <tr><td class="px-3 py-1.5">Prive (diambil pemilik)</td><td class="text-right px-3" colspan="3">{{ $fmt($tahunan['prive']) }}</td></tr>
                <tr><td class="px-3 py-1.5">Dividen <span class="text-xs text-gray-400">(prive − gaji)</span></td><td class="text-right px-3 text-gray-400">—</td><td class="text-right px-3">{{ $fmt($tanpaGaji['dividen']) }}</td><td class="text-right px-3">{{ $fmt($pilihan['dividen']) }}</td></tr>
                @if($tanpaGaji['di_atas_laba'] > 0 || $pilihan['di_atas_laba'] > 0)
                    <tr class="text-amber-700"><td class="px-3 py-1.5">Prive di atas laba setelah pajak</td><td class="text-right px-3 text-gray-400">—</td><td class="text-right px-3">{{ $fmt($tanpaGaji['di_atas_laba']) }}</td><td class="text-right px-3">{{ $fmt($pilihan['di_atas_laba']) }}</td></tr>
                @endif
                <tr class="bg-gray-50 text-xs text-gray-500"><td class="px-3 py-1" colspan="4">Pajak</td></tr>
                <tr><td class="px-3 py-1.5">PPh final 0,5% <span class="text-xs text-gray-400">(Rp500 jt pertama bebas)</span></td><td class="text-right px-3">{{ $fmt($sekarang) }}</td><td class="text-right px-3 text-gray-400">—</td><td class="text-right px-3 text-gray-400">—</td></tr>
                <tr><td class="px-3 py-1.5">PPh badan {{ $opsi['pakai_31e'] ? '(dengan 31E)' : '22%' }}</td><td class="text-right px-3 text-gray-400">—</td><td class="text-right px-3">{{ $fmt($tanpaGaji['pph_badan']) }}</td><td class="text-right px-3">{{ $fmt($pilihan['pph_badan']) }}</td></tr>
                <tr><td class="px-3 py-1.5">PPh 21 gaji ({{ $ptkpKode }})</td><td class="text-right px-3 text-gray-400">—</td><td class="text-right px-3">0</td><td class="text-right px-3">{{ $fmt($pilihan['pph21']) }}</td></tr>
                <tr><td class="px-3 py-1.5">PPh dividen {{ $opsi['investasi'] ? '(diinvestasikan, 0%)' : '10%' }}</td><td class="text-right px-3 text-gray-400">—</td><td class="text-right px-3">{{ $fmt($tanpaGaji['pph_dividen']) }}</td><td class="text-right px-3">{{ $fmt($pilihan['pph_dividen']) }}</td></tr>
                @if($opsi['ppn'] === 'harga_tetap')
                    <tr><td class="px-3 py-1.5">PPN disetor (keluar dari harga jual)</td><td class="text-right px-3 text-gray-400">—</td><td class="text-right px-3">{{ $fmt($tanpaGaji['ppn_setor']) }}</td><td class="text-right px-3">{{ $fmt($pilihan['ppn_setor']) }}</td></tr>
                @endif
                <tr class="font-semibold bg-gray-50"><td class="px-3 py-2">Total beban pajak</td><td class="text-right px-3">{{ $fmt($sekarang) }}</td><td class="text-right px-3">{{ $fmt($tanpaGaji['total_dengan_ppn']) }}</td><td class="text-right px-3">{{ $fmt($pilihan['total_dengan_ppn']) }}</td></tr>
                <tr class="text-gray-500"><td class="px-3 py-1.5">% dari laba</td><td class="text-right px-3">{{ $persen($sekarang, $labaDasar) }}</td><td class="text-right px-3">{{ $persen($tanpaGaji['total_dengan_ppn'], $labaDasar) }}</td><td class="text-right px-3">{{ $persen($pilihan['total_dengan_ppn'], $labaDasar) }}</td></tr>
                <tr><td class="px-3 py-1.5">Diterima pemilik bersih</td><td class="text-right px-3">{{ $fmt($tahunan['prive']) }}</td><td class="text-right px-3">{{ $fmt($tanpaGaji['diterima_pemilik']) }}</td><td class="text-right px-3">{{ $fmt($pilihan['diterima_pemilik']) }}</td></tr>
                @if($opsi['ppn'] === 'harga_naik')
                    <tr class="text-gray-500"><td class="px-3 py-1.5">PPN disetor (dibayar pembeli, tidak dihitung beban)</td><td class="text-right px-3">—</td><td class="text-right px-3">{{ $fmt($tanpaGaji['ppn_setor']) }}</td><td class="text-right px-3">{{ $fmt($pilihan['ppn_setor']) }}</td></tr>
                @endif
            </tbody>
        </table>
    </div>

    {{-- Pilihan gaji --}}
    <div class="bg-white rounded shadow lg:col-span-2 overflow-x-auto">
        <div class="px-3 py-2 text-xs text-gray-500 border-b">Total pajak setahun per pilihan gaji (klik untuk memakai)</div>
        <table class="w-full text-sm">
            <thead class="bg-gray-50 text-xs text-gray-500">
                <tr><th class="text-left px-3 py-1.5">Gaji/bln</th><th class="text-right px-3">PPh 21</th><th class="text-right px-3">PPh badan</th><th class="text-right px-3">PPh dividen</th><th class="text-right px-3">Total</th></tr>
            </thead>
            <tbody class="divide-y tabular-nums">
                @foreach($grid as $g)
                    @php $aktif = abs($g['gaji_bulan'] - $pilihan['gaji_bulan']) < 1; @endphp
                    <tr class="{{ $aktif ? 'bg-blue-50' : '' }}">
                        <td class="px-3 py-1"><a href="{{ $qs(['gaji' => number_format($g['gaji_bulan'], 0, ',', '.')]) }}" class="text-blue-600 hover:underline">{{ $jt($g['gaji_bulan']) }}</a></td>
                        <td class="text-right px-3">{{ $fmt($g['pph21']) }}</td>
                        <td class="text-right px-3">{{ $fmt($g['pph_badan']) }}</td>
                        <td class="text-right px-3">{{ $fmt($g['pph_dividen']) }}</td>
                        <td class="text-right px-3 font-medium">{{ $fmt($g['total']) }}</td>
                    </tr>
                @endforeach
                <tr class="bg-green-50">
                    <td class="px-3 py-1.5 font-medium">Paling hemat: {{ $jt($terbaik['gaji_bulan']) }}</td>
                    <td class="text-right px-3">{{ $fmt($terbaik['pph21']) }}</td>
                    <td class="text-right px-3">{{ $fmt($terbaik['pph_badan']) }}</td>
                    <td class="text-right px-3">{{ $fmt($terbaik['pph_dividen']) }}</td>
                    <td class="text-right px-3 font-semibold">{{ $fmt($terbaik['total']) }}</td>
                </tr>
            </tbody>
        </table>
        <div class="px-3 py-2 text-[11px] text-gray-500">Dicoba per Rp1 jt dari 0 s.d. Rp60 jt/bln; tabel menampilkan kelipatan Rp5 jt. Total di sini belum termasuk PPN.</div>
    </div>
</div>

{{-- Data per bulan --}}
<div class="bg-white rounded shadow overflow-x-auto mb-4">
    <div class="px-3 py-2 text-xs text-gray-500 border-b">Data ERP per bulan</div>
    <table class="w-full text-sm">
        <thead class="bg-gray-50 text-xs text-gray-500">
            <tr>
                <th class="text-left px-3 py-1.5">Bulan</th>
                <th class="text-right px-3">Omzet neto</th>
                <th class="text-right px-3">Laba bersih (buku)</th>
                <th class="text-right px-3">PPh final dibukukan</th>
                <th class="text-right px-3">PPh dipotong marketplace</th>
                <th class="text-right px-3">Laba sebelum pajak</th>
                <th class="text-right px-3">Prive</th>
            </tr>
        </thead>
        <tbody class="divide-y tabular-nums">
            @foreach($bulanan as $b)
                <tr>
                    <td class="px-3 py-1">{{ $b['bulan']->translatedFormat('M Y') }}</td>
                    <td class="text-right px-3">{{ $fmt($b['omzet']) }}</td>
                    <td class="text-right px-3">{{ $fmt($b['laba']) }}</td>
                    <td class="text-right px-3">{{ $fmt($b['pph_dibukukan']) }}</td>
                    <td class="text-right px-3">{{ $fmt($b['pph_dipungut']) }}</td>
                    <td class="text-right px-3">{{ $fmt($b['laba_sebelum_pajak']) }}</td>
                    <td class="text-right px-3">{{ $fmt($b['prive']) }}</td>
                </tr>
            @endforeach
            <tr class="font-semibold bg-gray-50">
                <td class="px-3 py-1.5">Disetahunkan</td>
                <td class="text-right px-3">{{ $fmt($tahunan['omzet']) }}</td>
                <td class="text-right px-3" colspan="3"></td>
                <td class="text-right px-3">{{ $fmt($labaDasar) }}</td>
                <td class="text-right px-3">{{ $fmt($tahunan['prive']) }}</td>
            </tr>
        </tbody>
    </table>
</div>

<div class="text-xs text-gray-500 space-y-1 max-w-4xl">
    <div><b>Asumsi.</b> Laba sebelum pajak = laba bersih buku + PPh final 0,5% (dibukukan dan dipotong marketplace), karena di pajak normal PPh final tidak ada. Koreksi fiskal, penyusutan fiskal, dan kompensasi rugi tidak dihitung.</div>
    <div>Pasal 31E: tarif 22% dipotong 50% untuk bagian laba dari omzet s.d. Rp4,8 M (omzet ≤ Rp50 M). Berlakunya untuk PT Perorangan di bawah PP 20/2026 masih perlu dikonfirmasi ke konsultan.</div>
    <div>Dividen = prive − gaji, dibatasi laba setelah pajak; dividen ke orang pribadi 10% final, atau 0% bila diinvestasikan kembali di Indonesia minimal 3 tahun. PPh 21: lapisan UU HPP, biaya jabatan 5% maks Rp6 jt/thn, iuran BPJS belum dihitung.</div>
    <div>PPN: tarif efektif 11%. "Harga tetap" berarti PPN diambil dari harga jual sekarang; "harga naik" berarti harga dinaikkan 11% dan volume penjualan dianggap tidak berubah. PPN masukan dihitung dari HPP × persen pembelian berfaktur.</div>
</div>
@endsection
