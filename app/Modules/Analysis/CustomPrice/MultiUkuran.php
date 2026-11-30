<?php

namespace App\Modules\Analysis\CustomPrice;

/**
 * Penanda resep yang dipesan banyak ukuran sekaligus (tiap baris P, L, T, jumlah) — mis. Tutup
 * Seserahan: 5 ukuran masing-masing 1 pcs. Layar Hitung menampilkan baris ukuran; biaya setting
 * dihitung per ukuran (tiap ukuran tetap disetel sendiri), dan kartu grosir tidak dipakai.
 */
interface MultiUkuran
{
}
