<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductPrice extends Model
{
    protected $fillable = [
        'product_id',
        'unit_name',
        'channel',
        'price'
    ];

    /**
     * `products.base_price` disamakan dengan baris harga default pertama — itulah harga dasar
     * yang dibaca web & ERP (display_price). Halaman bundle & HPP membaca kolom base_price;
     * tanpa ini kolom itu basi setiap kali harga diubah dari master produk atau CRM.
     * Lewat query, bukan model, supaya tidak memicu observer produk.
     */
    protected static function booted(): void
    {
        static::saved(function (ProductPrice $harga) {
            if (($harga->channel ?? 'default') !== 'default' || !$harga->product_id) {
                return;
            }
            $pertama = static::where('product_id', $harga->product_id)
                ->where('channel', 'default')->orderBy('id')->value('id');

            if ((int) $pertama === (int) $harga->id) {
                \Illuminate\Support\Facades\DB::table('products')->where('id', $harga->product_id)
                    ->where(fn ($q) => $q->whereNull('base_price')->orWhere('base_price', '!=', $harga->price))
                    ->update(['base_price' => $harga->price]);
            }
        });
    }

    public function product()
    {
        return $this->belongsTo(\App\Core\Inventory\Product::class);
    }
}
