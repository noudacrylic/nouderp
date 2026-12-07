<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Chat sepi 3 hari tanpa pesanan berjalan dilepas ke AI (keputusan owner 7 Des 2026).
 *
 *  - pemilik_terakhir_user_id: admin yang memegang chat sebelum dilepas — tujuan
 *    lemparan `admin_terakhir` bila pelanggan melanjutkan pembahasan lama;
 *  - dilepas_ke_ai_at: kapan dilepas; gugur begitu chat dipegang manusia lagi.
 *
 * Sekaligus: chat distributor tidak pernah di-Close lagi (keputusan owner 7 Des 2026),
 * yang terlanjur Close dibuka kembali; dan crm_saran_ai.lempar_ke diperlebar untuk nilai
 * baru `admin_terakhir` (14 huruf, kolomnya 10).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_conversations', function (Blueprint $table) {
            $table->foreignId('pemilik_terakhir_user_id')->nullable()->after('owner_user_id')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('dilepas_ke_ai_at')->nullable()->after('pemilik_terakhir_user_id');
        });

        Schema::table('crm_saran_ai', function (Blueprint $table) {
            $table->string('lempar_ke', 20)->nullable()->change();
        });

        DB::table('crm_conversations')
            ->where('is_distributor', true)
            ->where('status', '!=', 'aktif')
            ->update(['status' => 'aktif', 'closed_at' => null]);
    }

    public function down(): void
    {
        Schema::table('crm_conversations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pemilik_terakhir_user_id');
            $table->dropColumn('dilepas_ke_ai_at');
        });
        // lempar_ke sengaja tidak dipersempit lagi: nilai `admin_terakhir` yang sudah ada akan terpotong.
    }
};
