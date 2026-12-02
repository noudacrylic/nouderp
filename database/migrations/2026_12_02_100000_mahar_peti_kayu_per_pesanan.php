<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Harga Custom Frame Mahar: packing kayu satu peti per pesanan (seperti Tempat Obat), tiap
 * ukuran peti + 6 cm (pemilik, 2 Des 2026). Sebelumnya satu peti per pcs.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->set(['kayu_isi_per_peti' => 0, 'kayu_tambah_isi' => 6]);
    }

    public function down(): void
    {
        $this->set(['kayu_isi_per_peti' => 1, 'kayu_tambah_isi' => 10]);
    }

    private function set(array $nilai): void
    {
        $row = DB::table('custom_price_categories')->where('code', 'mahar')->first();
        if (!$row) {
            return;
        }

        $params = array_merge(json_decode($row->params ?? '[]', true) ?: [], $nilai);
        DB::table('custom_price_categories')->where('id', $row->id)->update([
            'params'     => json_encode($params),
            'updated_at' => now(),
        ]);
    }
};
