<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Minimal beli listing Shopee (purchase_limit_info.min_purchase_limit), terbaca dari
 * get_item_base_info. Untuk produk custom: pembeli yang sepakat minimal 2 tidak bisa
 * checkout 1 (owner 10 Des 2026).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('shopee_items', function (Blueprint $t) {
            $t->unsignedSmallInteger('min_beli')->nullable()->after('berat_kg');
        });
    }

    public function down(): void
    {
        Schema::table('shopee_items', function (Blueprint $t) {
            $t->dropColumn('min_beli');
        });
    }
};
