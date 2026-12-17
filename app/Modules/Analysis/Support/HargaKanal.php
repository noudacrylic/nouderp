<?php

namespace App\Modules\Analysis\Support;

/**
 * Harga marketplace yang dihitung dari harga dasar — rumusnya di config/harga_kanal.php.
 *
 * Dipisah dari service supaya bisa diuji telanjang, dan supaya SATU rumus ini yang dipakai
 * tombol "Terapkan ke marketplace", perintah massal, CRM, saran harga dropship, dan pembanding
 * di halaman Analisa. Kalau tiap tempat menghitung sendiri, cepat atau lambat angkanya beda.
 */
class HargaKanal
{
    /** Kanal yang punya rumus. */
    public static function kanal(): array
    {
        return array_keys(config('harga_kanal.kanal', []));
    }

    /** Harga Shopee dari harga dasar. null kalau harga dasar kosong. */
    public static function shopeeDariDasar(?float $dasar): ?float
    {
        if (!$dasar || $dasar <= 0) {
            return null;
        }
        $persen = (float) config('harga_kanal.web_lebih_murah_persen', 15);

        return self::bulatkanNaik($dasar / (1 - $persen / 100));
    }

    /**
     * Harga satu kanal, dihitung dari harga SHOPEE-nya (bukan dari harga dasar) — supaya
     * kanal lain tetap benar walau harga Shopee sebuah produk sengaja dibuat berbeda.
     */
    public static function dariShopee(?float $shopee, string $kanal): ?float
    {
        if (!$shopee || $shopee <= 0) {
            return null;
        }
        $aturan = config("harga_kanal.kanal.{$kanal}");
        if ($aturan === null) {
            return null;
        }
        if ($kanal === 'shopee' || ($aturan['ikut'] ?? null) === 'shopee') {
            return $shopee;
        }

        $acuan  = config('harga_kanal.kanal.shopee');
        $bersih = $shopee * (1 - $acuan['persen'] / 100) - $acuan['tetap'];
        $harga  = ($bersih + (float) ($aturan['tetap'] ?? 0)) / (1 - (float) $aturan['persen'] / 100);

        // Biaya tetap Shopee membuat produk murah lebih berat di Shopee; rumus akan memberi
        // harga di bawah Shopee. Itu tidak diambil — marketplace lain tidak dibuat lebih murah.
        return $harga <= $shopee ? $shopee : self::bulatkanNaik($harga);
    }

    /** Harga satu kanal dari harga dasar. */
    public static function dariDasar(?float $dasar, string $kanal): ?float
    {
        return self::dariShopee(self::shopeeDariDasar($dasar), $kanal);
    }

    /** @return array<string,float|null> harga per kanal dari harga dasar */
    public static function semuaDariDasar(?float $dasar): array
    {
        $hasil = [];
        foreach (self::kanal() as $kanal) {
            $hasil[$kanal] = self::dariDasar($dasar, $kanal);
        }

        return $hasil;
    }

    /** Naik ke ratusan (harga kecil) atau ke akhiran 400/900. */
    public static function bulatkanNaik(float $x): float
    {
        if ($x < self::batas()) {
            return ceil(round($x, 2) / 100) * 100;
        }

        return ceil((round($x, 2) + 100) / 500) * 500 - 100;
    }

    /** Ke angka terdekat: ratusan (harga kecil) atau akhiran 400/900. */
    public static function bulatkanTerdekat(float $x): float
    {
        if ($x < self::batas()) {
            return round($x / 100) * 100;
        }

        return round(($x + 100) / 500) * 500 - 100;
    }

    /** Harga dasar baru dari harga dasar lama (dipakai sekali saat beralih ke model ini). */
    public static function dasarTurun(float $lama, ?float $persen = null): float
    {
        $persen ??= (float) config('harga_kanal.web_lebih_murah_persen', 15);

        return self::bulatkanTerdekat($lama * (1 - $persen / 100));
    }

    private static function batas(): float
    {
        return (float) config('harga_kanal.batas_bulat_ratusan', 30_000);
    }
}
