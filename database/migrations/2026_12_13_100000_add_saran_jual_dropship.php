<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Saran harga jual partner dropship dipisah dari harga Shopee Noud (harga Noud sengaja
 * dibuat lebih mahal dari partner), dan estimasi untung partner ikut menghitung biaya
 * tetap marketplace per pesanan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_channel_prices', function (Blueprint $table) {
            // Hanya dipakai baris kanal `dropship`; null = ikut harga Shopee Noud.
            $table->decimal('saran_jual', 15, 2)->nullable()->after('price');
        });
        Schema::table('mitra_dropship', function (Blueprint $table) {
            $table->decimal('estimasi_fee_tetap', 12, 2)->default(1600)->after('estimasi_fee_persen');
        });
    }

    public function down(): void
    {
        Schema::table('product_channel_prices', fn (Blueprint $t) => $t->dropColumn('saran_jual'));
        Schema::table('mitra_dropship', fn (Blueprint $t) => $t->dropColumn('estimasi_fee_tetap'));
    }
};
