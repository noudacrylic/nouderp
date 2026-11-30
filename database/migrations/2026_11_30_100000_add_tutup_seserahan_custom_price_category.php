<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Kategori Harga Custom "Tutup Seserahan" — belum ada versi ready, dijual lewat web (ambil di
 * toko / kurir instant). Pesanan banyak ukuran: setting sekali per pesanan, tanpa grosir.
 * Setting Rp50.000, markup 60%, sisa 15% (pemilik menyesuaikan dari layar Hitung).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('custom_price_categories')->where('code', 'tutup_seserahan')->exists()) {
            return;
        }

        DB::table('custom_price_categories')->insert([
            'code'                   => 'tutup_seserahan',
            'name'                   => 'Tutup Seserahan',
            'setup_cost'             => 50000,
            'markup_percent'         => 60,
            'waste_percent'          => 15,
            'min_order_enabled'      => false,
            'cnc_department_id'      => DB::table('production_departments')->where('name', 'like', '%CNC%')->value('id'),
            'assembly_department_id' => DB::table('production_departments')->where('name', 'like', '%ssembl%')->value('id'),
            'created_at'             => now(),
            'updated_at'             => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('custom_price_categories')->where('code', 'tutup_seserahan')->delete();
    }
};
