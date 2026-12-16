<?php

namespace App\Modules\Sales\Models;

use App\Models\Customer;
use Illuminate\Database\Eloquent\Model;

/**
 * Mitra dropship: partner yang menjual produk Noud di tokonya sendiri. Pesanan tokonya masuk
 * lewat Jubelio ke customer ini, dihargai dengan harga beli (MitraHarga), dan baru difakturkan
 * saat pesanan selesai. Lihat MitraDropshipService.
 */
class MitraDropship extends Model
{
    protected $table = 'mitra_dropship';

    protected $fillable = ['customer_id', 'nama_toko', 'batas_kredit', 'batas_pinjaman', 'hari_setor', 'estimasi_fee_persen', 'estimasi_fee_tetap', 'info_setor', 'catatan', 'is_active'];

    protected $casts = [
        'batas_kredit' => 'decimal:2',
        'batas_pinjaman' => 'decimal:2',
        'hari_setor'   => 'integer',
        'estimasi_fee_persen' => 'decimal:2',
        'estimasi_fee_tetap' => 'decimal:2',
        'is_active'    => 'boolean',
    ];

    public const HARI = [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    /** Akun login partner (role 'mitra') untuk Aplikasi Mitra. */
    public function users()
    {
        return $this->hasMany(\App\Models\User::class, 'mitra_dropship_id');
    }

    public function harga()
    {
        return $this->hasMany(MitraHarga::class);
    }

    public function modalMutasi()
    {
        return $this->hasMany(MitraModalMutasi::class);
    }
}
