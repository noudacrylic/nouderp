<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Skor 0–100 & peran kata kunci per jenis (30 Nov 2026): Utama (judul halaman/listing, nama
 * berkas foto) dan Pendukung (deskripsi, alt, caption, tag). Dihitung SkorKataKunciService;
 * peran yang dipilih orang dikunci (peran_manual).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seo_kata_kunci', function (Blueprint $t) {
            $t->unsignedTinyInteger('skor')->nullable()->after('perkiraan');
            $t->string('peran', 10)->nullable()->after('skor');          // utama | pendukung
            $t->boolean('peran_manual')->default(false)->after('peran');
            $t->index(['seo_jenis_id', 'peran']);
        });
    }

    public function down(): void
    {
        Schema::table('seo_kata_kunci', function (Blueprint $t) {
            $t->dropIndex(['seo_jenis_id', 'peran']);
            $t->dropColumn(['skor', 'peran', 'peran_manual']);
        });
    }
};
