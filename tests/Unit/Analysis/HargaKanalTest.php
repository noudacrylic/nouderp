<?php

namespace Tests\Unit\Analysis;

use App\Modules\Analysis\Support\HargaKanal;
use Tests\TestCase;

/**
 * Rumus harga marketplace dari harga dasar (config/harga_kanal.php, 17 Des 2026).
 * Angka-angkanya sama dengan tabel "Harga Pilihan B" yang disetujui owner.
 */
class HargaKanalTest extends TestCase
{
    public function test_harga_dasar_baru_turun_15_persen_ke_akhiran_terdekat(): void
    {
        $this->assertEquals(38_900, HargaKanal::dasarTurun(45_999));   // 39.099 → 38.900
        $this->assertEquals(59_400, HargaKanal::dasarTurun(69_950));   // 59.457 → 59.400
        $this->assertEquals(97_900, HargaKanal::dasarTurun(114_900));  // 97.665 → 97.900
        // Harga kecil ke ratusan terdekat, bukan ke 400/900 (koin bisa turun 20%).
        $this->assertEquals(1_500, HargaKanal::dasarTurun(1_750));
        $this->assertEquals(11_900, HargaKanal::dasarTurun(13_999));
    }

    public function test_shopee_dihitung_dari_harga_dasar_dibulatkan_naik(): void
    {
        $this->assertEquals(45_900, HargaKanal::shopeeDariDasar(38_900)); // 45.765 → 45.900
        $this->assertEquals(2_400, HargaKanal::shopeeDariDasar(2_000));   // 2.353 → 2.400
        $this->assertNull(HargaKanal::shopeeDariDasar(0));
        $this->assertNull(HargaKanal::shopeeDariDasar(null));
    }

    public function test_tiktok_dinaikkan_supaya_bersihnya_sama_dengan_shopee(): void
    {
        $this->assertEquals(59_900, HargaKanal::dariShopee(56_999, 'tiktok_tokopedia'));
        $this->assertEquals(73_900, HargaKanal::dariShopee(69_950, 'tiktok_tokopedia'));

        // Bersih TikTok ≥ bersih Shopee pada harga hasil rumus.
        $tiktok = HargaKanal::dariShopee(100_000, 'tiktok_tokopedia');
        $this->assertGreaterThanOrEqual(100_000 * (1 - 0.1635) - 1_609, $tiktok * (1 - 0.2296));
    }

    public function test_produk_murah_tidak_dibuat_lebih_murah_dari_shopee(): void
    {
        $this->assertEquals(18_999, HargaKanal::dariShopee(18_999, 'tiktok_tokopedia'));
        $this->assertEquals(2_999, HargaKanal::dariShopee(2_999, 'tiktok_tokopedia'));
    }

    public function test_lazada_ikut_shopee_dan_kanal_tak_dikenal_kosong(): void
    {
        $this->assertEquals(56_999, HargaKanal::dariShopee(56_999, 'lazada'));
        $this->assertNull(HargaKanal::dariShopee(56_999, 'website'));

        $semua = HargaKanal::semuaDariDasar(38_900);
        $this->assertSame(['shopee', 'tiktok_tokopedia', 'lazada'], array_keys($semua));
        $this->assertEquals(45_900, $semua['shopee']);
        $this->assertEquals(45_900, $semua['lazada']);
        $this->assertGreaterThan(45_900, $semua['tiktok_tokopedia']);
    }
}
