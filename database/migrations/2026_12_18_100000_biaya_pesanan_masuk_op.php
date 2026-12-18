<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Biaya pesanan (1204) yang dipakai sebagai bahan produksi bisa dimasukkan ke OP milik
 * pesanannya: Dr WIP / Cr 1204, lalu ikut HPP hasil OP. Kolom ini menandai OP tujuannya;
 * jurnal pemindahannya disimpan di cost_recognition_journal_id (jadi faktur tidak
 * mengakuinya lagi). Lihat SalesOrderCostService::moveToProductionOrder().
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('cash_disbursement_lines', 'production_order_id')) {
            Schema::table('cash_disbursement_lines', function (Blueprint $table) {
                $table->foreignId('production_order_id')->nullable()->after('cost_recognition_journal_id')
                    ->constrained('production_orders')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('cash_disbursement_lines', 'production_order_id')) {
            Schema::table('cash_disbursement_lines', function (Blueprint $table) {
                $table->dropConstrainedForeignId('production_order_id');
            });
        }
    }
};
