<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Chat yang sengaja DISERAHKAN manusia ke AI (keputusan owner 3 Des 2026): AI membalasnya
 * jam berapa pun — termasuk jam kerja di kanal bermode Otomatis — dan balasan manusia
 * sebelum penyerahan tidak membuat AI mundur. Kosong lagi begitu chat dipegang manusia.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_conversations', function (Blueprint $table) {
            $table->timestamp('ai_diserahkan_at')->nullable()->after('owner_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('crm_conversations', function (Blueprint $table) {
            $table->dropColumn('ai_diserahkan_at');
        });
    }
};
