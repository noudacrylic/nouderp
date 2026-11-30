<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Google Autocomplete (30 Nov 2026): kata yang muncul sebagai saran saat orang mengetik di Google
 * = bukti nyata sering dicari. Kata yang terlihat di saran ditandai waktunya; kata baru dari saran
 * masuk dengan sumber 'auto'. Juga catatan kapan autocomplete terakhir dijalankan per jenis.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seo_kata_kunci', function (Blueprint $t) {
            $t->timestamp('autocomplete_at')->nullable()->after('gsc_sampai');
        });
        Schema::table('seo_jenis', function (Blueprint $t) {
            $t->timestamp('autocomplete_at')->nullable()->after('riset_biaya_rp');
            $t->string('autocomplete_ringkasan', 255)->nullable()->after('autocomplete_at');
        });
    }

    public function down(): void
    {
        Schema::table('seo_kata_kunci', fn (Blueprint $t) => $t->dropColumn('autocomplete_at'));
        Schema::table('seo_jenis', fn (Blueprint $t) => $t->dropColumn(['autocomplete_at', 'autocomplete_ringkasan']));
    }
};
