<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mitra Dropship tahap 3 (7 Des 2026):
 *  - mitra_setoran: bukti setor yang diunggah partner dari /mitra, diverifikasi admin; saat
 *    diterima menjadi pembayaran pelanggan (CustomerPayment) yang melunasi faktur tertua dulu;
 *  - jubelio_order_links.mitra_penyelesaian: keputusan admin atas pesanan mitra yang batal /
 *    diretur setelah dikirim (ditagih ke partner, atau tanggungan Noud).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('mitra_setoran', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mitra_dropship_id')->constrained('mitra_dropship')->cascadeOnDelete();
            $table->date('tanggal');
            $table->decimal('jumlah', 15, 2);
            $table->string('bukti_path');
            $table->string('catatan_mitra', 500)->nullable();
            $table->string('status', 12)->default('menunggu'); // menunggu | diterima | ditolak
            $table->string('alasan_tolak', 500)->nullable();
            $table->foreignId('cash_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->json('payment_ids')->nullable();
            $table->foreignId('diunggah_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('diverifikasi_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('diverifikasi_at')->nullable();
            $table->timestamps();

            $table->index(['mitra_dropship_id', 'status']);
        });

        Schema::table('jubelio_order_links', function (Blueprint $table) {
            // ditagih_partner | noud_kembali | noud_hilang
            $table->string('mitra_penyelesaian', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('jubelio_order_links', fn (Blueprint $t) => $t->dropColumn('mitra_penyelesaian'));
        Schema::dropIfExists('mitra_setoran');
    }
};
