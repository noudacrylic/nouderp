<?php

namespace Tests\Feature\CRM;

use App\Models\User;
use App\Modules\Assistant\Services\ClaudeClient;
use App\Modules\Assistant\Services\FakeClaudeClient;
use App\Modules\CRM\ChatManager;
use App\Modules\CRM\Models\CrmConversation;
use App\Modules\CRM\Models\CrmMessage;
use App\Modules\Shipping\Contracts\ShippingProvider;
use App\Modules\Shipping\ShippingManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/**
 * "Isi dari alamat" tab Ongkir (owner 9 Des 2026): AI memecah alamat, sistem memilih
 * wilayah kurir dari hasil pencarian penyedia — bukan id karangan AI.
 */
class WilayahDariAlamatTest extends TestCase
{
    use RefreshDatabase;

    private FakeClaudeClient $claude;

    /** @var array<int, string> kata yang dicari ke penyedia */
    private array $dicari = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['crm.dry_run' => true]);
        app(ChatManager::class)->fake()->reset();

        $this->claude = new FakeClaudeClient();
        $this->app->instance(ClaudeClient::class, $this->claude);

        $area = fn ($id, $kel, $kec, $kota, $pos) => [
            'id' => $id, 'name' => "{$kel}, {$kec}, {$kota}, DKI JAKARTA. {$pos}", 'postal_code' => $pos,
            'province' => 'DKI JAKARTA', 'city' => $kota, 'district' => $kec, 'subdistrict' => $kel,
        ];
        $wilayah = [
            'Sunter Agung' => [
                $area('9999', 'Sunter Agung', 'Bukan Ini', 'KOTA LAIN', '11111'),
                $area('3172021006', 'Sunter Agung', 'Tanjung Priok', 'KOTA ADM. JAKARTA UTARA', '14350'),
            ],
        ];

        $penyedia = Mockery::mock(ShippingProvider::class);
        $penyedia->shouldReceive('searchAreas')->andReturnUsing(function ($q) use ($wilayah) {
            $this->dicari[] = $q;

            return ['success' => true, 'areas' => $wilayah[$q] ?? [], 'error' => null];
        });
        $manager = Mockery::mock(ShippingManager::class);
        $manager->shouldReceive('provider')->andReturn($penyedia);
        $manager->shouldReceive('defaultProviderKey')->andReturn('jubelio_shipment');
        $this->app->instance(ShippingManager::class, $manager);
    }

    private function jawabAi(array $json): void
    {
        $this->claude->antrekan(FakeClaudeClient::teks(json_encode($json)));
    }

    private function chat(): CrmConversation
    {
        return CrmConversation::findOrCreateFor('628112233445');
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
    }

    public function test_alamat_singkatan_terpasang_ke_wilayah_yang_paling_cocok(): void
    {
        $this->jawabAi([
            'ditemukan' => true, 'alamat' => 'Jl. Sunter Muara Baru, Kec. Tj. Priok, Jkt Utara',
            'kelurahan' => 'Sunter Agung', 'kecamatan' => 'Tanjung Priok', 'kota' => 'Jakarta Utara',
            'provinsi' => 'DKI Jakarta', 'kode_pos' => null,
        ]);

        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.wilayah-dari-alamat', $this->chat()), [
                'alamat' => 'Jl. Sunter Muara Baru, Kec. Tj. Priok, Jkt Utara', 'provider' => 'jubelio_shipment',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('area.id', '3172021006')
            ->assertJsonPath('area.district', 'Tanjung Priok')
            ->assertJsonPath('yakin', true);

        $this->assertStringContainsString('Tj. Priok', $this->claude->diterima[0]['messages'][0]['content']);
    }

    public function test_alamat_kosong_dibaca_dari_chat(): void
    {
        $chat = $this->chat();
        CrmMessage::create([
            'conversation_id' => $chat->id, 'direction' => CrmMessage::MASUK, 'type' => 'text',
            'content' => 'kirim ke Jl. Sunter Muara Baru Blok A, Sunter Agung, Tj Priok ya', 'sent_at' => now(),
        ]);
        $this->jawabAi(['ditemukan' => true, 'alamat' => 'Jl. Sunter Muara Baru Blok A, Sunter Agung, Tj Priok',
            'kelurahan' => 'Sunter Agung', 'kecamatan' => 'Tanjung Priok', 'kota' => 'Jakarta Utara', 'kode_pos' => '14350']);

        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.wilayah-dari-alamat', $chat), ['alamat' => null])
            ->assertJsonPath('ok', true)
            ->assertJsonPath('area.id', '3172021006')
            ->assertJsonPath('alamat', 'Jl. Sunter Muara Baru Blok A, Sunter Agung, Tj Priok');

        $this->assertStringContainsString('Pembeli: kirim ke Jl. Sunter', $this->claude->diterima[0]['messages'][0]['content']);
    }

    public function test_wilayah_tak_ditemukan_tidak_mengarang(): void
    {
        $this->jawabAi(['ditemukan' => true, 'alamat' => 'Jl. Antah', 'kelurahan' => 'Antah', 'kecamatan' => 'Berantah', 'kota' => 'Entah']);

        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.wilayah-dari-alamat', $this->chat()), ['alamat' => 'Jl. Antah'])
            ->assertJsonPath('ok', false)
            ->assertJsonMissingPath('area');

        $this->jawabAi(['ditemukan' => false]);
        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.wilayah-dari-alamat', $this->chat()), ['alamat' => 'oke kak'])
            ->assertJsonPath('ok', false);
    }
}
