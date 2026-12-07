<?php

namespace App\Modules\CRM\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Satu follow-up penawaran oleh AI — lihat FollowupService & migrasi 2026_12_07_170000. */
class CrmFollowup extends Model
{
    protected $table = 'crm_followup';

    public const ANTRE    = 'antre';
    public const SIAP     = 'siap';
    public const BAYANGAN = 'bayangan';
    public const TERKIRIM = 'terkirim';
    public const DILEWATI = 'dilewati';
    public const BATAL    = 'batal';
    public const GAGAL    = 'gagal';

    public const LABEL = [
        self::ANTRE    => 'Menunggu dinilai',
        self::SIAP     => 'Menunggu giliran kirim',
        self::BAYANGAN => 'Bayangan (tidak dikirim)',
        self::TERKIRIM => 'Terkirim',
        self::DILEWATI => 'Tidak layak',
        self::BATAL    => 'Batal',
        self::GAGAL    => 'Gagal kirim',
    ];

    protected $fillable = [
        'conversation_id', 'ke', 'status', 'jadwal_at', 'teks', 'alasan', 'percobaan', 'message_id', 'dikirim_at',
    ];

    protected $casts = [
        'jadwal_at'  => 'datetime',
        'dikirim_at' => 'datetime',
        'ke'         => 'integer',
        'percobaan'  => 'integer',
    ];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(CrmConversation::class, 'conversation_id');
    }
}
