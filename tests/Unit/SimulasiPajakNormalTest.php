<?php

namespace Tests\Unit;

use App\Modules\Finance\Services\SimulasiPajakNormalService as S;
use PHPUnit\Framework\TestCase;

class SimulasiPajakNormalTest extends TestCase
{
    public function test_pph21_lapisan_k2(): void
    {
        // Gaji Rp323,5 jt − biaya jabatan 6 jt − PTKP K/2 67,5 jt = PKP 250 jt → 3 jt + 28,5 jt.
        $this->assertSame(31_500_000.0, S::pph21(323_500_000, S::PTKP['K/2']));
        $this->assertSame(0.0, S::pph21(60_000_000, S::PTKP['K/2']));
        $this->assertSame(0.0, S::pph21(0, S::PTKP['K/2']));
    }

    public function test_pph_badan_dengan_dan_tanpa_31e(): void
    {
        $this->assertSame(220_000_000.0, S::pphBadan(1_000_000_000, 6_000_000_000, false));
        // Omzet ≤ 4,8 M: seluruh laba dapat potongan 50% → 11%.
        $this->assertSame(110_000_000.0, S::pphBadan(1_000_000_000, 4_000_000_000, true));
        // Omzet 6 M: 80% laba 11% + 20% laba 22% = 88 + 44 = 132 jt.
        $this->assertSame(132_000_000.0, S::pphBadan(1_000_000_000, 6_000_000_000, true));
        $this->assertSame(0.0, S::pphBadan(-5, 6_000_000_000, true));
    }

    public function test_pph_final_sekarang_bebas_500jt(): void
    {
        $this->assertSame(18_750_000.0, S::pphFinalSekarang(4_250_000_000));
        $this->assertSame(0.0, S::pphFinalSekarang(400_000_000));
    }

    public function test_skenario_dan_cari_gaji(): void
    {
        $tahun = ['omzet' => 5_500_000_000, 'laba_sebelum_pajak' => 900_000_000, 'hpp' => 2_000_000_000, 'prive' => 900_000_000];
        $opsi = ['ptkp' => S::PTKP['K/2'], 'pakai_31e' => true, 'investasi' => false, 'ppn' => 'tidak', 'masukan_persen' => 0];

        $s = S::skenario($tahun, 0, $opsi);
        $this->assertSame(0.0, $s['pph21']);
        $this->assertEqualsWithDelta(900_000_000 * 0.124, $s['pph_badan'], 2);
        // Prive 900 jt melebihi laba setelah pajak → dividen dibatasi, sisanya ditandai.
        $this->assertEqualsWithDelta($s['laba_setelah_pajak'], $s['dividen'], 1);
        $this->assertGreaterThan(0, $s['di_atas_laba']);

        $cari = S::cariGaji($tahun, $opsi);
        $this->assertLessThan($s['total'], $cari['terbaik']['total']);
        $this->assertGreaterThan(0, $cari['terbaik']['gaji_bulan']);
    }

    public function test_ppn_harga_tetap_memotong_laba(): void
    {
        $tahun = ['omzet' => 1_110_000_000, 'laba_sebelum_pajak' => 300_000_000, 'hpp' => 500_000_000, 'prive' => 0];
        $opsi = ['ptkp' => S::PTKP['K/2'], 'pakai_31e' => false, 'investasi' => false, 'ppn' => 'harga_tetap', 'masukan_persen' => 0];
        $s = S::skenario($tahun, 0, $opsi);
        $this->assertSame(110_000_000.0, $s['ppn_keluaran']);
        $this->assertSame(190_000_000.0, $s['laba_fiskal']);
    }
}
