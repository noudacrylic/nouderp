<?php

namespace Tests\Feature\Settings;

use App\Models\User;
use App\Modules\SDM\Models\Karyawan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 1 karyawan boleh punya akun kerja (role user) DAN akun absensi PWA (role karyawan) —
 * sama dengan index users_karyawan_id_role_unique. Kasus 30 Nov 2026: user "munif" tak bisa
 * disimpan karena Munif sudah punya akun PWA.
 */
class UserKaryawanLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_akun_kerja_boleh_ditaut_ke_karyawan_yang_punya_akun_pwa(): void
    {
        $owner = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $munif = Karyawan::create(['staf_code' => 'MNF', 'name' => 'Munif', 'is_active' => true]);
        User::factory()->create(['username' => '089630510973', 'role' => 'karyawan', 'karyawan_id' => $munif->id]);
        $kerja = User::factory()->create(['username' => 'munif', 'role' => 'user', 'karyawan_id' => $munif->id]);

        $isi = ['username' => 'munif', 'name' => 'Saiful Munif', 'email' => '', 'role' => 'user',
            'karyawan_id' => $munif->id, 'is_active' => 1, 'permissions' => ['sales.orders']];

        $this->actingAs($owner)->put(route('settings.users.update', $kerja->id), $isi)
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('Saiful Munif', $kerja->fresh()->name);

        // Akun kerja KEDUA untuk karyawan yang sama tetap ditolak.
        $this->actingAs($owner)->post(route('settings.users.store'), ['username' => 'munif2', 'password' => 'rahasia1'] + $isi)
            ->assertSessionHasErrors('karyawan_id');
    }
}
