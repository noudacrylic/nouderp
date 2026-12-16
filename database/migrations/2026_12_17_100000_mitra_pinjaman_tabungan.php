<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pinjaman iklan & tabungan modal mitra dropship (17 Des 2026, perjanjian Pasal 2A).
 *
 * Tiap barang yang terjual di toko partner menyisihkan rupiah tetap per produk (Lampiran C,
 * 20% dari untung partner pada saran harga jual). Uang itu milik partner, BUKAN omzet Noud,
 * jadi tidak masuk faktur: setorannya melunasi pinjaman iklan dulu (1151), setelah lunas
 * menjadi tabungan modal partner (2131) yang kelak menjadi setoran modal usaha partner.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('product_channel_prices', function (Blueprint $table) {
            // kanal `dropship`: rupiah yang disisihkan partner per barang (Lampiran C)
            $table->decimal('disisihkan', 15, 2)->nullable()->after('saran_jual');
        });

        Schema::table('jubelio_order_links', function (Blueprint $table) {
            // dibekukan saat faktur mitra terbit, supaya perubahan Lampiran C tak mengubah pesanan lama
            $table->decimal('mitra_disisihkan', 15, 2)->nullable()->after('mitra_nilai_jual');
        });

        Schema::table('mitra_dropship', function (Blueprint $table) {
            $table->decimal('batas_pinjaman', 15, 2)->default(2000000)->after('batas_kredit');
        });

        Schema::create('mitra_modal_mutasi', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mitra_dropship_id')->constrained('mitra_dropship')->cascadeOnDelete();
            $table->date('tanggal');
            // pencairan (+pinjaman) | cicilan (−pinjaman) | tabungan (+tabungan)
            $table->string('jenis', 12);
            $table->decimal('jumlah', 15, 2);
            $table->foreignId('mitra_setoran_id')->nullable()->constrained('mitra_setoran')->nullOnDelete();
            $table->foreignId('cash_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->unsignedBigInteger('journal_id')->nullable();
            $table->string('bukti_path')->nullable();
            $table->string('catatan', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['mitra_dropship_id', 'jenis']);
        });

        $akun = [
            ['code' => '1151', 'name' => 'Piutang Pinjaman Iklan Mitra', 'type' => 'asset', 'normal_balance' => 'debit', 'account_category' => 'receivable'],
            ['code' => '2131', 'name' => 'Titipan Tabungan Modal Mitra', 'type' => 'liability', 'normal_balance' => 'credit', 'account_category' => null],
        ];
        foreach ($akun as $a) {
            if (!DB::table('accounts')->where('code', $a['code'])->exists()) {
                DB::table('accounts')->insert($a + ['is_system' => 1, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        foreach (['1151', '2131'] as $kode) {
            $id = DB::table('accounts')->where('code', $kode)->value('id');
            if ($id && !DB::table('journal_lines')->where('account_id', $id)->exists()) {
                DB::table('accounts')->where('id', $id)->delete();
            }
        }
        Schema::dropIfExists('mitra_modal_mutasi');
        Schema::table('mitra_dropship', fn (Blueprint $t) => $t->dropColumn('batas_pinjaman'));
        Schema::table('jubelio_order_links', fn (Blueprint $t) => $t->dropColumn('mitra_disisihkan'));
        Schema::table('product_channel_prices', fn (Blueprint $t) => $t->dropColumn('disisihkan'));
    }
};
