<?php

namespace App\Modules\Analysis\CustomPrice\Recipes;

use App\Modules\Analysis\CustomPrice\MultiUkuran;
use App\Modules\Analysis\CustomPrice\Recipe;

/**
 * Tutup Seserahan akrilik ukuran custom (belum ada versi ready; dijual lewat web, ambil di toko /
 * kurir instant). Dua tipe dari pemilik (30 Nov 2026):
 *
 *   Tutup saja : Atas P×L ×1 · Samping P×T ×2 · Depan-belakang L×T ×2           (5 komponen)
 *   + Alas     : Alas P×L ×1 · Samping alas P×5 ×2 · Depan-belakang alas L×5 ×2 (+5 komponen)
 *
 * Alas = baki setinggi 5 cm dengan P×L sama dengan tutup; bahannya boleh beda tebal dari tutup.
 * Pakai alas menambah biaya setting (setting_alas) — mesin disetel lagi untuk bahan/ukuran alas.
 * Setting dihitung per ukuran (tiap baris pesanan), bukan sekali per pesanan (pemilik, 30 Nov).
 * Panjang lem tiap bagian = keliling 2(P+L) + 4 rusuk tegak.
 */
class TutupSeserahanRecipe implements Recipe, MultiUkuran
{
    public function code(): string
    {
        return 'tutup_seserahan';
    }

    public function label(): string
    {
        return 'Tutup Seserahan';
    }

    public function formView(): string
    {
        return 'erp.analisa.harga-custom.resep.tutup-seserahan';
    }

    public function params(): array
    {
        return [
            'alas_tinggi'  => ['label' => 'Tinggi alas',                'default' => 5,     'unit' => 'cm'],
            'setting_alas' => ['label' => 'Tambahan setting kalau pakai alas', 'default' => 20000, 'unit' => 'Rp per ukuran'],
        ];
    }

    public function materialRoles(): array
    {
        return ['alas' => 'Alas'];
    }

    public function normalize(array $raw): array
    {
        $n = fn ($k) => max(0.0, (float) clean_number($raw[$k] ?? 0));

        return [
            'p'    => $n('p'),
            'l'    => $n('l'),
            't'    => $n('t'),
            'alas' => (string) ($raw['alas'] ?? '0') === '1' ? 1 : 0,
        ];
    }

    public function validate(array $input): array
    {
        if ($input['p'] <= 0 || $input['l'] <= 0 || $input['t'] <= 0) {
            return ['Panjang, lebar, dan tinggi tutup wajib diisi.'];
        }

        return [];
    }

    public function build(array $input, array $params): array
    {
        $P = $input['p'];
        $L = $input['l'];
        $T = $input['t'];
        $pakaiAlas = ($input['alas'] ?? 0) === 1;
        $Ta = (float) $params['alas_tinggi'];

        $panels = [
            ['bagian' => 'Atas',           'role' => 'utama', 'p' => $P, 'l' => $L, 'qty' => 1.0],
            ['bagian' => 'Samping',        'role' => 'utama', 'p' => $P, 'l' => $T, 'qty' => 2.0],
            ['bagian' => 'Depan-belakang', 'role' => 'utama', 'p' => $L, 'l' => $T, 'qty' => 2.0],
        ];
        $lem      = 2 * ($P + $L) + 4 * $T;
        $komponen = 5.0;

        if ($pakaiAlas && $Ta > 0) {
            $panels[] = ['bagian' => 'Alas',                'role' => 'alas', 'p' => $P, 'l' => $L,  'qty' => 1.0];
            $panels[] = ['bagian' => 'Samping alas',        'role' => 'alas', 'p' => $P, 'l' => $Ta, 'qty' => 2.0];
            $panels[] = ['bagian' => 'Depan-belakang alas', 'role' => 'alas', 'p' => $L, 'l' => $Ta, 'qty' => 2.0];
            $lem      += 2 * ($P + $L) + 4 * $Ta;
            $komponen += 5.0;
        }

        return [
            'panels'          => $panels,
            'accessories'     => [],
            'lem_cm'          => $lem,
            'komponen'        => $komponen,
            'accessory_count' => 0.0,
            'setup_extra'     => $pakaiAlas ? (float) $params['setting_alas'] : 0.0,
            'setup_extra_param' => $pakaiAlas ? 'setting_alas' : null,
            'setup_extra_label' => $pakaiAlas ? 'alas' : null,
            // Dikirim tutup menumpang di atas alas.
            'outer'           => ['p' => $P, 'l' => $L, 't' => $T + ($pakaiAlas ? $Ta : 0.0)],
            'description'     => $this->fmt($P) . ' x ' . $this->fmt($L) . ' x ' . $this->fmt($T) . ' cm'
                . ($pakaiAlas ? ' + alas' : ''),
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
