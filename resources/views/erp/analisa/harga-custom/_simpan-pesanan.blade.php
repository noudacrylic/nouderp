{{--
    Tombol "Simpan ke pesanan": menempelkan hitungan yang sedang tampil ke satu produk custom (CS)
    di sebuah pesanan. Dipakai layar Hitung & tab Custom CRM.
    Butuh: $sumberQ (ekspresi Alpine: query string hitungan), $urlCari, $urlSimpan, opsional $percakapanId.
    Skripnya di _simpan-pesanan-js (di CRM dipasang di _custom).
--}}
<div x-data="simpanKePesanan(@js($urlCari), @js($urlSimpan), @js($percakapanId ?? null))" x-effect="pakai({{ $sumberQ }})" class="text-sm">
    <button type="button" x-show="!open && !tersimpan" @click="buka()"
            class="w-full border border-blue-300 bg-white text-blue-700 hover:bg-blue-50 rounded-lg px-3 py-2 text-xs font-bold">Simpan ke pesanan</button>

    <div x-show="tersimpan" x-cloak class="text-xs bg-emerald-50 border border-emerald-200 text-emerald-800 rounded-lg px-3 py-2">
        <span x-text="tersimpan"></span>
        <button type="button" @click="tersimpan = ''; buka()" class="ml-1 underline">simpan ke pesanan lain</button>
    </div>

    <div x-show="open" x-cloak class="border border-blue-200 bg-blue-50/50 rounded-lg p-3 space-y-2">
        <div class="flex items-center justify-between">
            <span class="text-xs font-bold text-slate-700">Simpan ke pesanan</span>
            <button type="button" @click="open = false" class="text-slate-400 hover:text-slate-700">&times;</button>
        </div>
        <input type="text" x-model="cari" @input.debounce.400ms="muat()" @keydown.enter.prevent="muat()" placeholder="Cari nomor pesanan / nama pelanggan…"
               class="border border-slate-200 rounded-lg px-3 py-2 text-sm w-full bg-white">
        <div x-show="memuat" class="text-xs text-slate-400">Memuat…</div>
        <div x-show="!memuat && daftar.length === 0" class="text-xs text-slate-500">Tidak ada pesanan berisi produk custom (CS) yang cocok.</div>
        <div class="max-h-60 overflow-y-auto space-y-1">
            <template x-for="o in daftar" :key="o.kunci">
                <label class="flex items-start gap-2 bg-white border rounded-lg px-2 py-1.5 cursor-pointer" :class="pilih === o.kunci ? 'border-blue-400' : 'border-slate-200'">
                    <input type="radio" :value="o.kunci" x-model="pilih" class="mt-1">
                    <span class="min-w-0 text-xs">
                        <span class="font-bold text-slate-800" x-text="o.nomor"></span> <span class="text-slate-500" x-text="o.pelanggan"></span>
                        <span class="block text-slate-700" x-text="o.sku + ' × ' + o.qty + (o.nama ? ' — ' + o.nama : '')"></span>
                        <span x-show="o.lama" class="block text-amber-700" x-text="'Sudah ada: ' + o.lama"></span>
                    </span>
                </label>
            </template>
        </div>
        <template x-if="terpilih() && terpilih().lama">
            <div class="flex flex-wrap gap-3 text-xs text-slate-700">
                <label class="inline-flex items-center gap-1"><input type="radio" value="1" x-model="ganti"> Ganti hitungan lama</label>
                <label class="inline-flex items-center gap-1"><input type="radio" value="0" x-model="ganti"> Tambah (ukuran lain di kode yang sama)</label>
            </div>
        </template>
        <div x-show="galat" class="text-xs text-red-600" x-text="galat"></div>
        <button type="button" @click="simpan()" :disabled="!pilih || sibuk"
                class="w-full bg-blue-600 hover:bg-blue-700 disabled:opacity-50 text-white rounded-lg px-3 py-2 text-xs font-bold">Simpan</button>
    </div>
</div>
