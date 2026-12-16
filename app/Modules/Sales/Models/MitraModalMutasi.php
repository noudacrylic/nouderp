<?php

namespace App\Modules\Sales\Models;

use App\Core\Accounting\Account;
use Illuminate\Database\Eloquent\Model;

/**
 * Mutasi pinjaman iklan & tabungan modal partner dropship (perjanjian Pasal 2A).
 *  - pencairan: Noud meminjamkan uang iklan (Dr 1151 / Cr kas);
 *  - cicilan: bagian disisihkan dari setoran partner melunasi pinjaman (Dr kas / Cr 1151);
 *  - tabungan: setelah pinjaman lunas, bagian disisihkan menjadi tabungan modal (Dr kas / Cr 2131).
 */
class MitraModalMutasi extends Model
{
    protected $table = 'mitra_modal_mutasi';

    protected $fillable = [
        'mitra_dropship_id', 'tanggal', 'jenis', 'jumlah', 'mitra_setoran_id', 'cash_account_id',
        'journal_id', 'bukti_path', 'catatan', 'created_by',
    ];

    protected $casts = [
        'tanggal' => 'date',
        'jumlah'  => 'decimal:2',
    ];

    public const JENIS = [
        'pencairan' => ['Pinjaman iklan dicairkan', 'bg-amber-100 text-amber-700'],
        'cicilan'   => ['Cicilan pinjaman', 'bg-sky-100 text-sky-700'],
        'tabungan'  => ['Tabungan modal', 'bg-emerald-100 text-emerald-700'],
    ];

    public const AKUN_PINJAMAN = '1151';
    public const AKUN_TABUNGAN = '2131';

    public function mitra()
    {
        return $this->belongsTo(MitraDropship::class, 'mitra_dropship_id');
    }

    public function cashAccount()
    {
        return $this->belongsTo(Account::class, 'cash_account_id');
    }
}
