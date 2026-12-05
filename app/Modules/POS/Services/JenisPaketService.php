<?php

namespace App\Modules\POS\Services;

use App\Modules\Sales\Models\SalesOrder;

/**
 * Jenis paket untuk waktu standar packing (5 Des 2026, keputusan owner). Ditentukan dari SKU
 * isi pesanan; pesanan campuran = jenis TERBERAT (urutan const JENIS, terakhir = terberat).
 *
 *  - Buble only        : AS (Akrilik Sign), KOIN yang dibeli sendiri
 *  - Buble + Kardus    : knock down (TBKD, KN, TB-…T1P, RP, TS) dan FF
 *  - Kardus sesuai produk : AM (Mahar), KS
 *  - Kardus custom     : NM, TH, AF, TO, BC, TB lain (mis. TB-13-T1-M5), CS (custom), awalan lain
 *  - Packing kayu      : SKU berakhiran PK (…-PK, -GPK, -LPK, -PPK, KS-…-PK) atau baris "Jasa Packing Kayu"
 */
class JenisPaketService
{
    public const JENIS = [
        'buble'        => 'Buble only',
        'buble_kardus' => 'Buble + Kardus',
        'kardus'       => 'Kardus sesuai produk',
        'custom'       => 'Kardus custom',
        'kayu'         => 'Packing kayu',
    ];

    private const AWALAN = [
        'AS' => 'buble', 'KOIN' => 'buble',
        'TBKD' => 'buble_kardus', 'KN' => 'buble_kardus', 'RP' => 'buble_kardus', 'TS' => 'buble_kardus', 'FF' => 'buble_kardus',
        'AM' => 'kardus', 'KS' => 'kardus',
    ];

    /** Jenis satu baris; null = baris bukan barang (ongkir, jasa selain packing kayu). */
    public static function dariBaris(?string $sku, ?string $nama): ?string
    {
        $sku = strtoupper(trim((string) $sku));
        $nama = strtolower((string) $nama);

        if (str_contains($nama, 'packing kayu') || preg_match('/-[A-Z]?PK$/', $sku)) return 'kayu';
        if ($sku === '' || str_starts_with($sku, 'SRV') || str_contains($nama, 'jasa ') || str_contains($nama, 'ongkir')) return null;

        $awalan = explode('-', $sku)[0];
        if ($awalan === 'TB') return str_contains($sku, 'T1P') ? 'buble_kardus' : 'custom';

        return self::AWALAN[$awalan] ?? 'custom';
    }

    /** Jenis terberat dari semua baris pesanan; null bila tak ada baris barang. */
    public static function dariPesanan(SalesOrder $so): ?string
    {
        $so->loadMissing('items.product:id,sku,name');
        $urut = array_keys(self::JENIS);
        $terberat = null;
        foreach ($so->items as $i) {
            $j = self::dariBaris($i->product?->sku, $i->product?->name ?? $i->description);
            if ($j && ($terberat === null || array_search($j, $urut) > array_search($terberat, $urut))) $terberat = $j;
        }

        return $terberat;
    }

    public static function label(?string $jenis): string
    {
        return self::JENIS[$jenis] ?? 'Belum dikenali';
    }
}
