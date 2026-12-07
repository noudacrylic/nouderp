<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sapaan request tulisan/nama instansi (keputusan owner 7 Des 2026): pesanan Shopee Kotak Saran
 * / Box Charger tanpa catatan & tanpa chat pembeli disapa otomatis; tak ada balasan sampai jam
 * 12.00 → stiker standar tanpa nama instansi. Lihat SapaDesainService.
 *
 * Saklarnya crm_settings provider 'sapa_desain' — lahir NYALA; config.mulai = saat migrasi,
 * supaya pesanan yang lebih tua tidak ikut disapa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_sapa_desain', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_order_id')->unique()->constrained('sales_orders')->cascadeOnDelete();
            $table->foreignId('conversation_id')->nullable()->constrained('crm_conversations')->nullOnDelete();
            // disapa (menunggu balasan) | dibalas | standar (lewat batas, stiker standar) |
            // dilewati (tak memenuhi syarat) | batal (pesanan berubah) | gagal (sapaan tak terkirim)
            $table->string('status', 12);
            $table->string('alasan')->nullable();
            $table->text('teks')->nullable();
            $table->timestamp('disapa_at')->nullable();
            $table->timestamp('batas_at')->nullable();
            $table->timestamp('selesai_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'batas_at']);
        });

        DB::table('crm_settings')->insertOrIgnore([
            'provider'   => 'sapa_desain',
            'is_enabled' => true,
            'config'     => json_encode(['mulai' => now()->toDateTimeString()]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_sapa_desain');
        DB::table('crm_settings')->where('provider', 'sapa_desain')->delete();
    }
};
