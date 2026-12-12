<?php

namespace App\Modules\Sales\Models;

use App\Core\Inventory\Product;
use App\Modules\Analysis\Models\CustomPriceCategory;
use Illuminate\Database\Eloquent\Model;

/** Hitungan Harga Custom yang disepakati untuk satu produk custom (CS) di sebuah pesanan. */
class SalesOrderCustomCalc extends Model
{
    protected $fillable = ['sales_order_id', 'product_id', 'category_id', 'deskripsi', 'bahan', 'qty', 'isi', 'ukuran', 'harga', 'created_by'];

    protected $casts = [
        'qty'    => 'float',
        'isi'    => 'array',
        'ukuran' => 'array',
        'harga'  => 'array',
    ];

    public function order()
    {
        return $this->belongsTo(SalesOrder::class, 'sales_order_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function category()
    {
        return $this->belongsTo(CustomPriceCategory::class, 'category_id');
    }

    public function pembuat()
    {
        return $this->belongsTo(\App\Models\User::class, 'created_by');
    }
}
