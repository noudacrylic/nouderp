<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Harga Custom Tempat Obat: peti kayu mengikuti jumlah pesanan (seluruh pesanan satu peti),
 * bukan patokan 30 pcs (pemilik, 29 Nov 2026). kayu_isi_per_peti 0 = tanpa batas isi.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->set(0);
    }

    public function down(): void
    {
        $this->set(30);
    }

    private function set(int $isi): void
    {
        $row = DB::table('custom_price_categories')->where('code', 'tempat_obat')->first();
        if (!$row) {
            return;
        }

        $params = json_decode($row->params ?? '[]', true) ?: [];
        $params['kayu_isi_per_peti'] = $isi;

        DB::table('custom_price_categories')->where('id', $row->id)->update([
            'params'     => json_encode($params),
            'updated_at' => now(),
        ]);
    }
};
