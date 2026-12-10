{{--
    Field input resep Box Charger. Dipakai layar Hitung, panel Custom CRM, dan form sampel Faktor Waktu.
    Jumlah kotak kesamping × kebawah + ukuran SATU kotak (atau ukuran luar total, ukuran=luar).
    Bahan dipilih per bagian: body (semua panel) dan pintu.

    Butuh: $raw (array input sebelumnya), $materials.
--}}
@php
    $v     = fn (string $k, $d = '') => $raw[$k] ?? $d;
    $bahan = $raw['bahan'] ?? [];
    $input = 'border border-slate-200 rounded-xl px-3 py-2 text-sm w-full';
    $label = 'block text-[11px] font-bold text-slate-500 mb-1';
@endphp

<div class="space-y-4">
    <div class="grid grid-cols-2 gap-3">
        <div>
            <label class="{{ $label }}">Kotak kesamping</label>
            <input type="text" inputmode="numeric" name="kolom" value="{{ $v('kolom') }}" required class="{{ $input }} text-right">
        </div>
        <div>
            <label class="{{ $label }}">Kotak kebawah</label>
            <input type="text" inputmode="numeric" name="baris" value="{{ $v('baris') }}" required class="{{ $input }} text-right">
        </div>
    </div>

    <div class="grid grid-cols-3 gap-3">
        <div class="col-span-2">
            <label class="{{ $label }}">Ukuran yang diisi</label>
            <select name="ukuran" class="{{ $input }}">
                <option value="dalam" @selected($v('ukuran', 'dalam') !== 'luar')>Dalam — ukuran SATU kotak</option>
                <option value="luar" @selected($v('ukuran') === 'luar')>Luar — lebar × kedalaman × tinggi total lemari</option>
            </select>
        </div>
        <div>
            <label class="{{ $label }}">Tinggi header (cm)</label>
            <input type="text" inputmode="decimal" name="branding" value="{{ $v('branding', '15') }}" class="{{ $input }} text-right">
        </div>
    </div>

    <div class="grid grid-cols-3 gap-3">
        <div>
            <label class="{{ $label }}">Pintu</label>
            <select name="pintu" class="{{ $input }}">
                <option value="ya">Pakai pintu</option>
                <option value="tidak" @selected($v('pintu') === 'tidak')>Tanpa pintu</option>
            </select>
        </div>
        <div>
            <label class="{{ $label }}">Colokan</label>
            <select name="colokan" class="{{ $input }}">
                <option value="ya">Pakai colokan</option>
                <option value="tidak" @selected($v('colokan') === 'tidak')>Tanpa colokan</option>
            </select>
        </div>
        <div>
            <label class="{{ $label }}">Tinggi kaki (cm)</label>
            <input type="text" inputmode="decimal" name="kaki" value="{{ $v('kaki', '1,5') }}" class="{{ $input }} text-right">
        </div>
    </div>

    <div class="grid grid-cols-4 gap-3">
        @foreach(['p' => 'Panjang / lebar', 'l' => 'Kedalaman', 't' => 'Tinggi'] as $k => $lbl)
            <div>
                <label class="{{ $label }}">{{ $lbl }} (cm)</label>
                <input type="text" inputmode="decimal" name="{{ $k }}" value="{{ $v($k) }}" required class="{{ $input }} text-right">
            </div>
        @endforeach
        <div>
            <label class="{{ $label }}">Tebal (mm)</label>
            <input type="text" inputmode="decimal" name="tebal" value="{{ $v('tebal', '3') }}" class="{{ $input }} text-right">
        </div>
    </div>
    <p class="text-[11px] text-slate-400 -mt-2">
        Tinggi header = tempat tulisan/branding di atas (bawaan 15, isi 0 bila tanpa header). Dalam: ukuran SATU kotak, mis. 2 × 4 kotak @ 20 × 15 × 15 cm, 3 mm → luar 40,9 × 20,3 × 78 cm.
        Luar: ukuran total dari pelanggan; tinggi sudah termasuk tinggi kaki + tinggi header, kedalaman termasuk ruang kabel 5 cm (tanpa colokan: tanpa ruang kabel) — ukuran kotak dihitung otomatis.
    </p>

    <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
        <div data-isian>
            <div class="flex items-center justify-between gap-2 mb-1"><label class="{{ $label }} !mb-0">Bahan body</label>@include('erp.analisa.harga-custom._bawaan', ['field' => 'bahan.utama'])</div>
            @include('erp.analisa.harga-custom._pilih-bahan', ['name' => 'bahan[utama]', 'selected' => $bahan['utama'] ?? ''])
            <p class="text-[11px] text-slate-400 mt-1">Ready: 3 mm putih kapur.</p>
        </div>
        <div data-isian>
            <div class="flex items-center justify-between gap-2 mb-1"><label class="{{ $label }} !mb-0">Bahan pintu</label>@include('erp.analisa.harga-custom._bawaan', ['field' => 'bahan.pintu'])</div>
            @include('erp.analisa.harga-custom._pilih-bahan', ['name' => 'bahan[pintu]', 'selected' => $bahan['pintu'] ?? '', 'kosong' => 'sama dengan body'])
            <p class="text-[11px] text-slate-400 mt-1">Ready: 3 mm bening.</p>
        </div>
    </div>
    @if($materials->isEmpty())
        <p class="text-[11px] text-red-600">
            Belum ada bahan lembaran. Isi dulu di Pengaturan Produksi &rsaquo; Bahan Baku (produk + ukuran lembar).
        </p>
    @endif
</div>
