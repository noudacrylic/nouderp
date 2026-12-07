<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Box Charger preorder (keputusan owner 8 Des 2026): sapaan pertama tanpa tenggat. Pesanan BC
 * yang terlanjur disapa dengan tenggat 12.00 (7 Des) dialihkan ke alur BC: menunggu barang siap,
 * lalu disapa lagi dengan tenggat. Tanpa ini kartunya jadi stiker standar padahal barangnya
 * belum diproduksi.
 */
return new class extends Migration
{
    public function up(): void
    {
        $so = DB::table('sales_order_items as i')->join('products as p', 'p.id', '=', 'i.product_id')
            ->where('p.sku', 'like', 'BC-%')->select('i.sales_order_id');

        DB::table('crm_sapa_desain')->where('status', 'disapa')->whereIn('sales_order_id', $so)
            ->update(['status' => 'tunggu_stok', 'batas_at' => null, 'updated_at' => now()]);
    }

    public function down(): void {}
};
