<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Follow-up penawaran oleh AI (keputusan owner 7 Des 2026): chat WhatsApp nomor utama yang
 * dilepas ke AI (sepi 3 hari) dan sudah mendapat harga dari toko tetapi tak dilanjutkan
 * pembeli, dikirimi SATU pesan pendek dari nomor utama. Lihat FollowupService.
 *
 * Pengaturannya di crm_settings provider 'followup' (is_enabled + config: mode bayangan /
 * otomatis, ke2, rem_sampai, kirim_berikut_at) — lahir NYALA dalam mode BAYANGAN: AI menilai &
 * menyusun pesan, tidak mengirim apa pun sampai owner memilih Otomatis.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_followup', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('crm_conversations')->cascadeOnDelete();
            $table->unsignedTinyInteger('ke')->default(1);           // follow-up ke-1 / ke-2
            // antre (menunggu dinilai AI) | siap (layak, menunggu giliran kirim) | bayangan |
            // terkirim | dilewati (AI: tak layak) | batal (keadaan berubah) | gagal (kirim gagal)
            $table->string('status', 12)->default('antre');
            $table->timestamp('jadwal_at')->nullable();
            $table->text('teks')->nullable();
            $table->string('alasan')->nullable();
            $table->unsignedTinyInteger('percobaan')->default(0);     // penilaian AI yang gagal
            $table->foreignId('message_id')->nullable()->constrained('crm_messages')->nullOnDelete();
            $table->timestamp('dikirim_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'jadwal_at']);
        });

        DB::table('crm_settings')->insertOrIgnore([
            'provider'   => 'followup',
            'is_enabled' => true,
            'config'     => json_encode(['mode' => 'bayangan', 'ke2' => false]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_followup');
        DB::table('crm_settings')->where('provider', 'followup')->delete();
    }
};
