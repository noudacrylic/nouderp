<?php

namespace App\Modules\Production\Models;

use App\Core\Inventory\Product;
use App\Modules\Analysis\Models\CustomPriceCategory;
use Illuminate\Database\Eloquent\Model;

/** Satu ukuran produk custom bebas (CS) di sebuah OP: isian resep Harga Custom + jumlahnya. */
class ProductionOrderCustomSize extends Model
{
    protected $fillable = ['production_order_id', 'product_id', 'category_id', 'label', 'qty', 'input', 'calc_id', 'created_by'];

    protected $casts = [
        'qty'   => 'float',
        'input' => 'array',
    ];

    public function order()
    {
        return $this->belongsTo(ProductionOrder::class, 'production_order_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function category()
    {
        return $this->belongsTo(CustomPriceCategory::class, 'category_id');
    }
}
