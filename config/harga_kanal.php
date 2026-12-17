<?php

/**
 * Harga marketplace DIHITUNG dari harga dasar (model "Pilihan B", disepakati owner 17 Des 2026).
 *
 * Harga dasar = harga jual asli Noud: dipakai web, ERP, Kasir, dan WA tanpa diskon apa pun.
 * Marketplace dinaikkan dari situ sesuai potongannya masing-masing, supaya pembeli langsung
 * memang selalu lebih murah dan Noud menerima kurang lebih sama di setiap marketplace.
 *
 *   Shopee            = harga dasar ÷ (1 − web_lebih_murah_persen)
 *   kanal lain        = harga yang bersihnya sama dengan Shopee:
 *                       (Shopee × (1 − pShopee) − tetapShopee + tetapKanal) ÷ (1 − pKanal)
 *                       — tidak pernah di bawah harga Shopee.
 *   'ikut' => 'shopee' = persis harga Shopee.
 *
 * Angka potongan di sini SENGAJA tetap, bukan dibaca langsung dari potongan real di halaman
 * Analisa: harga jual tidak boleh bergeser sendiri setiap kali rata-rata potongan bulan ini
 * naik-turun. Perbarui dengan sadar (lihat potongan real di Analisa ▸ Harga Produk).
 */
return [

    // Pembeli langsung (web/ERP/Kasir/WA) lebih murah sekian persen dari harga Shopee.
    'web_lebih_murah_persen' => 15,

    // Di bawah batas ini harga dibulatkan per ratusan; di atasnya ke akhiran 400/900.
    'batas_bulat_ratusan' => 30_000,

    'kanal' => [
        // Potongan real 90 hari s/d 17 Des 2026: 14,91% + affiliate 1,44% + Rp1.609/pesanan.
        'shopee' => ['persen' => 16.35, 'tetap' => 1_609],

        // 22,96% (komisi + layanan + affiliate 21,39%, ongkir dibebankan 1,45%), tanpa biaya tetap.
        'tiktok_tokopedia' => ['persen' => 22.96, 'tetap' => 0],

        // ±18,9% dari 18 pesanan — setara Shopee, jadi disamakan saja.
        'lazada' => ['ikut' => 'shopee'],
    ],

];
