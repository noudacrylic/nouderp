<?php

namespace App\Modules\POS\Models;

use App\Modules\Sales\Models\SalesOrder;
use App\Modules\SDM\Models\Karyawan;
use Illuminate\Database\Eloquent\Model;

/** Satu paket yang dipacking di Meja Packing — lihat MejaPackingService. */
class PackingCatatan extends Model
{
    protected $table = 'packing_catatan';

    protected $fillable = [
        'sales_order_id', 'sales_delivery_id', 'kode', 'resi', 'jenis_paket', 'meja', 'karyawan_id', 'user_id',
        'status', 'mulai_at', 'selesai_at', 'cara_selesai', 'ulang',
        'video_path', 'video_mime', 'video_potong', 'video_bytes', 'video_status',
    ];

    protected $casts = [
        'mulai_at'   => 'datetime',
        'selesai_at' => 'datetime',
        'ulang'      => 'boolean',
    ];

    public function order()
    {
        return $this->belongsTo(SalesOrder::class, 'sales_order_id');
    }

    public function karyawan()
    {
        return $this->belongsTo(Karyawan::class, 'karyawan_id');
    }

    public function detik(): ?int
    {
        if (!$this->mulai_at) return null;

        return (int) $this->mulai_at->diffInSeconds($this->selesai_at ?? now(), true);
    }
}
