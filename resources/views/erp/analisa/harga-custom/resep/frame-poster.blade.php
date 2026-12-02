{{--
    Field input resep Frame Poster. Dipakai layar Hitung, panel Custom CRM, dan form sampel Faktor Waktu.
    Dua lembar (depan + belakang) satu bahan; jumlah pen diisi per pesanan (frame besar sering 6).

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
        @foreach(['p' => 'Panjang', 'l' => 'Lebar'] as $k => $lbl)
            <div>
                <label class="{{ $label }}">{{ $lbl }} (cm)</label>
                <input type="text" inputmode="decimal" name="{{ $k }}" value="{{ $v($k) }}" required class="{{ $input }} text-right">
            </div>
        @endforeach
        <div>
            <label class="{{ $label }}">Jumlah pen</label>
            <input type="text" inputmode="numeric" name="pen" value="{{ $v('pen', '4') }}" class="{{ $input }} text-right">
        </div>
    </div>
    <p class="text-[11px] text-slate-400 -mt-2">Ukuran akrilik (bukan ukuran poster). Frame besar biasanya 6 pen.</p>

    <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
        <div data-isian>
            <div class="flex items-center justify-between gap-2 mb-1"><label class="{{ $label }} !mb-0">Bahan</label>@include('erp.analisa.harga-custom._bawaan', ['field' => 'bahan.utama'])</div>
            @include('erp.analisa.harga-custom._pilih-bahan', ['name' => 'bahan[utama]', 'selected' => $bahan['utama'] ?? ''])
            <p class="text-[11px] text-slate-400 mt-1">Depan & belakang satu bahan. Ready: 2 mm bening.</p>
        </div>
    </div>
    @if($materials->isEmpty())
        <p class="text-[11px] text-red-600">
            Belum ada bahan lembaran. Isi dulu di Pengaturan Produksi &rsaquo; Bahan Baku (produk + ukuran lembar).
        </p>
    @endif
</div>
