<?php

namespace App\Modules\Analysis\CustomPrice\Recipes;

use App\Modules\Analysis\CustomPrice\Recipe;

/**
 * Akrilik Frame Poster (AF-A3 / AF-A4) ukuran custom.
 *
 * Susunan sama dengan produk ready (bundle AF-A3 = 2 × AF-A3-LBR + 4 × PEN-16x30):
 *   Lapis 1 (depan) P×L ×1 · Lapis 2 (belakang) P×L ×1 — poster dijepit di antara dua lembar.
 * Kedua lapis boleh beda bahan, mis. 2+3 mm (pemilik, 4 Des 2026); kosong = sama dengan lapis 1.
 * Proses hanya CNC (pemilik, 2 Des 2026): tidak ada lem, tidak ada rakit; pen ikut dikirim.
 * Frame besar sering minta 6 pen, jadi jumlah pen diisi per pesanan (bawaan 4).
 * Pen = produk ERP PEN-16x30, harganya mengikuti harga beli terakhir.
 */
class FramePosterRecipe implements Recipe
{
    public const PEN_SKU = 'PEN-16x30';

    public function code(): string
    {
        return 'frame_poster';
    }

    public function label(): string
    {
        return 'Frame Poster';
    }

    public function formView(): string
    {
        return 'erp.analisa.harga-custom.resep.frame-poster';
    }

    public function params(): array
    {
        return [
            'tebal_kemasan' => ['label' => 'Tebal kemasan (2 lembar + pen)', 'default' => 2, 'unit' => 'cm'],
        ];
    }

    public function materialRoles(): array
    {
        return ['kedua' => 'Lapis 2'];
    }

    public function normalize(array $raw): array
    {
        $n = fn ($k) => max(0.0, (float) clean_number($raw[$k] ?? 0));

        return [
            'p'   => $n('p'),
            'l'   => $n('l'),
            'pen' => isset($raw['pen']) && trim((string) $raw['pen']) !== '' ? (int) $n('pen') : 4,
        ];
    }

    public function validate(array $input): array
    {
        if ($input['p'] <= 0 || $input['l'] <= 0) {
            return ['Panjang dan lebar frame wajib diisi.'];
        }

        return [];
    }

    public function build(array $input, array $params): array
    {
        $P   = $input['p'];
        $L   = $input['l'];
        $pen = (int) $input['pen'];

        $acc = $pen > 0
            ? [['name' => 'Pen', 'qty' => (float) $pen, 'unit_price' => null, 'product_id' => null, 'sku' => self::PEN_SKU]]
            : [];

        return [
            'panels'          => [
                ['bagian' => 'Lapis 1 (depan)',    'role' => 'utama', 'p' => $P, 'l' => $L, 'qty' => 1.0],
                ['bagian' => 'Lapis 2 (belakang)', 'role' => 'kedua', 'p' => $P, 'l' => $L, 'qty' => 1.0],
            ],
            'accessories'     => $acc,
            'lem_cm'          => 0.0,
            'komponen'        => 0.0,
            'accessory_count' => 0.0, // pen tidak dipasang, hanya ikut dikirim
            'outer'           => ['p' => $P, 'l' => $L, 't' => (float) $params['tebal_kemasan']],
            'description'     => $this->fmt($P) . ' x ' . $this->fmt($L) . ' cm, ' . $pen . ' pen',
        ];
    }

    public function readySkus(array $input): array
    {
        return [];
    }

    private function fmt(float $v): string
    {
        return rtrim(rtrim(number_format($v, 1, ',', ''), '0'), ',');
    }
}
