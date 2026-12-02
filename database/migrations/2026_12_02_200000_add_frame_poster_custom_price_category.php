<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Kategori Harga Custom "Frame Poster" (2 Des 2026) — AF ukuran custom, proses hanya CNC.
 * Setting Rp30.000, markup 50%, sisa 15%; bahan bawaan 2 mm bening (sama dengan AF ready).
 * Pemilik menyesuaikan dari layar Hitung.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('custom_price_categories')->where('code', 'frame_poster')->exists()) {
            return;
        }

        $bening2 = DB::table('products')->where('sku', 'LBR-122x244-2-TR')->value('id');

        DB::table('custom_price_categories')->insert([
            'code'                   => 'frame_poster',
            'name'                   => 'Frame Poster',
            'setup_cost'             => 30000,
            'markup_percent'         => 50,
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
        DB::table('custom_price_categories')->where('code', 'frame_poster')->delete();
    }
};
