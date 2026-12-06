<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Aplikasi Mitra (`/mitra`, 7 Des 2026):
 *  - role 'mitra' = akun partner dropship, hanya bisa membuka /mitra (tanpa pintu ERP);
 *  - users.mitra_dropship_id = toko partner milik akun itu;
 *  - jubelio_order_links.mitra_nilai_jual = harga jual barang di toko partner (dari Jubelio),
 *    karena SO mitra berisi harga beli — tanpa ini laporan omzet & untung partner tak bisa dibuat;
 *  - mitra_dropship.estimasi_fee_persen = taksiran potongan marketplace untuk estimasi untung;
 *  - mitra_dropship.info_setor = rekening tujuan / cara setor yang ditampilkan ke partner.
 */
return new class extends Migration {
    public function up(): void
    {
        DB::statement("ALTER TABLE users MODIFY role ENUM('super_admin','admin','user','karyawan','mitra') NOT NULL DEFAULT 'user'");

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('mitra_dropship_id')->nullable()->after('karyawan_id')
                ->constrained('mitra_dropship')->nullOnDelete();
        });

        Schema::table('jubelio_order_links', function (Blueprint $table) {
            $table->decimal('mitra_nilai_jual', 15, 2)->nullable();
        });

        Schema::table('mitra_dropship', function (Blueprint $table) {
            $table->decimal('estimasi_fee_persen', 5, 2)->default(14)->after('hari_setor');
            $table->text('info_setor')->nullable()->after('estimasi_fee_persen');
        });
    }

    public function down(): void
    {
        Schema::table('mitra_dropship', fn (Blueprint $t) => $t->dropColumn(['estimasi_fee_persen', 'info_setor']));
        Schema::table('jubelio_order_links', fn (Blueprint $t) => $t->dropColumn('mitra_nilai_jual'));
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('mitra_dropship_id');
        });
        DB::statement("UPDATE users SET role = 'user', is_active = 0 WHERE role = 'mitra'");
        DB::statement("ALTER TABLE users MODIFY role ENUM('super_admin','admin','user','karyawan') NOT NULL DEFAULT 'user'");
    }
};
