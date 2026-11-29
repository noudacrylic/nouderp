{{--
    Tombol "Jadikan bawaan" di samping label pilihan bahan/varian (layar Hitung saja).
    Pilihannya dicari dari pembungkus [data-isian] terdekat. Butuh: $field ('bahan.utama', 'kantong').
    Di form lain yang memakai resep (sampel Faktor Waktu) $formDefault tidak ada → tidak tampil.
--}}
@isset($formDefault)
    <span x-data="bawaanIsian(@js($field), @js((string) data_get($formDefault, $field, '')))" x-init="pasang()" class="text-[10px] font-semibold whitespace-nowrap">
        <button type="button" x-show="cur !== saved" x-cloak @click="simpan()" :disabled="busy"
                class="text-blue-600 hover:underline disabled:opacity-50">Jadikan bawaan</button>
        <span x-show="cur === saved && saved !== ''" x-cloak class="text-emerald-600">&#10003; bawaan</span>
    </span>
@endisset
