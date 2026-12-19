<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Riwayat penjualan Shopee sejak toko berdiri — BAHAN ANALISA SAJA (prakiraan permintaan &
 * rencana produksi, owner 19 Des 2026). Sengaja terpisah dari shopee_orders (banding ERP) dan
 * dari SO/jurnal/stok: pembukuan ERP baru dimulai Juni 2026 dan tidak boleh tersentuh.
 * Data pembeli tidak disimpan.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('shopee_riwayat_penjualan', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('shop_id');
            $t->string('order_sn', 40);
            $t->dateTime('dibuat_at')->nullable();
            $t->string('status', 30)->nullable();
            $t->unsignedBigInteger('item_id');
            $t->unsignedBigInteger('model_id')->default(0);
            $t->string('sku', 100)->nullable();
            $t->string('nama', 255)->nullable();
            $t->string('nama_model', 255)->nullable();
            $t->unsignedInteger('qty')->default(0);
            $t->decimal('harga_asli', 15, 2)->nullable();
            $t->decimal('harga_diskon', 15, 2)->nullable();
            $t->unsignedBigInteger('product_id')->nullable()->index();
            $t->timestamps();

            $t->unique(['shop_id', 'order_sn', 'item_id', 'model_id'], 'shopee_riwayat_baris_unik');
            $t->index(['dibuat_at', 'status']);
            $t->index('sku');
        });

        // Jendela 15 hari yang sudah ditarik — supaya penarikan bertahun-tahun bisa dilanjutkan.
        Schema::create('shopee_riwayat_jendela', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('shop_id');
            $t->dateTime('dari');
            $t->dateTime('sampai');
            $t->unsignedInteger('pesanan')->default(0);
            $t->unsignedInteger('baris')->default(0);
            $t->dateTime('selesai_at')->nullable();
            $t->timestamps();

            $t->unique(['shop_id', 'dari']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shopee_riwayat_jendela');
        Schema::dropIfExists('shopee_riwayat_penjualan');
    }
};
