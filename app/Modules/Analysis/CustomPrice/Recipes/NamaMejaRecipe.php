<?php

namespace App\Modules\Analysis\CustomPrice\Recipes;

use App\Modules\Analysis\CustomPrice\Recipe;

/**
 * Nama Meja akrilik (NM-7x20/25/30-M1/M2) ukuran custom. Satu lembar dipotong CNC lalu ditekuk.
 *
 * Dua model (pemilik, 4 Des 2026):
 *   1 sisi (L) — 2 tekukan: kaki ⅔T + muka T + kaki ⅔T   → 7 cm: 4,7 + 7 + 4,7 = 16,3 cm
 *   2 sisi (V) — 3 tekukan: kaki ½T + muka T + muka T + kaki ½T → 7 cm: 3,5 + 7 + 7 + 3,5 = 21 cm
 * Bentangan (lebar bahan sebelum ditekuk) = jumlah semua bagian; kaki ikut tinggi muka supaya
 * nama meja yang tinggi tetap stabil.
 *
 * Waktu tekuk dihitung service dari `tekuk` (jumlah tekukan & panjang garis tekuk) — rumus
 * dicocokkan ke Waktu Standar Assembling 6 SKU NM (±10%).
 */
class NamaMejaRecipe implements Recipe
{
    public function code(): string
    {
        return 'nama_meja';
    }

    public function label(): string
    {
        return 'Nama Meja';
    }

    public function formView(): string
    {
        return 'erp.analisa.harga-custom.resep.nama-meja';
    }

    public function params(): array
    {
        return [
            'kaki_1_sisi'   => ['label' => '1 sisi: tiap kaki (2 kaki) × tinggi muka', 'default' => 0.667, 'unit' => '× T'],
            'kaki_2_sisi'   => ['label' => '2 sisi: tiap kaki (2 kaki) × tinggi muka', 'default' => 0.5,   'unit' => '× T'],
            'tekuk_1_sisi'  => ['label' => '1 sisi: jumlah tekukan',                           'default' => 2, 'unit' => 'tekukan'],
            'tekuk_2_sisi'  => ['label' => '2 sisi: jumlah tekukan',                           'default' => 3, 'unit' => 'tekukan'],
        ];
    }

    public function materialRoles(): array
    {
        return [];
    }

    public function normalize(array $raw): array
    {
        $n = fn ($k) => max(0.0, (float) clean_number($raw[$k] ?? 0));

        return [
            'p'    => $n('p'),
            't'    => isset($raw['t']) && trim((string) $raw['t']) !== '' ? $n('t') : 7.0,
            'sisi' => (string) ($raw['sisi'] ?? '1') === '2' ? 2 : 1,
        ];
    }

    public function validate(array $input): array
    {
        if ($input['p'] <= 0 || $input['t'] <= 0) {
            return ['Panjang dan tinggi muka nama meja wajib diisi.'];
        }

        return [];
    }

    public function build(array $input, array $params): array
    {
        $P    = $input['p'];
        $T    = $input['t'];
        $sisi = $input['sisi'];

        $kaki      = $T * (float) $params[$sisi === 2 ? 'kaki_2_sisi' : 'kaki_1_sisi'];
        $tekukan   = (float) $params[$sisi === 2 ? 'tekuk_2_sisi' : 'tekuk_1_sisi'];
        $bentangan = $T * $sisi + 2 * $kaki;

        return [
            'panels'          => [
                ['bagian' => 'Bentangan', 'role' => 'utama', 'p' => $P, 'l' => $bentangan, 'qty' => 1.0],
            ],
            'accessories'     => [],
            'lem_cm'          => 0.0,
            'komponen'        => 0.0,
            'accessory_count' => 0.0,
            'tekuk'           => ['jumlah' => $tekukan, 'cm' => $tekukan * $P],
            'outer'           => ['p' => $P, 'l' => $sisi === 2 ? $T : $kaki, 't' => $T], // tapak berdiri x tinggi
            'description'     => $this->fmt($T) . ' x ' . $this->fmt($P) . ' cm ' . $sisi . ' sisi',
        ];
    }

    /** NM-7x25-M1 dst. (huruf x besar/kecil tidak penting — pencarian SKU tanpa beda huruf). */
    public function readySkus(array $input): array
    {
        return ['NM-' . $this->fmt($input['t'] ?? 0) . 'x' . $this->fmt($input['p'] ?? 0) . '-M' . ($input['sisi'] ?? 1)];
    }

    private function fmt(float $v): string
    {
        return rtrim(rtrim(number_format($v, 1, ',', ''), '0'), ',');
    }
}
