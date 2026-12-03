{{--
    Field input resep Nama Meja. Dipakai layar Hitung, panel Custom CRM, dan form sampel Faktor Waktu.
    Satu lembar ditekuk: 1 sisi (L) 2 tekukan, 2 sisi (V) 3 tekukan.

    Butuh: $raw (array input sebelumnya), $materials.
--}}
@php
    $v     = fn (string $k, $d = '') => $raw[$k] ?? $d;
    $bahan = $raw['bahan'] ?? [];
    $input = 'border border-slate-200 rounded-xl px-3 py-2 text-sm w-full';
    $label = 'block text-[11px] font-bold text-slate-500 mb-1';
@endphp

<div class="space-y-4">
    <div class="grid grid-cols-3 gap-3">
        <div>
            <label class="{{ $label }}">Panjang (cm)</label>
            <input type="text" inputmode="decimal" name="p" value="{{ $v('p') }}" required class="{{ $input }} text-right">
        </div>
        <div>
            <label class="{{ $label }}">Tinggi muka (cm)</label>
            <input type="text" inputmode="decimal" name="t" value="{{ $v('t', '7') }}" class="{{ $input }} text-right">
        </div>
        <div data-isian>
            <div class="flex items-center justify-between gap-2 mb-1"><label class="{{ $label }} !mb-0">Model</label>@include('erp.analisa.harga-custom._bawaan', ['field' => 'sisi'])</div>
            <select name="sisi" class="{{ $input }}">
                <option value="1">1 sisi (L)</option>
                <option value="2" @selected((string) ($raw['sisi'] ?? '1') === '2')>2 sisi (V)</option>
            </select>
        </div>
    </div>
    <p class="text-[11px] text-slate-400 -mt-2">Ready: tinggi 7 × panjang 20 / 25 / 30 cm. 1 sisi = 2 tekukan, 2 sisi = 3 tekukan.</p>

    <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
        <div data-isian>
            <div class="flex items-center justify-between gap-2 mb-1"><label class="{{ $label }} !mb-0">Bahan</label>@include('erp.analisa.harga-custom._bawaan', ['field' => 'bahan.utama'])</div>
            @include('erp.analisa.harga-custom._pilih-bahan', ['name' => 'bahan[utama]', 'selected' => $bahan['utama'] ?? ''])
            <p class="text-[11px] text-slate-400 mt-1">Ready: 2 mm bening.</p>
        </div>
    </div>
    @if($materials->isEmpty())
        <p class="text-[11px] text-red-600">
            Belum ada bahan lembaran. Isi dulu di Pengaturan Produksi &rsaquo; Bahan Baku (produk + ukuran lembar).
        </p>
    @endif
</div>
