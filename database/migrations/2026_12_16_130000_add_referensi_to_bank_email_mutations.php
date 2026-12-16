<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tahap 2 pengingat mutasi: email BCA (myBCA). BCA kadang mengirim DUA email untuk
 * satu transaksi (mis. setoran pajak MPN: "Dalam Proses" lalu "Berhasil") dengan
 * nomor referensi yang sama — referensi dipakai supaya tidak tersimpan dua kali.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_email_mutations', function (Blueprint $table) {
            $table->string('referensi', 60)->nullable()->after('keterangan');
            $table->index(['bank', 'referensi']);
        });
    }

    public function down(): void
    {
        Schema::table('bank_email_mutations', function (Blueprint $table) {
            $table->dropIndex(['bank', 'referensi']);
            $table->dropColumn('referensi');
        });
    }
};
