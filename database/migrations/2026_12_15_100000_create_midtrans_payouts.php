<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pencairan Midtrans dicatat otomatis dari email "Payout Request".
 *
 * Midtrans mencairkan saldo ke rekening bank hampir tiap pagi, tetapi tidak ada
 * webhook untuk itu — satu-satunya tanda yang bisa dibaca mesin adalah email ke
 * pemilik akun. Sep–Nov 2026 pencairan ini tidak tercatat sama sekali (71 transfer,
 * Rp115,8 jt, dibetulkan manual 15 Des), sehingga Saldo Midtrans membengkak dan
 * Bank BCA kurang.
 *
 * midtrans_payouts = buku catatan per email: SATU email (message_id) = SATU baris,
 * dan SATU nomor payout = paling banyak satu transfer. Email yang terbaca ulang tiap
 * jam tidak pernah menggandakan transfer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('midtrans_settings', function (Blueprint $table) {
            $table->boolean('payout_email_aktif')->default(false);
            $table->string('payout_gmail')->nullable();
            $table->text('payout_sandi')->nullable();              // sandi aplikasi Google, terenkripsi (cast)
            $table->foreignId('payout_bank_account_id')->nullable(); // akun bank tujuan pencairan
            $table->date('payout_mulai')->nullable();              // email sebelum tanggal ini tidak dicatat
            $table->dateTime('payout_cek_at')->nullable();
            $table->string('payout_hasil', 500)->nullable();
        });

        Schema::create('midtrans_payouts', function (Blueprint $table) {
            $table->id();
            $table->string('message_id')->unique();
            $table->string('payout_id', 40)->nullable()->unique();
            $table->date('tanggal')->nullable();
            $table->dateTime('email_at')->nullable();
            $table->decimal('gross_amount', 15, 2)->nullable();
            $table->decimal('mdr', 15, 2)->nullable();
            $table->decimal('net_amount', 15, 2)->nullable();
            $table->string('rekening_tujuan', 40)->nullable();
            $table->foreignId('bank_transfer_id')->nullable();
            $table->string('status', 20);                          // dicatat | sudah_ada | gagal
            $table->text('catatan')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('midtrans_payouts');
        Schema::table('midtrans_settings', function (Blueprint $table) {
            $table->dropColumn(['payout_email_aktif', 'payout_gmail', 'payout_sandi', 'payout_bank_account_id',
                'payout_mulai', 'payout_cek_at', 'payout_hasil']);
        });
    }
};
