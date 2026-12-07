<?php

namespace App\Modules\Finance\Services;

use App\Core\Accounting\IncomeStatementService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Simulasi "seandainya Noud memakai pajak normal" (PT Perorangan, PPh badan atas laba)
 * dibanding kondisi sekarang (orang pribadi, PPh final 0,5% dari omzet), memakai data ERP:
 * omzet (Laporan Pajak), laba bersih (Laba Rugi) dan prive pemilik (dianggap dividen).
 *
 * Semua angka pajak dihitung SETAHUN: data periode yang dipilih disetahunkan (× 12 / jumlah bulan),
 * karena lapisan PPh 21, PTKP, batas Rp4,8 M dan Pasal 31E berlaku per tahun.
 * Ini alat bantu diskusi, bukan hitungan SPT: koreksi fiskal, penyusutan fiskal, dsb. tidak dihitung.
 */
class SimulasiPajakNormalService
{
    public const PTKP = [
        'TK/0' => 54_000_000, 'TK/1' => 58_500_000, 'TK/2' => 63_000_000, 'TK/3' => 67_500_000,
        'K/0'  => 58_500_000, 'K/1'  => 63_000_000, 'K/2'  => 67_500_000, 'K/3'  => 72_000_000,
    ];

    /** Lapisan PPh 21 (UU HPP): [batas atas PKP setahun, tarif]. */
    public const LAPISAN_PPH21 = [
        [60_000_000, 0.05],
        [250_000_000, 0.15],
        [500_000_000, 0.25],
        [5_000_000_000, 0.30],
        [PHP_INT_MAX, 0.35],
    ];

    public const TARIF_BADAN      = 0.22;
    public const BATAS_31E_OMZET  = 50_000_000_000;  // fasilitas Pasal 31E hanya untuk omzet ≤ Rp50 M
    public const BAGIAN_31E       = 4_800_000_000;   // bagian omzet yang mendapat potongan tarif 50%
    public const TARIF_DIVIDEN    = 0.10;
    public const TARIF_PPN_EFEKTIF = 0.11;           // 12% × DPP 11/12
    public const BIAYA_JABATAN_MAKS = 6_000_000;     // 5% bruto, maks Rp6 jt setahun

    public function __construct(
        private IncomeStatementService $labaRugi,
        private PphFinalReportService $pajak,
    ) {}

    /** Bulan pertama yang datanya penuh: bulan faktur penjualan pertama, dilewati bila faktur pertama bukan tanggal 1. */
    public function bulanAwalData(): Carbon
    {
        $pertama = DB::table('sales_invoices')->min('invoice_date');
        if (!$pertama) {
            return now()->startOfMonth();
        }
        $d = Carbon::parse($pertama);

        return $d->day > 1 ? $d->copy()->addMonthNoOverflow()->startOfMonth() : $d->copy()->startOfMonth();
    }

    /**
     * Data per bulan dari ERP untuk rentang [$dari, $sampai] (awal bulan s.d. awal bulan).
     *
     * @return array<int, array{bulan: Carbon, omzet: float, laba: float, pph_dibukukan: float, pph_dipungut: float, laba_sebelum_pajak: float, hpp: float, prive: float}>
     */
    public function dataBulanan(Carbon $dari, Carbon $sampai): array
    {
        $rekap = [];
        $hasil = [];
        for ($m = $dari->copy()->startOfMonth(); $m->lte($sampai); $m->addMonthNoOverflow()) {
            $tahun = $m->year;
            $rekap[$tahun] ??= $this->pajak->rekapTahun($tahun)['bulan'];
            $pjk = $rekap[$tahun][$m->month] ?? [];

            $akhir = $m->copy()->endOfMonth();
            $lr = $this->labaRugi->summary($m->copy(), $akhir);
            $pphBuku = (float) (collect($lr['opex'])->merge($lr['nonopExpense'])->merge($lr['cogs'])
                ->firstWhere('code', PphFinalReportService::AKUN_PPH_FINAL)->balance ?? 0);
            $dipungut = (float) ($pjk['pajak_dipungut'] ?? 0);

            $hasil[] = [
                'bulan'              => $m->copy(),
                'omzet'              => (float) ($pjk['omzet_neto'] ?? 0),
                'laba'               => (float) $lr['netIncome'],
                'pph_dibukukan'      => $pphBuku,
                'pph_dipungut'       => $dipungut,
                // PPh final (dibukukan di 5012 + dipotong marketplace di dalam potongan) bukan beban di pajak normal.
                'laba_sebelum_pajak' => (float) $lr['netIncome'] + $pphBuku + $dipungut,
                'hpp'                => (float) $lr['totalCogs'],
                'prive'              => $this->prive($m->copy(), $akhir),
            ];
        }

        return $hasil;
    }

    /** Pengambilan pemilik: mutasi debit − kredit akun ekuitas bernama Prive. */
    public function prive(Carbon $dari, Carbon $sampai): float
    {
        return (float) DB::table('journal_lines as jl')
            ->join('journals as j', 'j.id', '=', 'jl.journal_id')
            ->join('accounts as a', 'a.id', '=', 'jl.account_id')
            ->where('j.status', 'posted')
            ->whereBetween('j.date', [$dari->toDateString(), $sampai->toDateString()])
            ->where('a.type', 'equity')
            ->where('a.name', 'like', '%prive%')
            ->sum(DB::raw('jl.debit - jl.credit'));
    }

    /** PPh 21 setahun atas gaji bruto setahun. */
    public static function pph21(float $gajiTahun, float $ptkp): float
    {
        if ($gajiTahun <= 0) {
            return 0.0;
        }
        $biayaJabatan = min($gajiTahun * 0.05, self::BIAYA_JABATAN_MAKS);
        $pkp = floor(max(0.0, $gajiTahun - $biayaJabatan - $ptkp) / 1000) * 1000;

        $pajak = 0.0;
        $bawah = 0.0;
        foreach (self::LAPISAN_PPH21 as [$atas, $tarif]) {
            if ($pkp <= $bawah) {
                break;
            }
            $pajak += (min($pkp, $atas) - $bawah) * $tarif;
            $bawah = $atas;
        }

        return round($pajak);
    }

    /** PPh badan setahun; Pasal 31E: potongan 50% tarif atas bagian laba dari omzet s.d. Rp4,8 M. */
    public static function pphBadan(float $labaFiskal, float $omzetTahun, bool $pakai31E): float
    {
        if ($labaFiskal <= 0) {
            return 0.0;
        }
        if (!$pakai31E || $omzetTahun <= 0 || $omzetTahun > self::BATAS_31E_OMZET) {
            return round($labaFiskal * self::TARIF_BADAN);
        }
        $porsi = min(1.0, self::BAGIAN_31E / $omzetTahun);

        return round($labaFiskal * $porsi * self::TARIF_BADAN / 2 + $labaFiskal * (1 - $porsi) * self::TARIF_BADAN);
    }

    /** Kondisi sekarang: PPh final 0,5% atas omzet setahun, Rp500 jt pertama bebas (orang pribadi). */
    public static function pphFinalSekarang(float $omzetTahun): float
    {
        return round(max(0.0, $omzetTahun - PphFinalReportService::OMZET_BEBAS) * PphFinalReportService::TARIF_PERSEN / 100);
    }

    /**
     * Hitung skenario pajak normal setahun untuk satu angka gaji direktur.
     *
     * @param array{omzet: float, laba_sebelum_pajak: float, hpp: float, prive: float} $tahun  angka setahun
     * @param array{ptkp: float, pakai_31e: bool, investasi: bool, ppn: string, masukan_persen: float} $opsi
     */
    public static function skenario(array $tahun, float $gajiBulan, array $opsi): array
    {
        $gaji = $gajiBulan * 12;

        // PPN bila jadi PKP. harga_tetap: harga jual tidak naik → PPN keluar dari harga (memotong laba).
        // harga_naik: PPN ditanggung pembeli. Dua-duanya: PPN masukan dari pembelian berfaktur bisa dikreditkan.
        $masukan = round($tahun['hpp'] * max(0.0, min(100.0, $opsi['masukan_persen'])) / 100
            * self::TARIF_PPN_EFEKTIF / (1 + self::TARIF_PPN_EFEKTIF));
        $keluaran = 0.0;
        $efekPpnLaba = 0.0;
        if ($opsi['ppn'] === 'harga_tetap') {
            $keluaran = round($tahun['omzet'] * self::TARIF_PPN_EFEKTIF / (1 + self::TARIF_PPN_EFEKTIF));
            $efekPpnLaba = -$keluaran + $masukan;
        } elseif ($opsi['ppn'] === 'harga_naik') {
            $keluaran = round($tahun['omzet'] * self::TARIF_PPN_EFEKTIF);
            $efekPpnLaba = $masukan;
        } else {
            $masukan = 0.0;
        }

        $labaFiskal = $tahun['laba_sebelum_pajak'] + $efekPpnLaba - $gaji;
        $pphBadan = self::pphBadan($labaFiskal, $tahun['omzet'], $opsi['pakai_31e']);
        $labaSetelahPajak = $labaFiskal - $pphBadan;
        $pph21 = self::pph21($gaji, $opsi['ptkp']);

        // Prive dianggap dividen; bagian yang sudah diambil sebagai gaji tidak dihitung lagi.
        $mauDiambil = max(0.0, $tahun['prive'] - $gaji);
        $dividen = min($mauDiambil, max(0.0, $labaSetelahPajak));
        $diAtasLaba = $mauDiambil - $dividen;
        $pphDividen = $opsi['investasi'] ? 0.0 : round($dividen * self::TARIF_DIVIDEN);

        $total = $pphBadan + $pph21 + $pphDividen;

        return [
            'gaji_bulan'        => $gajiBulan,
            'gaji'              => $gaji,
            'ppn_keluaran'      => $keluaran,
            'ppn_masukan'       => $masukan,
            'ppn_setor'         => max(0.0, $keluaran - $masukan),
            'efek_ppn_laba'     => $efekPpnLaba,
            'laba_fiskal'       => $labaFiskal,
            'pph_badan'         => $pphBadan,
            'laba_setelah_pajak' => $labaSetelahPajak,
            'pph21'             => $pph21,
            'dividen'           => $dividen,
            'di_atas_laba'      => $diAtasLaba,
            'pph_dividen'       => $pphDividen,
            'total'             => $total,
            // Beban total termasuk PPN yang memotong laba (harga tetap) supaya sebanding dgn kondisi sekarang.
            'total_dengan_ppn'  => $total + ($opsi['ppn'] === 'harga_tetap' ? max(0.0, $keluaran - $masukan) : 0.0),
            'diterima_pemilik'  => $gaji - $pph21 + $dividen - $pphDividen,
        ];
    }

    /** Coba gaji 0 s.d. $maksBulan per kelipatan $langkah; kembalikan semua baris + yang total pajaknya terendah. */
    public static function cariGaji(array $tahun, array $opsi, float $maksBulan = 60_000_000, float $langkah = 1_000_000): array
    {
        $baris = [];
        $terbaik = null;
        for ($g = 0.0; $g <= $maksBulan; $g += $langkah) {
            $s = self::skenario($tahun, $g, $opsi);
            $baris[] = $s;
            if ($terbaik === null || $s['total'] < $terbaik['total'] - 0.5) {
                $terbaik = $s;
            }
        }

        return ['baris' => $baris, 'terbaik' => $terbaik];
    }
}
