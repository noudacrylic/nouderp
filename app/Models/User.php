<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable;

    protected $fillable = [
        'name', 'username', 'email', 'password',
        'role', 'is_active', 'karyawan_id', 'mitra_dropship_id', 'last_login_at', 'pwa_crm', 'crm_label_tampil', 'dashboard_akun_saldo',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at'     => 'datetime',
            'password'          => 'hashed',
            'is_active'         => 'boolean',
            'is_virtual'        => 'boolean',
            'pwa_crm'           => 'boolean',
            'crm_label_tampil'  => 'array',
            'dashboard_akun_saldo' => 'array',
        ];
    }

    protected ?array $cachedMenuKeys = null;

    public function karyawan()
    {
        return $this->belongsTo(\App\Modules\SDM\Models\Karyawan::class, 'karyawan_id');
    }

    /** Toko mitra dropship milik akun role 'mitra'. */
    public function mitraDropship()
    {
        return $this->belongsTo(\App\Modules\Sales\Models\MitraDropship::class, 'mitra_dropship_id');
    }

    public function menuPermissions()
    {
        return $this->hasMany(UserMenuPermission::class);
    }

    /**
     * Pengguna ERP yang punya akses ke satu menu — SATU definisi, dipakai
     * bersama oleh notifikasi (web push & notifikasi dalam ERP).
     *
     * Aturannya sengaja disalin dari EnsureMenuAccess, bukan dikarang ulang:
     * admin & super_admin berakses penuh, role `user` butuh izin eksplisit.
     * Kalau di sini tumbuh aturan kedua, suatu hari ada orang yang bisa membuka
     * layarnya tapi tidak pernah dikabari — atau sebaliknya, dan keduanya tidak
     * menimbulkan galat apa pun sampai ada yang mengeluh.
     *
     * Yang nonaktif ikut disaring: akun mati tidak perlu menerima pekerjaan.
     */
    public function scopeDenganAksesMenu($query, string $menuKey)
    {
        return $query
            ->whereNotIn('role', ['karyawan', 'mitra'])
            ->where('is_active', true)
            ->where(fn ($w) => $w
                ->whereIn('role', ['super_admin', 'admin'])
                ->orWhereHas('menuPermissions', fn ($m) => $m->where('menu_key', $menuKey)));
    }

    /**
     * Orang yang bertanggung jawab atas chat pelanggan — penerima notifikasi
     * chat masuk yang belum bertuan.
     *
     * BEDA dari denganAksesMenu('crm.inbox'), dan bedanya itu yang dulu jadi
     * lubang: akun CS chat-saja memegang flag `pwa_crm` TANPA izin menu apa pun
     * (memang tidak boleh masuk ERP), sehingga tidak pernah dikabari chat baru.
     * Gejalanya menipu — notifikasi terasa "cuma muncul kalau aplikasinya
     * dibuka", padahal yang terjadi adalah tidak pernah dikirim sama sekali,
     * dan chat baru hanya ketahuan saat CS membuka daftar sendiri.
     *
     * Syaratnya disamakan dengan canUseCrmPwa(): yang bisa MEMBUKA layar chat
     * adalah yang perlu dikabari. Dua aturan berbeda di sini berarti suatu hari
     * ada orang yang dikabari tapi tidak bisa membukanya — atau sebaliknya.
     */
    public function scopeBisaChatCrm($query)
    {
        return $query
            ->whereNotIn('role', ['karyawan', 'mitra'])
            ->where('is_active', true)
            ->where(fn ($w) => $w
                ->whereIn('role', ['super_admin', 'admin'])
                ->orWhere('pwa_crm', true)
                ->orWhereHas('menuPermissions', fn ($m) => $m->where('menu_key', 'crm.inbox')));
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === 'super_admin';
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    /**
     * Boleh masuk PWA CRM (`/cs`)?
     *
     * Dua pintu, sengaja: flag eksplisit untuk akun CS chat-saja, dan izin menu
     * `crm.inbox` supaya admin/agen yang sudah memegang Inbox desktop tidak
     * perlu dicentang ulang cuma untuk membuka layar yang sama dari HP.
     */
    public function canUseCrmPwa(): bool
    {
        if (! $this->is_active) return false;
        if (in_array($this->role, ['super_admin', 'admin'], true)) return true;

        return (bool) $this->pwa_crm || $this->hasMenuPermission('crm.inbox');
    }

    public function isStaff(): bool
    {
        return $this->role === 'user';
    }

    public function canManageUsers(): bool
    {
        return in_array($this->role, ['super_admin', 'admin'], true);
    }

    /**
     * Akun yang boleh dipilih di dropdown penugasan ERP (Task).
     *
     * Akun PWA karyawan (role 'karyawan') SENGAJA dikecualikan: aksesnya hanya /me/*,
     * mereka tidak pernah membuka halaman Task — task yang ditugaskan ke sana tidak
     * akan pernah terlihat oleh siapa pun.
     */
    public function scopeAssignable($query)
    {
        return $query->where('is_active', true)->whereNotIn('role', ['karyawan', 'mitra']);
    }

    /**
     * Aturan validasi pasangan scopeAssignable() untuk kolom penerima tugas.
     * Sengaja TIDAK ikut menyaring is_active supaya task lama yang penugasnya sudah
     * dinonaktifkan masih bisa disunting; yang dijaga di sini khusus akun PWA.
     */
    public static function assignableExistsRule(): \Illuminate\Validation\Rules\Exists
    {
        return \Illuminate\Validation\Rule::exists('users', 'id')
            ->where(fn ($q) => $q->whereNotIn('role', ['karyawan', 'mitra']));
    }

    /** Cached untuk hindari N queries per page render. */
    public function getAccessibleMenuKeys(): array
    {
        if ($this->cachedMenuKeys !== null) return $this->cachedMenuKeys;
        $this->cachedMenuKeys = $this->menuPermissions()->pluck('menu_key')->all();
        return $this->cachedMenuKeys;
    }

    public function hasMenuPermission(string $key): bool
    {
        return in_array($key, $this->getAccessibleMenuKeys(), true);
    }

    public function clearMenuCache(): void
    {
        $this->cachedMenuKeys = null;
    }
}
