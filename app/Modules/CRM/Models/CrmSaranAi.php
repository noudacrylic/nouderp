<?php

namespace App\Modules\CRM\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu saran balasan dari agen CS Shopee untuk satu pesan pembeli (mode saran).
 * Lihat migrasi 2026_11_01_100000 untuk alur & alasannya.
 */
class CrmSaranAi extends Model
{
    public const BARU        = 'baru';
    public const DIPAKAI     = 'dipakai';
    public const DIABAIKAN   = 'diabaikan';
    public const KEDALUWARSA = 'kedaluwarsa';   // pembeli mengirim pesan baru sebelum diputus
    public const TAK_PERLU   = 'tak_perlu';     // ucapan terima kasih, stiker, dll.
    public const GAGAL       = 'gagal';

    // Hasil pemeriksaan manual owner (kolom tinjauan).
    public const TEPAT = 'tepat';
    public const SALAH = 'salah';

    // Kolom otomatis: jejak kirim otomatis di luar jam kerja.
    public const OTO_BAYANGAN = 'bayangan';
    public const OTO_TERKIRIM = 'terkirim';
    public const OTO_GAGAL    = 'gagal';

    protected $table = 'crm_saran_ai';

    protected $fillable = [
        'conversation_id', 'untuk_message_id', 'agent_run_id', 'butir', 'teks', 'lempar_ke', 'alasan',
        'status', 'otomatis', 'teks_terkirim', 'diubah', 'catatan', 'diputus_oleh', 'diputus_at',
        'tinjauan', 'koreksi', 'ditinjau_oleh', 'ditinjau_at',
        'pesanan', 'pesanan_ringkasan', 'pesanan_so_id', 'harga_custom',
    ];

    protected $casts = [
        'diubah'      => 'boolean',
        'pesanan'     => 'array',
        'diputus_at'  => 'datetime',
        'ditinjau_at' => 'datetime',
    ];

    public function pesan(): BelongsTo
    {
        return $this->belongsTo(CrmMessage::class, 'untuk_message_id');
    }

    public function peninjau(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ditinjau_oleh');
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(CrmConversation::class, 'conversation_id');
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(CrmAgentRun::class, 'agent_run_id');
    }

    public function pemutus(): BelongsTo
    {
        return $this->belongsTo(User::class, 'diputus_oleh');
    }
}
