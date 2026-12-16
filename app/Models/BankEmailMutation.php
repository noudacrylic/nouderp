<?php

namespace App\Models;

use App\Core\Accounting\Account;
use Illuminate\Database\Eloquent\Model;

/** Satu mutasi bank dari email notifikasi + nasib pencatatannya. */
class BankEmailMutation extends Model
{
    public const BARU      = 'baru';       // belum ada di buku, menunggu / sudah dikirim ke Telegram
    public const TERCATAT  = 'tercatat';   // dicatat lewat tombol Telegram
    public const SUDAH_ADA = 'sudah_ada';  // ternyata sudah dicatat di ERP
    public const DIABAIKAN = 'diabaikan';

    public const KELUAR = 'keluar';
    public const MASUK  = 'masuk';

    protected $fillable = [
        'message_id', 'bank', 'rekening', 'cash_account_id', 'arah', 'amount', 'waktu', 'keterangan', 'referensi', 'kunci',
        'status', 'dokumen_type', 'dokumen_id', 'dokumen_number', 'journal_line_id', 'dikirim_at', 'pesan_telegram',
        'diputus_oleh', 'diputus_at',
    ];

    protected $casts = [
        'amount'         => 'decimal:2',
        'waktu'          => 'datetime',
        'dikirim_at'     => 'datetime',
        'diputus_at'     => 'datetime',
        'pesan_telegram' => 'array',
    ];

    public function cashAccount()
    {
        return $this->belongsTo(Account::class, 'cash_account_id');
    }

    public function keluar(): bool
    {
        return $this->arah === self::KELUAR;
    }
}
