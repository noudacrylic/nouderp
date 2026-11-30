<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Meja Packing (29 Nov 2026): tiap paket di-scan sebelum dipacking → meja, petugas, pesanan,
 * jam mulai & selesai. Dasar penilaian Packing dan pemotong klip Video Packing (per meja = per kamera).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('packing_catatan', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sales_order_id')->nullable()->index();
            $table->unsignedBigInteger('sales_delivery_id')->nullable();
            $table->string('kode', 100);                 // teks hasil scan apa adanya
            $table->string('resi', 100)->nullable();     // nomor resi bila kode = resi
            $table->unsignedTinyInteger('meja');
            $table->unsignedBigInteger('karyawan_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();   // akun perangkat yang dipakai
            $table->string('status', 10)->default('berjalan');   // berjalan | selesai | batal
            $table->timestamp('mulai_at')->nullable();
            $table->timestamp('selesai_at')->nullable();
            $table->string('cara_selesai', 12)->nullable();      // tombol | scan_berikut
            $table->boolean('ulang')->default(false);            // packing ulang pesanan yang sudah pernah dipacking
            $table->timestamps();

            $table->index(['meja', 'status']);
            $table->index(['karyawan_id', 'mulai_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('packing_catatan');
    }
};
