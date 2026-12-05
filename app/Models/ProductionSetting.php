<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductionSetting extends Model
{
    protected $table = 'production_settings';

    protected $fillable = [
        'score_sales_period',
        'score_period_mode',
        'score_period_start',
        'score_period_end',
        'testing_mode',
        'alasan_pending_wajib',
        'merk_akrilik',
        'merk_akrilik_wajib',
        'penilaian_param',
        'penilaian_packing',
    ];

    protected $casts = [
        'score_sales_period' => 'integer',
        'score_period_start' => 'date',
        'score_period_end'   => 'date',
        'testing_mode'       => 'boolean',
        'alasan_pending_wajib' => 'boolean',
        'merk_akrilik'       => 'array',
        'merk_akrilik_wajib' => 'boolean',
        'penilaian_param'    => 'array',
        'penilaian_packing'  => 'array',
    ];

    /** Mode testing aktif → start/lanjut task tidak butuh scan sidik jari. */
    public static function isTestingMode(): bool
    {
        return (bool) (static::first()?->testing_mode ?? false);
    }

    /** Pause manual wajib memilih alasan (ProductionStepTimeLog::ALASAN_PENDING). */
    public static function isAlasanPendingWajib(): bool
    {
        return (bool) (static::first()?->alasan_pending_wajib ?? false);
    }

    /** Daftar merk akrilik yang bisa dipilih operator CNC saat Mulai. */
    public static function daftarMerkAkrilik(): array
    {
        return array_values(static::first()?->merk_akrilik ?? []);
    }

    /** Mulai langkah CNC wajib memilih merk akrilik. */
    public static function isMerkAkrilikWajib(): bool
    {
        return (bool) (static::first()?->merk_akrilik_wajib ?? false);
    }

    public static function getSalesPeriod(): int
    {
        $setting = static::first();
        return $setting ? (int) $setting->score_sales_period : 1;
    }

    /**
     * Simpan pengaturan periode. Mode:
     *   'week'   → 7 hari terakhir
     *   'months' → $salesPeriod bulan terakhir (1/2/3)
     *   'range'  → rentang tanggal tetap [$start, $end]
     */
    public static function savePeriod(string $mode, int $salesPeriod = 1, ?string $start = null, ?string $end = null): void
    {
        $setting = static::first() ?? new static();
        $setting->score_period_mode  = $mode;
        $setting->score_sales_period = max(1, $salesPeriod);
        $setting->score_period_start = $mode === 'range' ? $start : null;
        $setting->score_period_end   = $mode === 'range' ? $end : null;
        $setting->save();
    }

    /** (Lama) — dipertahankan untuk kompatibilitas. */
    public static function upsert(int $salesPeriod): void
    {
        static::savePeriod('months', $salesPeriod);
    }
}
