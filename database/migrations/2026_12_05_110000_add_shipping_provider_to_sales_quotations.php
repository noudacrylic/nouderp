<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Penawaran ikut menyimpan agregator ongkir (mis. jubelio_shipment) seperti SO/Faktur.
 * Tanpa kolom ini tarif Jubelio yang dipilih di Penawaran hilang tandanya saat
 * dijadikan SO, sehingga surat jalan tak bisa dibooking (kasus SO/2026/11/00036).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('sales_quotations', function (Blueprint $table) {
            $table->string('shipping_provider', 30)->nullable()->after('shipping_service_name');
        });
    }

    public function down(): void
    {
        Schema::table('sales_quotations', function (Blueprint $table) {
            $table->dropColumn('shipping_provider');
        });
    }
};
