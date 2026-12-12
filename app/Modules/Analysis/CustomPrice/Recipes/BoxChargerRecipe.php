<?php

namespace App\Modules\Analysis\CustomPrice\Recipes;

use App\Modules\Analysis\CustomPrice\Recipe;

/**
 * Box Charger (BC-{kolom}x{baris}) ukuran custom: lemari kotak-kotak berpintu, tiap kotak satu
 * stop kontak, satu engsel, satu kunci.
 *
 * Susunan dari sheet pemilik (8 Des 2026), contoh 2 kesamping × 4 kebawah, kotak 20×15×15,
 * tebal 0,3 → luar 40,9 × 20,3 × 78:
 *   W (lebar luar)    = K·p + (K+1)·s            = 40,9
 *   H (tumpukan kotak) = B·t + (B+1)·s            = 61,5
 *   D (dalam sekat)    = l + s                     = 15,3
 *   Dl (dalam luar)    = D + ruang kabel 5         = 20,3  (stop kontak & kabel di belakang sekat)
 *   Tinggi             = kaki 1,5 + H + branding 15 = 78 (sheet awal; sejak 12 Des header menjorok
 *                        1,5 + 2s menutupi kotak teratas → 75,9, lihat $masuk)
 *
 *   Samping            Tinggi × Dl      × 2
 *   Sekat V            H × D            × (K−1)
 *   Sekat H            W × D            × (B−1)
 *   Atas dan bawah     W × Dl           × 2
 *   Tempat stop kontak H × W            × 1
 *   Belakang           (H + kaki) × W   × 1
 *   Tempat branding    W × 15           × 1
 *   Penahan depan      Dl × 1,5         × B
 *   Penahan pintu      H × 1,5          × jumlah kotak
 *   Penahan belakang   W × 2 dan H × 2  × 2 masing-masing
 *   Ganjel pintu       4 × 3            × 3 per pintu
 *   Pintu              (p−2) × (t−1,5)  × jumlah kotak   — bahan sendiri (ready: 3 mm bening)
 * Aksesoris per kotak: stop kontak, engsel, kunci huben; steker 1; kabel 3 + 0,4 m per kotak;
 * baut 6 + 4 per kotak (rumus sheet pemilik).
 *
 * Lem: tiap sambungan dimiliki dua panel, jadi panjang lem ≈ separuh keliling semua panel yang
 * dilem (p + l per panel). Pintu tidak dilem (engsel). Untuk BC-2x2 rumus body = 43 mnt; di
 * CCTV sisa waktu di luar aksesoris 49 mnt — cocok.
 *
 * Waktu pasang aksesoris dari CCTV (pemilik, 1 Des 2026, Reza, BC-2x2 = 4 kotak):
 *   stop kontak 23 mnt (5,75/kotak) · kabel + steker 15 mnt (3,75/kotak) · pintu + engsel 25 mnt
 *   (6,25/kotak). Kunci huben TIDAK dipasang (dipasang pelanggan) — tetap ikut harga bahan.
 */
class BoxChargerRecipe implements Recipe
{
    public const SKU_STOP_KONTAK = 'PRD00001';
    public const SKU_STEKER      = 'PRD00002';
    public const SKU_KABEL       = 'PRD00003';
    public const SKU_KUNCI       = 'PRD00004';
    public const SKU_ENGSEL      = 'PRD00005';

    public function code(): string
    {
        return 'box_charger';
    }

    public function label(): string
    {
        return 'Box Charger';
    }

    public function formView(): string
    {
        return 'erp.analisa.harga-custom.resep.box-charger';
    }

    public function params(): array
    {
        return [
            'ruang_kabel'       => ['label' => 'Ruang kabel di belakang sekat',  'default' => 5,   'unit' => 'cm'],
            'kaki'              => ['label' => 'Tinggi kaki',                    'default' => 1.5, 'unit' => 'cm'],
            'branding_tinggi'   => ['label' => 'Tinggi tempat branding',         'default' => 15,  'unit' => 'cm'],
            'header_masuk'      => ['label' => 'Header menjorok ke bawah menutupi kotak teratas (+ tebal)', 'default' => 1.5, 'unit' => 'cm'],
            'penahan_lebar'     => ['label' => 'Lebar penahan depan & pintu',    'default' => 1.5, 'unit' => 'cm'],
            'penahan_blk_lebar' => ['label' => 'Lebar penahan belakang',         'default' => 2,   'unit' => 'cm'],
            'pintu_kurang_p'    => ['label' => 'Pintu: panjang kotak dikurangi', 'default' => 2,   'unit' => 'cm'],
            'pintu_kurang_t'    => ['label' => 'Pintu: tinggi kotak dikurangi',  'default' => 1.5, 'unit' => 'cm'],
            'ganjel_per_pintu'  => ['label' => 'Ganjel per pintu (4×3 cm)',      'default' => 3,   'unit' => 'pcs'],
            'kabel_dasar'       => ['label' => 'Kabel: dasar',                   'default' => 3,   'unit' => 'm'],
            'kabel_per_kotak'   => ['label' => 'Kabel: tambahan per kotak',      'default' => 0.4, 'unit' => 'm'],
            'baut_dasar'        => ['label' => 'Baut: dasar',                    'default' => 6,   'unit' => 'pcs'],
            'baut_per_kotak'    => ['label' => 'Baut: tambahan per kotak',       'default' => 4,   'unit' => 'pcs'],
            'harga_baut'        => ['label' => 'Harga baut',                     'default' => 300, 'unit' => 'Rp'],
            'setting_kaki'      => ['label' => 'Tambahan biaya setting varian pakai kaki', 'default' => 0, 'unit' => 'Rp'],
            // Bubble BC tebal (pemilik 11 Des 2026): ukuran volumetrik = luar + 10 cm tiap sisi.
            'tambah_volume'        => ['label' => 'Berat volumetrik: tambahan tiap sisi (bubble)', 'default' => 10, 'unit' => 'cm'],
            'detik_stop_kontak' => ['label' => 'Rakit: pasang stop kontak per kotak',       'default' => 345, 'unit' => 'detik'],
            'detik_kabel'       => ['label' => 'Rakit: kabel & steker per kotak',          'default' => 225, 'unit' => 'detik'],
            'detik_pintu'       => ['label' => 'Rakit: pasang pintu + engsel per kotak',   'default' => 375, 'unit' => 'detik'],
            'detik_kunci'       => ['label' => 'Rakit: pasang kunci per kotak (0 = pelanggan)', 'default' => 0, 'unit' => 'detik'],
        ];
    }

    public function materialRoles(): array
    {
        return ['pintu' => 'Pintu'];
    }

    public function normalize(array $raw): array
    {
        $n = fn ($k) => max(0.0, (float) clean_number($raw[$k] ?? 0));
        $isi = fn ($k) => isset($raw[$k]) && trim((string) $raw[$k]) !== '';

        return [
            'kolom' => (int) round($n('kolom')),
            'baris' => (int) round($n('baris')),
            'p'     => $n('p'),
            'l'     => $n('l'),
            't'     => $n('t'),
            'tebal' => $isi('tebal') ? $n('tebal') : 3.0, // mm
            // 'dalam' = p/l/t ukuran SATU kotak; 'luar' = lebar × kedalaman × tinggi total lemari
            // (pelanggan sering memberi ukuran luar) → ukuran kotak diturunkan di build().
            'ukuran' => ($raw['ukuran'] ?? 'dalam') === 'luar' ? 'luar' : 'dalam',
            // Tinggi header/branding per pesanan (kosong = pengaturan, bawaan 15; 0 = tanpa header).
            'branding' => $isi('branding') ? $n('branding') : null,
            // Varian per pesanan (sheet pemilik 10 Des 2026): kaki lebih tinggi, tanpa pintu, tanpa colokan.
            'kaki'    => $isi('kaki') ? $n('kaki') : null,          // kosong = pengaturan (1,5)
            'pintu'   => ($raw['pintu'] ?? 'ya') !== 'tidak',
            'colokan' => ($raw['colokan'] ?? 'ya') !== 'tidak',
        ];
    }

    public function validate(array $input): array
    {
        $err = [];
        if ($input['kolom'] < 1 || $input['baris'] < 1) {
            $err[] = 'Jumlah kotak kesamping dan kebawah minimal 1.';
        }
        if ($input['p'] <= 0 || $input['l'] <= 0 || $input['t'] <= 0) {
            $err[] = 'Panjang, lebar, dan tinggi kotak wajib diisi.';
        }
        if ($input['tebal'] <= 0) {
            $err[] = 'Tebal akrilik wajib diisi.';
        }

        return $err;
    }

    public function build(array $input, array $params): array
    {
        $K = $input['kolom'];
        $B = $input['baris'];
        $p = $input['p'];
        $l = $input['l'];
        $t = $input['t'];
        $s = $input['tebal'] / 10; // mm → cm

        $kaki     = $input['kaki'] ?? (float) $params['kaki'];
        $pintu    = $input['pintu'] ?? true;
        $colokan  = $input['colokan'] ?? true;
        // Tanpa colokan: tidak ada ruang kabel di belakang sekat & tidak ada panel tempat stop kontak.
        $ruang    = $colokan ? (float) $params['ruang_kabel'] : 0.0;
        $penahan  = (float) $params['penahan_lebar'];
        $penBlk   = (float) $params['penahan_blk_lebar'];
        $kotak    = $K * $B;
        $branding = $input['branding'] ?? (float) $params['branding_tinggi'];
        // Header menjorok ke bawah menutupi kotak teratas (pemilik 12 Des 2026, dicek dgn gambar asli):
        //   tinggi = (kaki + s) + t1 + s + t2 + … + s + tB + (header − 1,5)
        // → dibanding tumpukan penuh (kaki + H + header) lebih pendek 1,5 + s (tutup atas). Tanpa header: tidak ada.
        $masuk    = $branding > 0 ? (float) $params['header_masuk'] + $s : 0.0;

        $dariLuar = $input['ukuran'] === 'luar';
        if ($dariLuar) {
            // Kebalikan rumus luar di bawah: p/l/t yang diisi = lebar, kedalaman, tinggi total.
            $p = ($input['p'] - ($K + 1) * $s) / $K;
            $l = $input['l'] - $s - $ruang;
            $t = ($input['t'] - $kaki - $branding + $masuk - ($B + 1) * $s) / $B;
            // Ukuran kotak maks. 1 desimal, dibulatkan ke BAWAH (mudah digambar; luar tak melebihi permintaan).
            $p = $this->turun1($p);
            $l = $this->turun1($l);
            $t = $this->turun1($t);
            $min = [
                'p' => $pintu ? $p - (float) $params['pintu_kurang_p'] : $p,
                'l' => $l,
                't' => $pintu ? $t - (float) $params['pintu_kurang_t'] : $t,
            ];
            if ($min['p'] <= 0 || $min['l'] <= 0 || $min['t'] <= 0) {
                return ['errors' => [
                    'Ukuran luar terlalu kecil untuk ' . "{$K} x {$B}" . ' kotak: kotak jadi '
                    . $this->fmt($p) . ' x ' . $this->fmt($l) . ' x ' . $this->fmt($t) . ' cm'
                    . ' (tinggi luar sudah termasuk kaki ' . $this->fmt($kaki) . ' + header '
                    . $this->fmt($branding) . ' cm, kedalaman termasuk ruang kabel '
                    . $this->fmt($ruang) . ' cm).',
                ]];
            }
        }

        $W      = $K * $p + ($K + 1) * $s;
        $H      = $B * $t + ($B + 1) * $s;
        $D      = $l + $s;
        $Dl     = $D + $ruang;
        $tinggi = $kaki + $H + $branding - $masuk;
        // Pakai kaki (kaki > standar 1,5; pemilik 11 Des 2026): lantai kotak naik → atas-bawah 3 lembar,
        // kaki depan & belakang (kaki × W) sendiri; belakang hanya setinggi kotak (dibaut, bisa dibuka),
        // kaki belakang dilem mati.
        $pakaiKaki = $kaki > (float) $params['kaki'] + 1e-9;

        $panels = [
            ['bagian' => 'Samping',                   'role' => 'utama', 'p' => $tinggi,   'l' => $Dl,      'qty' => 2.0],
            ['bagian' => 'Sekat V',                   'role' => 'utama', 'p' => $H,        'l' => $D,       'qty' => (float) ($K - 1)],
            ['bagian' => 'Sekat H',                   'role' => 'utama', 'p' => $W,        'l' => $D,       'qty' => (float) ($B - 1)],
            ['bagian' => 'Atas dan bawah',            'role' => 'utama', 'p' => $W,        'l' => $Dl,      'qty' => $pakaiKaki ? 3.0 : 2.0],
            ['bagian' => 'Tempat stop kontak',        'role' => 'utama', 'p' => $H,        'l' => $W,       'qty' => $colokan ? 1.0 : 0.0],
            ['bagian' => 'Belakang',                  'role' => 'utama', 'p' => $pakaiKaki ? $H : $H + $kaki, 'l' => $W, 'qty' => 1.0],
            ['bagian' => 'Kaki depan',                'role' => 'utama', 'p' => $W,        'l' => $kaki,    'qty' => $pakaiKaki ? 1.0 : 0.0],
            ['bagian' => 'Kaki belakang',             'role' => 'utama', 'p' => $W,        'l' => $kaki,    'qty' => $pakaiKaki ? 1.0 : 0.0],
            ['bagian' => 'Tempat branding',           'role' => 'utama', 'p' => $W,        'l' => $branding, 'qty' => 1.0],
            ['bagian' => 'Penahan depan',             'role' => 'utama', 'p' => $Dl,       'l' => $penahan, 'qty' => (float) $B],
            ['bagian' => 'Penahan pintu',             'role' => 'utama', 'p' => $H,        'l' => $penahan, 'qty' => $pintu ? (float) $kotak : 0.0],
            ['bagian' => 'Penahan belakang melintang', 'role' => 'utama', 'p' => $W,       'l' => $penBlk,  'qty' => 2.0],
            ['bagian' => 'Penahan belakang tegak',    'role' => 'utama', 'p' => $H,        'l' => $penBlk,  'qty' => 2.0],
            ['bagian' => 'Ganjel pintu',              'role' => 'utama', 'p' => 4.0,       'l' => 3.0,      'qty' => $pintu ? (float) $params['ganjel_per_pintu'] * $kotak : 0.0],
            ['bagian' => 'Pintu',                     'role' => 'pintu', 'p' => $p - (float) $params['pintu_kurang_p'], 'l' => $t - (float) $params['pintu_kurang_t'], 'qty' => $pintu ? (float) $kotak : 0.0],
        ];
        $panels = array_values(array_filter($panels, fn ($pn) => $pn['qty'] > 0 && $pn['p'] > 0 && $pn['l'] > 0));

        $komponen = 0.0;
        $lem      = 0.0;
        foreach ($panels as $pn) {
            if ($pn['role'] !== 'pintu') {
                $komponen += $pn['qty'];
                $lem      += ($pn['p'] + $pn['l']) * $pn['qty'];
            }
        }

        // Colokan: stop kontak per kotak + steker + kabel. Pintu: engsel + kunci per kotak, dan baut
        // per kotak (baut dasar 6 tetap — sheet tanpa pintu: baut 6).
        $acc = [];
        if ($colokan) {
            $acc[] = ['name' => 'Stop kontak', 'qty' => (float) $kotak, 'unit_price' => null, 'product_id' => null, 'sku' => self::SKU_STOP_KONTAK];
        }
        if ($pintu) {
            $acc[] = ['name' => 'Engsel',      'qty' => (float) $kotak, 'unit_price' => null, 'product_id' => null, 'sku' => self::SKU_ENGSEL];
            $acc[] = ['name' => 'Kunci huben', 'qty' => (float) $kotak, 'unit_price' => null, 'product_id' => null, 'sku' => self::SKU_KUNCI];
        }
        if ($colokan) {
            $acc[] = ['name' => 'Steker',      'qty' => 1.0,            'unit_price' => null, 'product_id' => null, 'sku' => self::SKU_STEKER];
            $acc[] = ['name' => 'Kabel (m)',   'qty' => (float) $params['kabel_dasar'] + (float) $params['kabel_per_kotak'] * $kotak, 'unit_price' => null, 'product_id' => null, 'sku' => self::SKU_KABEL];
        }
        $acc[] = ['name' => 'Baut', 'qty' => (float) $params['baut_dasar'] + ($pintu ? (float) $params['baut_per_kotak'] * $kotak : 0.0), 'unit_price' => (float) $params['harga_baut'], 'product_id' => null];

        $varian = array_filter([$pintu ? null : 'tanpa pintu', $colokan ? null : 'tanpa colokan']);

        return [
            'panels'          => $panels,
            'accessories'     => $acc,
            'lem_cm'          => $lem,
            'komponen'        => $komponen,
            // Dipasang: stop kontak & pintu+engsel per kotak + steker (kunci dipasang pelanggan).
            'accessory_count' => (float) (($colokan ? $kotak + 1 : 0) + ($pintu ? $kotak : 0)),
            'aksesoris_detik' => $kotak * (($colokan ? (float) $params['detik_stop_kontak'] + (float) $params['detik_kabel'] : 0.0)
                + ($pintu ? (float) $params['detik_pintu'] + (float) $params['detik_kunci'] : 0.0)),
            'outer'           => ['p' => $W, 'l' => $Dl, 't' => $tinggi],
            'volumetric_add'  => array_fill_keys(['p', 'l', 't'], (float) $params['tambah_volume']),
            // Varian pakai kaki: tambahan setting (bisa diubah langsung di baris Setting layar Hitung).
            'setup_extra'       => $pakaiKaki ? (float) $params['setting_kaki'] : 0.0,
            // Kolom kuning selalu tampil (biar bisa diisi kapan saja); biayanya hanya dipakai bila pakai kaki.
            'setup_extra_param' => 'setting_kaki',
            'setup_extra_label' => $pakaiKaki ? 'kaki' : 'kaki (hanya bila kaki > ' . $this->fmt((float) $params['kaki']) . ' cm)',
            'info'            => [
                'Ukuran tiap kotak (dalam): ' . $this->fmt($p) . ' x ' . $this->fmt($l) . ' x ' . $this->fmt($t) . ' cm'
                    . ($pintu ? ' · pintu ' . $this->fmt($p - (float) $params['pintu_kurang_p']) . ' x ' . $this->fmt($t - (float) $params['pintu_kurang_t']) . ' cm' : '')
                    . ($varian ? ' · ' . implode(', ', $varian) : ''),
                'Ukuran luar: ' . $this->fmt($W) . ' x ' . $this->fmt($Dl) . ' x ' . $this->fmt($tinggi) . ' cm'
                    . ' (termasuk kaki ' . $this->fmt($kaki) . ' + header ' . $this->fmt($branding) . ' cm)',
            ],
            'description'     => "{$K} x {$B} kotak @ " . $this->fmt($p) . ' x ' . $this->fmt($l) . ' x ' . $this->fmt($t)
                . ' cm' . ($varian ? ', ' . implode(', ', $varian) : '') . ' (luar ' . $this->fmt($W) . ' x ' . $this->fmt($Dl) . ' x ' . $this->fmt($tinggi) . ' cm'
                . ($dariLuar ? ', dihitung dari ukuran luar' : '') . ')',
        ];
    }

    public function readySkus(array $input): array
    {
        return [];
    }

    private function turun1(float $v): float
    {
        return floor($v * 10 + 1e-6) / 10;
    }

    private function fmt(float $v): string
    {
        return rtrim(rtrim(number_format($v, 1, ',', ''), '0'), ',');
    }
}
