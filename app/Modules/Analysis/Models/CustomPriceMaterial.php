<?php

namespace App\Modules\Analysis\Models;

use Illuminate\Database\Eloquent\Model;

/** Tebal, kecepatan potong & harga dasar (null = harga beli terakhir) satu bahan lembaran. Ukuran lembar ada di ProductionRawMaterial. */
class CustomPriceMaterial extends Model
{
    protected $table = 'custom_price_materials';

    protected $fillable = ['product_id', 'tebal_mm', 'cut_speed', 'harga_dasar'];

    protected $casts = [
        'tebal_mm'  => 'float',
        'cut_speed' => 'float',
        'harga_dasar' => 'float',
    ];
}
