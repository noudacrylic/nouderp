{{--
    Pilihan bahan lembaran yang bisa dicari: tampil SKU (pemilik terbiasa SKU, lebih ringkas),
    cari cocok ke SKU maupun nama. Nilai dikirim lewat input tersembunyi $name; tiap ganti pilihan
    memicu event 'change' di input itu (dipakai tombol "Jadikan bawaan").

    Butuh: $materials, $name (mis. 'bahan[utama]'), $selected (product_id / ''),
    opsional $kosong (label pilihan kosong, mis. 'sama dengan body'; null = wajib pilih),
    opsional $nonaktif (ekspresi Alpine, mis. '!beda').
    Fungsi pilihBahan() dari _pilih-bahan-js (layar Analisa: di sini; CRM: di _custom).
--}}
@php
    $opsi = collect($materials)->map(fn ($m) => [
        'id'   => (string) $m['product_id'],
        'sku'  => (string) ($m['sku'] ?: $m['name']),
        'nama' => (string) $m['name'],
        'rp'   => $m['price_per_cm2'] !== null ? 'Rp' . number_format($m['price_per_cm2'], 2, ',', '.') . '/cm²' : 'harga belum ada',
    ])->values();
    $kosong   = $kosong ?? null;
    $nonaktif = $nonaktif ?? null;
@endphp
@once
    @include('erp.analisa.harga-custom._pilih-bahan-js')
@endonce
<div class="relative" x-data="pilihBahan(@js($opsi), @js((string) ($selected ?? '')), @js($kosong))" @click.outside="buka = false" @keydown.escape="buka = false">
    <input type="hidden" name="{{ $name }}" x-ref="nilai" :value="nilai" data-bahan @if($nonaktif) x-bind:disabled="{{ $nonaktif }}" @endif>
    <button type="button" @click="bukaDaftar()" @if($nonaktif) x-bind:disabled="{{ $nonaktif }}" @endif
            class="border border-slate-200 rounded-xl px-3 py-2 text-sm w-full text-left flex items-center justify-between gap-2 bg-white disabled:opacity-50">
        <span class="truncate" :class="nilai ? 'font-semibold text-slate-800' : 'text-slate-400'" x-text="tampil()"></span>
        <span class="text-slate-400 text-xs">&#9662;</span>
    </button>
    <div x-show="buka" x-cloak
         class="absolute z-30 mt-1 w-full min-w-[14rem] bg-white border border-slate-200 rounded-xl shadow-lg overflow-hidden">
        <input type="text" x-ref="cari" x-model="cari" placeholder="Cari SKU / nama…"
               @keydown.enter.prevent="pilihPertama()"
               class="w-full border-b border-slate-100 px-3 py-2 text-sm focus:outline-none">
        <div class="max-h-60 overflow-y-auto text-sm">
            <template x-if="kosong !== null">
                <button type="button" @click="pilih('')" class="w-full text-left px-3 py-1.5 hover:bg-slate-50 text-slate-500" x-text="kosong"></button>
            </template>
            <template x-for="o in saring()" :key="o.id">
                <button type="button" @click="pilih(o.id)"
                        class="w-full text-left px-3 py-1.5 hover:bg-slate-50 flex items-center justify-between gap-2"
                        :class="o.id === nilai && 'bg-blue-50'" :title="o.nama">
                    <span class="font-semibold text-slate-800" x-text="o.sku"></span>
                    <span class="text-[11px] text-slate-400 whitespace-nowrap" x-text="o.rp"></span>
                </button>
            </template>
            <div x-show="saring().length === 0" class="px-3 py-2 text-xs text-slate-400">Tidak ditemukan.</div>
        </div>
    </div>
</div>
