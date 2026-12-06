<?php

namespace App\Modules\Sales\Models;

use App\Core\Inventory\Product;
use Illuminate\Database\Eloquent\Model;

/**
 * Harga beli mitra per produk. Perubahan harga = baris baru dengan tanggal berlaku baru,
 * supaya pesanan lama tetap bisa dijelaskan dengan harga yang berlaku saat itu.
 */
class MitraHarga extends Model
{
    protected $table = 'mitra_harga';

    protected $fillable = ['mitra_dropship_id', 'product_id', 'harga', 'berlaku_mulai', 'created_by'];

    protected $casts = [
        'harga'         => 'decimal:2',
        'berlaku_mulai' => 'date',
    ];

    public function mitra()
    {
        return $this->belongsTo(MitraDropship::class, 'mitra_dropship_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
