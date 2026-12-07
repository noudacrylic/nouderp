<?php

namespace App\Modules\CRM\Models;

use App\Modules\Sales\Models\SalesOrder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Sapaan request nama instansi untuk satu pesanan KS/BC — lihat SapaDesainService. */
class CrmSapaDesain extends Model
{
    protected $table = 'crm_sapa_desain';

    public const DISAPA   = 'disapa';
    /** BC preorder: sudah disapa tanpa tenggat, menunggu barang siap untuk sapaan kedua. */
    public const TUNGGU_STOK = 'tunggu_stok';
    public const DIBALAS  = 'dibalas';
    public const STANDAR  = 'standar';
    public const DILEWATI = 'dilewati';
    public const BATAL    = 'batal';
    public const GAGAL    = 'gagal';

    protected $fillable = [
        'sales_order_id', 'conversation_id', 'status', 'alasan', 'teks', 'disapa_at', 'batas_at', 'selesai_at',
    ];

    protected $casts = [
        'disapa_at'  => 'datetime',
        'batas_at'   => 'datetime',
        'selesai_at' => 'datetime',
    ];

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(CrmConversation::class, 'conversation_id');
    }
}
