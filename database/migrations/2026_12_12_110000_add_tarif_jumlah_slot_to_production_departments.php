<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jumlah slot (mesin CNC / orang Assembling) yang dipakai sebagai DASAR TARIF per slot-jam,
 * supaya harga tidak ikut bergeser tiap kali orang bertambah/berkurang. Null = ikut jumlah nyata.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('production_departments', function (Blueprint $table) {
            $table->unsignedSmallInteger('tarif_jumlah_slot')->nullable()->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('production_departments', function (Blueprint $table) {
            $table->dropColumn('tarif_jumlah_slot');
        });
    }
};
