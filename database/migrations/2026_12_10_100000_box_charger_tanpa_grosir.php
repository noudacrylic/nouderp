<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Box Charger tanpa harga grosir (10 Des 2026, keputusan pemilik): berapa pun jumlahnya harga per
 * pcs = harga 1 pcs. Hanya mengisi params.grosir_aktif = 0; pengaturan lain kategori tetap.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->setel(0);
    }

    public function down(): void
    {
        $this->setel(null);
    }

    private function setel(?int $nilai): void
    {
        $row = DB::table('custom_price_categories')->where('code', 'box_charger')->first();
        if (! $row) {
            return;
        }
        $params = json_decode($row->params ?? 'null', true) ?: [];
        if ($nilai === null) {
            unset($params['grosir_aktif']);
        } else {
            $params['grosir_aktif'] = $nilai;
        }
        DB::table('custom_price_categories')->where('id', $row->id)
            ->update(['params' => $params ? json_encode($params) : null]);
    }
};
