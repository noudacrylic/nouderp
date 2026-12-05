<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Penilaian Packing (5 Des 2026):
 *  - packing_catatan.jenis_paket — dasar waktu standar per jenis (JenisPaketService), dicatat saat mulai.
 *  - sales_returns.penyebab — "packing" = kesalahan packing → mengurangi nilai petugas yang mem-packing.
 *  - production_settings.penilaian_packing — standar menit per jenis + tanggal mulai berlaku.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('packing_catatan', function (Blueprint $table) {
            $table->string('jenis_paket', 20)->nullable()->after('resi');
        });
        Schema::table('sales_returns', function (Blueprint $table) {
            $table->string('penyebab', 20)->nullable()->after('return_case');
            $table->string('penyebab_catatan', 255)->nullable()->after('penyebab');
        });
        Schema::table('production_settings', function (Blueprint $table) {
            $table->json('penilaian_packing')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('packing_catatan', fn (Blueprint $t) => $t->dropColumn('jenis_paket'));
        Schema::table('sales_returns', fn (Blueprint $t) => $t->dropColumn(['penyebab', 'penyebab_catatan']));
        Schema::table('production_settings', fn (Blueprint $t) => $t->dropColumn('penilaian_packing'));
    }
};
