<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Harga Custom Tempat Obat: packing kayu dihitung 30 pcs per peti (pemilik, 29 Nov 2026) —
 * jarang ada yang beli 1 pcs, jadi peti per pcs terlalu mahal. Tiap ukuran peti + 10 cm.
 */
return new class extends Migration
{
    public function up(): void
    {
        $row = DB::table('custom_price_categories')->where('code', 'tempat_obat')->first();
        if (!$row) {
            return;
        }

        $params = json_decode($row->params ?? '[]', true) ?: [];
        $params += ['kayu_isi_per_peti' => 30, 'kayu_tambah_isi' => 10];

        DB::table('custom_price_categories')->where('id', $row->id)->update([
            'params'     => json_encode($params),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        $row = DB::table('custom_price_categories')->where('code', 'tempat_obat')->first();
        if (!$row) {
            return;
        }

        $params = json_decode($row->params ?? '[]', true) ?: [];
        unset($params['kayu_isi_per_peti'], $params['kayu_tambah_isi']);

        DB::table('custom_price_categories')->where('id', $row->id)->update(['params' => json_encode($params)]);
    }
};
