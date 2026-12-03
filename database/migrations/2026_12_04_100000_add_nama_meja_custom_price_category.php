<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Kategori Harga Custom "Nama Meja" (4 Des 2026) — NM ukuran custom, CNC lalu tekuk.
 * Setting Rp20.000, markup 60%, sisa 15%; bahan bawaan 2 mm bening, model bawaan 1 sisi.
 * Pemilik menyesuaikan dari layar Hitung.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('custom_price_categories')->where('code', 'nama_meja')->exists()) {
            return;
        }

        $bening2 = DB::table('products')->where('sku', 'LBR-122x244-2-TR')->value('id');

        DB::table('custom_price_categories')->insert([
            'code'                   => 'nama_meja',
            'name'                   => 'Nama Meja',
            'setup_cost'             => 20000,
            'markup_percent'         => 60,
            'waste_percent'          => 15,
            'min_order_enabled'      => false,
            'params'                 => $bening2 ? json_encode(['form_default' => ['bahan.utama' => (string) $bening2]]) : null,
            'cnc_department_id'      => DB::table('production_departments')->where('name', 'like', '%CNC%')->value('id'),
            'assembly_department_id' => DB::table('production_departments')->where('name', 'like', '%ssembl%')->value('id'),
            'created_at'             => now(),
            'updated_at'             => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('custom_price_categories')->where('code', 'nama_meja')->delete();
    }
};
