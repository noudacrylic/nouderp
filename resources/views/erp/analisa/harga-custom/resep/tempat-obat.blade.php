{{--
    Field input resep Tempat Obat. Dipakai layar Hitung dan form sampel Faktor Waktu.
    Satu bahan untuk semua bagian (kantong selalu sama dengan body, keputusan pemilik 29 Nov).
    Varian tanpa kantong: panel kantong & tambahan 0,5 cm tidak dihitung.

    Butuh: $raw (array input sebelumnya), $materials.
--}}
@php
    $v     = fn (string $k, $d = '') => $raw[$k] ?? $d;
    $bahan = $raw['bahan'] ?? [];
    $input = 'border border-slate-200 rounded-xl px-3 py-2 text-sm w-full';
    $label = 'block text-[11px] font-bold text-slate-500 mb-1';
    $rpcm  = fn ($m) => $m['price_per_cm2'] !== null ? 'Rp' . number_format($m['price_per_cm2'], 2, ',', '.') . '/cm²' : 'harga belum ada';
@endphp

<div class="space-y-4">
    <div class="grid grid-cols-3 gap-3">
        @foreach(['p' => 'Panjang', 'l' => 'Lebar', 't' => 'Tinggi'] as $k => $lbl)
            <div>
                <label class="{{ $label }}">{{ $lbl }} (cm)</label>
                <input type="text" inputmode="decimal" name="{{ $k }}" value="{{ $v($k) }}" required class="{{ $input }} text-right">
            </div>
        @endforeach
    </div>
    <p class="text-[11px] text-slate-400 -mt-2">Ready: 19 × 8 × 6 cm (panjang ke belakang, lebar = sisi depan berkantong).</p>

    <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
        <div data-isian>
            <div class="flex items-center justify-between gap-2 mb-1"><label class="{{ $label }} !mb-0">Varian</label>@include('erp.analisa.harga-custom._bawaan', ['field' => 'kantong'])</div>
            <select name="kantong" class="{{ $input }}">
                <option value="1">Pakai kantong</option>
                <option value="0" @selected((string) ($raw['kantong'] ?? '1') === '0')>Tanpa kantong</option>
            </select>
            <p class="text-[11px] text-slate-400 mt-1">Pakai kantong: bawah & samping P + 0,5 cm.</p>
        </div>
        <div data-isian>
            <div class="flex items-center justify-between gap-2 mb-1"><label class="{{ $label }} !mb-0">Bahan</label>@include('erp.analisa.harga-custom._bawaan', ['field' => 'bahan.utama'])</div>
            <select name="bahan[utama]" required class="{{ $input }}">
                <option value="">— pilih bahan lembaran —</option>
                @foreach($materials as $m)
                    <option value="{{ $m['product_id'] }}" @selected((string) ($bahan['utama'] ?? '') === (string) $m['product_id'])>
                        {{ $m['name'] }} · {{ $rpcm($m) }}
                    </option>
                @endforeach
            </select>
            <p class="text-[11px] text-slate-400 mt-1">Semua bagian satu bahan, termasuk kantong.</p>
        </div>
    </div>
    @if($materials->isEmpty())
        <p class="text-[11px] text-red-600">
            Belum ada bahan lembaran. Isi dulu di Pengaturan Produksi &rsaquo; Bahan Baku (produk + ukuran lembar).
        </p>
    @endif
</div>
