<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mitra Dropship (7 Des 2026) — toko marketplace milik partner yang pesanannya diproduksi &
 * dikirim Noud. Toko partner tersambung ke akun Jubelio yang sama dan dipetakan ke satu
 * customer (JubelioChannelMap); pesanannya dicatat sebagai PENJUALAN NOUD KE PARTNER:
 *  - mitra_dropship: customer partner + aturan tagihan (batas kredit, hari setor);
 *  - mitra_harga: harga beli partner per produk, bertanggal berlaku (riwayat tak ditimpa).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('mitra_dropship', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->unique()->constrained('customers');
            $table->string('nama_toko', 100);
            // 0 = tanpa batas. Dipakai menahan pesanan baru (tahap 3); kini hanya ditampilkan.
            $table->decimal('batas_kredit', 15, 2)->default(0);
            // 1 = Senin … 7 = Minggu (ISO), hari partner menyetor tagihan pekan sebelumnya.
            $table->unsignedTinyInteger('hari_setor')->default(1);
            $table->text('catatan')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('mitra_harga', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mitra_dropship_id')->constrained('mitra_dropship')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products');
            $table->decimal('harga', 15, 2);
            $table->date('berlaku_mulai');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['mitra_dropship_id', 'product_id', 'berlaku_mulai'], 'mitra_harga_unik');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mitra_harga');
        Schema::dropIfExists('mitra_dropship');
    }
};
