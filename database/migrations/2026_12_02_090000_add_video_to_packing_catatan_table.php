<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Video Packing dari HP: satu berkas per catatan, dikirim per potongan ±4 detik. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packing_catatan', function (Blueprint $t) {
            $t->string('video_path', 255)->nullable()->after('ulang');      // relatif terhadap packing.video_root
            $t->string('video_mime', 60)->nullable()->after('video_path');
            $t->unsignedInteger('video_potong')->default(0)->after('video_mime'); // potongan diterima
            $t->unsignedBigInteger('video_bytes')->default(0)->after('video_potong');
            $t->string('video_status', 10)->nullable()->after('video_bytes');  // merekam | lengkap | terputus
        });
    }

    public function down(): void
    {
        Schema::table('packing_catatan', function (Blueprint $t) {
            $t->dropColumn(['video_path', 'video_mime', 'video_potong', 'video_bytes', 'video_status']);
        });
    }
};
