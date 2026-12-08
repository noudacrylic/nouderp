<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Kategori Harga Custom "Box Charger" (8 Des 2026) — BC ukuran & jumlah kotak custom.
 * Setting Rp50.000, markup 50%, sisa 15%; bahan bawaan sama dengan BC ready: body 3 mm putih
 * kapur, pintu 3 mm bening. Pemilik menyesuaikan dari layar Hitung.
 *
 * Faktor CNC manual 1,45: rumus hanya menghitung keliling luar panel, padahal BC penuh lubang stop
 * kontak, slot sambungan, dan lubang baut/engsel/kunci. 6 OP BC-2x2 (Nov–Des 2026): timer CNC
 * ±43 mnt vs rumus 30 mnt.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('custom_price_categories')->where('code', 'box_charger')->exists()) {
            return;
        }

        $body  = DB::table('products')->where('sku', 'LBR-122x244-3-PK')->value('id');
        $pintu = DB::table('products')->where('sku', 'LBR-122x244-3-TR')->value('id');
        $bawaan = array_filter(['bahan.utama' => $body ? (string) $body : null, 'bahan.pintu' => $pintu ? (string) $pintu : null]);

        DB::table('custom_price_categories')->insert([
            'code'                   => 'box_charger',
            'name'                   => 'Box Charger',
            'setup_cost'             => 50000,
            'markup_percent'         => 50,
            'waste_percent'          => 15,
            'min_order_enabled'      => false,
            'cnc_factor_manual'      => 1.45,
            'params'                 => $bawaan ? json_encode(['form_default' => $bawaan]) : null,
            'cnc_department_id'      => DB::table('production_departments')->where('name', 'like', '%CNC%')->value('id'),
            'assembly_department_id' => DB::table('production_departments')->where('name', 'like', '%ssembl%')->value('id'),
            'created_at'             => now(),
            'updated_at'             => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('custom_price_categories')->where('code', 'box_charger')->delete();
    }
};
