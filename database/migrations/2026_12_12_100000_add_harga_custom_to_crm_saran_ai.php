<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hasil alat hitung_harga_custom yang dipakai saran: saran berisi harga custom ditahan untuk
 * dicek admin sebelum terkirim (keputusan owner 12 Des 2026).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_saran_ai', function (Blueprint $table) {
            $table->text('harga_custom')->nullable()->after('pesanan_so_id');
        });
    }

    public function down(): void
    {
        Schema::table('crm_saran_ai', function (Blueprint $table) {
            $table->dropColumn('harga_custom');
        });
    }
};
