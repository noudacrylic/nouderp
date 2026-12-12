<?php

namespace App\Modules\CRM\Services;

use App\Modules\Analysis\Models\CustomPriceCategory;
use App\Modules\Analysis\Services\CustomPriceService;
use Illuminate\Support\Collection;

/**
 * Jembatan alat AI `hitung_harga_custom` ke rumus Harga Custom (menu Analisa / tab Custom CRM).
 *
 * Keputusan owner 12 Des 2026: AI boleh menyebut harga custom untuk produk sederhana yang sudah
 * punya rumus. Box Charger & Kotak TIDAK (rumit / rumus belum disetujui) — tetap ke admin produksi.
 * Angka yang dipakai sama dengan tab Custom CRM (`current` pada jumlah pesanan), jadi admin yang
 * menghitung ulang mendapat angka yang sama.
 */
class HargaCustomAiService
{
    /** Kode kategori yang boleh dihitung AI → nama untuk pembeli. */
    public const KATEGORI = [
        'mahar'           => 'Frame Mahar',
        'tempat_obat'     => 'Tempat Obat',
        'frame_poster'    => 'Frame Poster',
        'nama_meja'       => 'Nama Meja',
        'tutup_seserahan' => 'Tutup Seserahan',
    ];

    /** Bagian yang bahannya boleh beda, per kategori (peran resep). */
    private const PERAN_KEDUA = [
        'mahar'           => 'tutup',
        'frame_poster'    => 'kedua',
        'tutup_seserahan' => 'alas',
    ];

    public const WARNA = ['bening', 'hitam', 'putih susu', 'putih kapur'];

    /** Awalan hasil yang sah — SaranAiService memakainya untuk menahan saran berisi harga. */
    public const HASIL_OK = 'Harga custom dihitung:';

    /** Baris penutup untuk AI saja — dibuang sebelum hasilnya ditampilkan ke admin. */
    public const PETUNJUK = 'Sebut harganya apa adanya (jangan dihitung ulang/dibulatkan), dengan ukuran & bahan di atas.';

    public function __construct(private CustomPriceService $harga)
    {
    }

    /**
     * @param  string  $kanal  'wa' (harga Non-MP) atau 'shopee' (harga Shopee custom)
     * @return array{ok:bool, teks:string}
     */
    public function hitung(array $in, string $kanal = 'wa'): array
    {
        $kode = (string) ($in['kategori'] ?? '');
        if (!isset(self::KATEGORI[$kode])) {
            return $this->gagal('Kategori "' . $kode . '" tidak dihitung AI. Box Charger, kotak, dan produk lain: '
                . 'kumpulkan data custom (D1) lalu lempar ke owner.');
        }

        $kategori = CustomPriceCategory::where('code', $kode)->first();
        if (!$kategori) {
            return $this->gagal('Rumus ' . self::KATEGORI[$kode] . ' belum tersedia. Lempar ke owner.');
        }

        $bahanList = $this->harga->materials();
        $raw = [];
        // Varian & bahan bawaan kategori (tombol "Jadikan bawaan" di Analisa), sama dengan tab Custom.
        foreach ($kategori->params['form_default'] ?? [] as $field => $value) {
            data_set($raw, $field, $value);
        }

        $utama = $this->pilihBahan($bahanList, $in['tebal_mm'] ?? null, $in['warna'] ?? null, $raw['bahan']['utama'] ?? null);
        if (is_string($utama)) {
            return $this->gagal($utama);
        }
        $raw['bahan']['utama'] = $utama;

        $peran = self::PERAN_KEDUA[$kode] ?? null;
        $kedua = $in['bahan_kedua'] ?? null;
        if ($peran && is_array($kedua) && (($kedua['tebal_mm'] ?? null) || ($kedua['warna'] ?? null))) {
            $id = $this->pilihBahan($bahanList, $kedua['tebal_mm'] ?? ($in['tebal_mm'] ?? null), $kedua['warna'] ?? null, null);
            if (is_string($id)) {
                return $this->gagal($id);
            }
            $raw['bahan'][$peran] = $id;
        }

        $ukuran = fn ($k) => isset($in[$k]) && $in[$k] !== '' ? (string) $in[$k] : '';
        $raw['p'] = $ukuran('panjang');
        $raw['l'] = $ukuran('lebar');
        $raw['t'] = $ukuran('tinggi');

        match ($kode) {
            'tempat_obat'     => isset($in['kantong']) ? $raw['kantong'] = $in['kantong'] ? '1' : '0' : null,
            'tutup_seserahan' => isset($in['alas']) ? $raw['alas'] = $in['alas'] ? '1' : '0' : null,
            'nama_meja'       => $raw['sisi'] = (int) ($in['sisi'] ?? 1) === 2 ? '2' : '1',
            'frame_poster'    => isset($in['pen']) ? $raw['pen'] = (string) $in['pen'] : null,
            default           => null,
        };

        $qty     = max(1, (int) ($in['jumlah'] ?? 1));
        $packing = !empty($in['packing_kayu']) ? 'kayu' : 'instant';
        $hasil   = $this->harga->calculate($kategori, $raw, $qty, 0.0, $packing);

        if (!($hasil['ok'] ?? false)) {
            return $this->gagal('Belum bisa dihitung: ' . implode(' ', $hasil['errors'] ?? ['data kurang']) . ' Tanyakan yang kurang ke pembeli.');
        }

        $cur = $hasil['current'];
        $rp  = fn (?float $v) => $v === null ? '-' : 'Rp' . number_format($v, 0, ',', '.');

        if ($kanal === 'shopee') {
            $sh = $cur['channels']['shopee']['price'] ?? null;
            if ($sh === null) {
                return $this->gagal('Harga Shopee custom belum bisa dihitung. Lempar ke owner.');
            }
            $harga = $sh;
        } else {
            $harga = $cur['price'];
        }

        $bahan = preg_match('/, bahan (.+?) = /u', (string) $hasil['text'], $m) ? $m[1] : '';
        $baris = [
            self::HASIL_OK . ' ' . self::KATEGORI[$kode] . ' ' . $hasil['description'] . ($bahan ? ', bahan ' . $bahan : ''),
            'Harga ' . ($kanal === 'shopee' ? 'Shopee' : 'WhatsApp/web') . ': ' . $rp($harga) . '/pcs × ' . $qty . ' pcs = ' . $rp($harga * $qty)
                . ($packing === 'kayu' ? ' (sudah termasuk packing kayu)' : '') . ', belum ongkir.',
        ];

        // Peringatan yang relevan untuk pembeli (mis. panel melebihi lembar = disambung).
        $peringatan = collect($hasil['warnings'] ?? [])
            ->filter(fn ($w) => str_contains($w, 'disambung') || str_contains($w, 'minimal order'))->values();
        if ($peringatan->isNotEmpty()) {
            $baris[] = 'Catatan: ' . $peringatan->implode(' ');
        }

        $baris[] = self::PETUNJUK;

        return ['ok' => true, 'teks' => implode("\n", $baris)];
    }

    /**
     * Bahan lembaran yang tebal & warnanya cocok. Tanpa tebal & warna = bawaan kategori.
     *
     * @return int|string product_id, atau pesan untuk AI bila tak ada
     */
    private function pilihBahan(Collection $bahan, mixed $tebal, mixed $warna, mixed $bawaan): int|string
    {
        $tebal = $tebal !== null && $tebal !== '' ? (float) str_replace(',', '.', (string) $tebal) : null;
        $warna = $warna !== null ? mb_strtolower(trim((string) $warna)) : '';

        if ($tebal === null && $warna === '' && $bawaan && isset($bahan[(int) $bawaan])) {
            return (int) $bawaan;
        }

        $tebal ??= 2.0;
        $warna = $warna === '' || in_array($warna, ['transparan', 'bening', 'clear'], true) ? 'bening' : $warna;
        if ($warna === 'putih') {
            return 'Putih ada dua: putih susu (agak tembus cahaya) dan putih kapur (pekat). Tanyakan ke pembeli yang mana.';
        }

        $cocok = $bahan
            ->filter(fn ($m) => $m['tebal_mm'] !== null && abs($m['tebal_mm'] - $tebal) < 0.01
                && str_contains(mb_strtolower($m['name']), $warna))
            ->sortByDesc('sheet_area');

        if ($cocok->isEmpty()) {
            $label = rtrim(rtrim(number_format($tebal, 1, ',', ''), '0'), ',');

            return "Bahan {$warna} {$label} mm tidak ada di daftar bahan. Jangan bilang ada/tidak ada: "
                . 'jawab "saya cek stok bahannya ke admin produksi ya kak" lalu lempar ke owner (D2).';
        }

        return (int) $cocok->first()['product_id'];
    }

    private function gagal(string $pesan): array
    {
        return ['ok' => false, 'teks' => $pesan];
    }
}
