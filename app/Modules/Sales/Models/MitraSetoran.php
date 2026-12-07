<?php

namespace App\Modules\Sales\Models;

use App\Core\Accounting\Account;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Bukti setor partner dropship. Menunggu → diterima (jadi pembayaran pelanggan yang melunasi
 * faktur tertua dulu) atau ditolak (dengan alasan, tampil di aplikasi partner).
 */
class MitraSetoran extends Model
{
    protected $table = 'mitra_setoran';

    protected $fillable = [
        'mitra_dropship_id', 'tanggal', 'jumlah', 'bukti_path', 'catatan_mitra', 'status', 'alasan_tolak',
        'cash_account_id', 'payment_ids', 'diunggah_oleh', 'diverifikasi_oleh', 'diverifikasi_at',
    ];

    protected $casts = [
        'tanggal'         => 'date',
        'jumlah'          => 'decimal:2',
        'payment_ids'     => 'array',
        'diverifikasi_at' => 'datetime',
    ];

    public const STATUS = [
        'menunggu' => ['Menunggu verifikasi', 'bg-amber-100 text-amber-700'],
        'diterima' => ['Diterima', 'bg-emerald-100 text-emerald-700'],
        'ditolak'  => ['Ditolak', 'bg-red-100 text-red-700'],
    ];

    public function mitra()
    {
        return $this->belongsTo(MitraDropship::class, 'mitra_dropship_id');
    }

    public function cashAccount()
    {
        return $this->belongsTo(Account::class, 'cash_account_id');
    }

    public function pengunggah()
    {
        return $this->belongsTo(User::class, 'diunggah_oleh');
    }
}
