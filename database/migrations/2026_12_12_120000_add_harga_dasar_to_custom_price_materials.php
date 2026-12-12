<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Harga dasar per lembar untuk Harga Custom. Null = ikut harga beli terakhir.
 * Terpisah dari `material_price_assumptions`, yang isinya simulasi HPP (mode ?asumsi=1).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('custom_price_materials', function (Blueprint $table) {
            $table->decimal('harga_dasar', 15, 2)->nullable()->after('cut_speed');
        });
    }

    public function down(): void
    {
        Schema::table('custom_price_materials', function (Blueprint $table) {
            $table->dropColumn('harga_dasar');
        });
    }
};
