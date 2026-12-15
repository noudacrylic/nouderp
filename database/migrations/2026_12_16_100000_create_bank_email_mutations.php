<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pengingat mutasi bank dari email (tahap 1: BRI keluar & masuk).
 *
 * Rekonsiliasi Sep–Nov 2026 menemukan selisih yang hampir semuanya berasal dari
 * transaksi yang lupa dicatat, dicatat dobel, atau salah ketik nominal — dan
 * baru ketahuan berbulan-bulan kemudian ketika transaksinya sudah lupa. Email
 * notifikasi bank dibaca tiap jam; mutasi yang 2 jam kemudian belum ada di buku
 * dikirim ke Telegram owner dengan tombol akun, sekali tekan langsung tercatat.
 *
 * bank_email_mutations: SATU email = SATU baris (message_id unik).
 * bank_email_ingatan  : akun yang dulu dipilih untuk keterangan serupa → tombol teratas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_email_mutations', function (Blueprint $table) {
            $table->id();
            $table->string('message_id')->unique();
            $table->string('bank', 10);                         // bri (bca menyusul)
            $table->string('rekening', 10)->nullable();         // 4 digit akhir dari email
            $table->foreignId('cash_account_id')->nullable();   // akun kas/bank ERP
            $table->string('arah', 6);                          // keluar | masuk
            $table->decimal('amount', 15, 2);
            $table->dateTime('waktu');                          // waktu transaksi menurut email
            $table->string('keterangan', 500)->nullable();
            $table->string('kunci', 120)->nullable();           // keterangan dinormalkan utk ingatan
            $table->string('status', 12)->default('baru');      // baru | tercatat | sudah_ada | diabaikan
            $table->string('dokumen_type', 30)->nullable();
            $table->unsignedBigInteger('dokumen_id')->nullable();
            $table->string('dokumen_number', 40)->nullable();
            $table->unsignedBigInteger('journal_line_id')->nullable(); // baris buku yang dianggap pasangannya
            $table->dateTime('dikirim_at')->nullable();         // notifikasi Telegram terkirim
            $table->json('pesan_telegram')->nullable();         // [chat_id => message_id] utk diedit
            $table->foreignId('diputus_oleh')->nullable();
            $table->dateTime('diputus_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'waktu']);
        });

        Schema::create('bank_email_ingatan', function (Blueprint $table) {
            $table->id();
            $table->string('arah', 6);
            $table->string('kunci', 120);
            $table->string('jenis', 10);                        // akun | transfer
            $table->foreignId('account_id');
            $table->unsignedInteger('jumlah')->default(1);
            $table->timestamps();

            $table->unique(['arah', 'kunci', 'jenis', 'account_id']);
        });

        Schema::table('payment_settings', function (Blueprint $table) {
            $table->boolean('mutasi_email_aktif')->default(false);
            $table->date('mutasi_mulai')->nullable();
            $table->dateTime('mutasi_cek_at')->nullable();
            $table->string('mutasi_hasil', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_email_ingatan');
        Schema::dropIfExists('bank_email_mutations');
        Schema::table('payment_settings', function (Blueprint $table) {
            $table->dropColumn(['mutasi_email_aktif', 'mutasi_mulai', 'mutasi_cek_at', 'mutasi_hasil']);
        });
    }
};
