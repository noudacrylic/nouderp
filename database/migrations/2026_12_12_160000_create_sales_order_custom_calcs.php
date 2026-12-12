<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hitungan Harga Custom yang disepakati, ditempel ke pesanan (owner 12 Des 2026). Kuncinya
 * pesanan + produk, BUKAN baris pesanan: baris dihapus & dibuat ulang tiap pesanan diedit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_order_custom_calcs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_order_id')->constrained('sales_orders')->cascadeOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('category_id');
            $table->string('deskripsi', 500);
            $table->string('bahan')->nullable();
            $table->decimal('qty', 15, 4);
            $table->json('isi');      // isian form apa adanya → bisa dibuka & dihitung ulang
            $table->json('ukuran');   // [{qty, input}] siap disalin ke OP
            $table->json('harga');    // {price, total, hpp_total, kanal} saat disimpan
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->index(['sales_order_id', 'product_id']);
        });

        Schema::table('production_order_custom_sizes', function (Blueprint $table) {
            $table->unsignedBigInteger('calc_id')->nullable()->after('input'); // asal: hitungan pesanan
        });
    }

    public function down(): void
    {
        Schema::table('production_order_custom_sizes', fn (Blueprint $table) => $table->dropColumn('calc_id'));
        Schema::dropIfExists('sales_order_custom_calcs');
    }
};
