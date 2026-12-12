<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ukuran produk custom bebas (CS1–CS6) di sebuah OP, supaya target waktu rakitnya bisa dihitung
 * dari rumus Harga Custom. `target_waktu_aktif` = kategori yang rumus waktunya sudah dipercaya,
 * targetnya tampil di kartu Assembling (awal: Box Charger & Nama Meja, owner 12 Des 2026).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('production_order_custom_sizes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_order_id')->constrained('production_orders')->cascadeOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('category_id')->nullable(); // null = belum ada rumusnya
            $table->string('label', 100)->nullable();              // nama produk bila tanpa rumus
            $table->decimal('qty', 15, 4);
            $table->json('input')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::table('custom_price_categories', function (Blueprint $table) {
            $table->boolean('target_waktu_aktif')->default(false)->after('assembly_factor_manual');
        });
        DB::table('custom_price_categories')->whereIn('code', ['box_charger', 'nama_meja'])
            ->update(['target_waktu_aktif' => true]);
    }

    public function down(): void
    {
        Schema::table('custom_price_categories', fn (Blueprint $table) => $table->dropColumn('target_waktu_aktif'));
        Schema::dropIfExists('production_order_custom_sizes');
    }
};
