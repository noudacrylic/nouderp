<?php

namespace App\Models;

use App\Modules\Finance\Models\BankTransfer;
use Illuminate\Database\Eloquent\Model;

/** Satu email "Payout Request" Midtrans dan nasib pencatatannya. */
class MidtransPayout extends Model
{
    public const DICATAT   = 'dicatat';    // transfer baru dibuat dari email ini
    public const SUDAH_ADA = 'sudah_ada';  // transfer yang sama sudah dicatat tangan — ditautkan saja
    public const GAGAL     = 'gagal';      // email tidak terbaca / gagal posting — perlu dicek manusia

    protected $fillable = [
        'message_id', 'payout_id', 'tanggal', 'email_at', 'gross_amount', 'mdr', 'net_amount',
        'rekening_tujuan', 'bank_transfer_id', 'status', 'catatan',
    ];

    protected $casts = [
        'tanggal'      => 'date',
        'email_at'     => 'datetime',
        'gross_amount' => 'decimal:2',
        'mdr'          => 'decimal:2',
        'net_amount'   => 'decimal:2',
    ];

    public function bankTransfer()
    {
        return $this->belongsTo(BankTransfer::class);
    }
}
