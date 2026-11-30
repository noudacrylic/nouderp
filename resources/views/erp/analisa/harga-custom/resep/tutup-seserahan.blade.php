{{--
    Field input resep Tutup Seserahan. Layar Hitung: banyak baris ukuran (P, L, T, jumlah) — pesanan
    sering banyak ukuran masing-masing 1 pcs. Form sampel Faktor Waktu ($raw tanpa 'baris'): satu ukuran.
    Tipe & bahan berlaku untuk semua baris; bahan alas boleh beda tebal dari tutup.

    Butuh: $raw (array input sebelumnya), $materials.
--}}
@php
    $v      = fn (string $k, $d = '') => $raw[$k] ?? $d;
    $bahan  = $raw['bahan'] ?? [];
    $input  = 'border border-slate-200 rounded-xl px-3 py-2 text-sm w-full';
    $label  = 'block text-[11px] font-bold text-slate-500 mb-1';
    $rpcm   = fn ($m) => $m['price_per_cm2'] !== null ? 'Rp' . number_format($m['price_per_cm2'], 2, ',', '.') . '/cm²' : 'harga belum ada';
    $multiBaris = isset($raw['baris']);
    $baris  = collect($raw['baris'] ?? [])->map(fn ($b) => [
        'p' => (string) ($b['p'] ?? ''), 'l' => (string) ($b['l'] ?? ''), 't' => (string) ($b['t'] ?? ''), 'qty' => (string) ($b['qty'] ?? '1'),
    ])->values()->all();
    $alas   = (string) ($raw['alas'] ?? '0') === '1' ? '1' : '0';
@endphp

<div class="space-y-4" x-data="{ alas: '{{ $alas }}' }">
    @if($multiBaris)
        <div x-data="{ baris: @js($baris) }">
            <div class="grid grid-cols-[1fr_1fr_1fr_0.8fr_auto] gap-2 text-[11px] font-bold text-slate-500 mb-1">
                <div>Panjang (cm)</div><div>Lebar (cm)</div><div>Tinggi (cm)</div><div>Jumlah</div><div class="w-7"></div>
            </div>
            <template x-for="(b, i) in baris" :key="i">
                <div class="grid grid-cols-[1fr_1fr_1fr_0.8fr_auto] gap-2 mb-2 items-center">
                    <input type="text" inputmode="decimal" :name="`baris[${i}][p]`" x-model="b.p" class="{{ $input }} text-right">
                    <input type="text" inputmode="decimal" :name="`baris[${i}][l]`" x-model="b.l" class="{{ $input }} text-right">
                    <input type="text" inputmode="decimal" :name="`baris[${i}][t]`" x-model="b.t" class="{{ $input }} text-right">
                    <input type="text" inputmode="numeric" :name="`baris[${i}][qty]`" x-model="b.qty" class="{{ $input }} text-right">
                    <button type="button" @click="baris.splice(i, 1)" x-show="baris.length > 1"
                            class="w-7 h-7 rounded-lg text-slate-400 hover:text-red-600 hover:bg-red-50" title="Hapus baris">&times;</button>
                    <span x-show="baris.length <= 1" class="w-7"></span>
                </div>
            </template>
            <button type="button" @click="baris.push({ p: '', l: '', t: '', qty: '1' })"
                    class="text-xs font-semibold text-blue-600 hover:underline">+ Tambah ukuran</button>
            <p class="text-[11px] text-slate-400 mt-1">Satu baris satu ukuran. Biaya setting sekali per pesanan, dibagi total pcs semua baris.</p>
        </div>
    @else
        <div class="grid grid-cols-3 gap-3">
            @foreach(['p' => 'Panjang', 'l' => 'Lebar', 't' => 'Tinggi'] as $k => $lbl)
                <div>
                    <label class="{{ $label }}">{{ $lbl }} (cm)</label>
                    <input type="text" inputmode="decimal" name="{{ $k }}" value="{{ $v($k) }}" required class="{{ $input }} text-right">
                </div>
            @endforeach
        </div>
    @endif

    <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
        <div data-isian>
            <div class="flex items-center justify-between gap-2 mb-1"><label class="{{ $label }} !mb-0">Tipe</label>@include('erp.analisa.harga-custom._bawaan', ['field' => 'alas'])</div>
            <select name="alas" x-model="alas" class="{{ $input }}">
                <option value="0">Tutup saja</option>
                <option value="1">Tutup + alas</option>
            </select>
            <p class="text-[11px] text-slate-400 mt-1">Alas: P×L sama, tinggi 5 cm.</p>
        </div>
        <div data-isian>
            <div class="flex items-center justify-between gap-2 mb-1"><label class="{{ $label }} !mb-0">Bahan tutup</label>@include('erp.analisa.harga-custom._bawaan', ['field' => 'bahan.utama'])</div>
            <select name="bahan[utama]" required class="{{ $input }}">
                <option value="">— pilih bahan lembaran —</option>
                @foreach($materials as $m)
                    <option value="{{ $m['product_id'] }}" @selected((string) ($bahan['utama'] ?? '') === (string) $m['product_id'])>
                        {{ $m['name'] }} · {{ $rpcm($m) }}
                    </option>
                @endforeach
            </select>
        </div>
        <div data-isian x-show="alas === '1'" class="md:col-start-2">
            <div class="flex items-center justify-between gap-2 mb-1"><label class="{{ $label }} !mb-0">Bahan alas</label>@include('erp.analisa.harga-custom._bawaan', ['field' => 'bahan.alas'])</div>
            <select name="bahan[alas]" class="{{ $input }}">
                <option value="">sama dengan tutup</option>
                @foreach($materials as $m)
                    <option value="{{ $m['product_id'] }}" @selected((string) ($bahan['alas'] ?? '') === (string) $m['product_id'])>
                        {{ $m['name'] }} · {{ $rpcm($m) }}
                    </option>
                @endforeach
            </select>
            <p class="text-[11px] text-slate-400 mt-1">Mis. tutup 2 mm, alas 3 mm.</p>
        </div>
    </div>
    @if($materials->isEmpty())
        <p class="text-[11px] text-red-600">
            Belum ada bahan lembaran. Isi dulu di Pengaturan Produksi &rsaquo; Bahan Baku (produk + ukuran lembar).
        </p>
    @endif
</div>
