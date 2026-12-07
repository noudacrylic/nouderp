<?php

namespace Tests\Feature\CRM;

use App\Core\Inventory\Product;
use App\Core\Inventory\Warehouse;
use App\Models\CrmSetting;
use App\Models\Customer;
use App\Modules\CRM\Models\CrmConversation;
use App\Modules\CRM\Models\CrmMessage;
use App\Modules\CRM\Models\CrmSapaDesain;
use App\Modules\CRM\Services\SapaDesainService;
use App\Modules\Marketplace\Jubelio\Models\JubelioOrderLink;
use App\Modules\Marketplace\Shopee\Services\ShopeeSapaPembeliService;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Models\SalesOrderItem;
use App\Modules\Tasks\Models\Task;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Sapaan request nama instansi (keputusan owner 7 Des 2026): pesanan Shopee KS/BC tanpa catatan
 * & tanpa chat pembeli disapa otomatis; tanpa balasan sampai jam 12.00 → stiker standar.
 */
class SapaDesainTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;
    /** @var array<int, string> teks sapaan yang "terkirim" lewat API Shopee */
    private array $terkirim = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('next monday')->setTime(8, 0));
        $s = CrmSetting::for('sapa_desain');
        $s->is_enabled = true;
        $s->config = ['mulai' => now()->subDay()->toDateTimeString()];
        $s->save();

        $this->partialMock(ShopeeSapaPembeliService::class, function ($m) {
            $m->shouldReceive('sapa')->andReturnUsing(function (string $sn, string $teks) {
                $this->terkirim[] = $teks;

                return ['conversation_id' => null, 'terkirim' => true, 'error' => null];
            });
        });
    }

    private function so(string|array $sku = 'KS-K1-M3', array $ubah = [], ?Carbon $batasKirim = null, string $kanal = 'SP'): SalesOrder
    {
        $this->n++;
        $so = SalesOrder::create(array_merge(['order_number' => 'SO-SD-' . $this->n,
            'customer_id' => Customer::create(['code' => 'C' . $this->n, 'name' => 'Shopee', 'is_active' => true])->id,
            'warehouse_id' => Warehouse::firstOrCreate(['name' => 'Utama'], ['is_sellable' => true, 'is_active' => true])->id,
            'order_date' => now()->toDateString(), 'status' => 'confirmed', 'subtotal' => 0, 'grand_total' => 0,
            'customer_po_number' => "$kanal-SN{$this->n}"], $ubah));
        foreach ((array) $sku as $s) {
            $p = Product::firstOrCreate(['sku' => $s], ['name' => $s, 'sale_type' => 'ready', 'base_unit' => 'pcs',
                'base_price' => 0, 'is_active' => true, 'is_sellable' => true]);
            SalesOrderItem::create(['sales_order_id' => $so->id, 'product_id' => $p->id, 'description' => $s,
                'qty' => 1, 'unit_price' => 0, 'net_unit_price' => 0, 'line_subtotal' => 0, 'line_discount' => 0, 'line_total' => 0]);
        }
        $link = JubelioOrderLink::create(['jubelio_salesorder_id' => 500 + $this->n, 'sales_order_id' => $so->id]);
        DB::table('jubelio_order_links')->where('id', $link->id)->update(['mp_due_date' => $batasKirim ?? now()->addDays(3)]);
        DB::table('shopee_orders')->insert(['env' => 'live', 'shop_id' => 55, 'order_sn' => "SN{$this->n}", 'buyer_user_id' => 7000 + $this->n,
            'status' => 'READY_TO_SHIP', 'dibuat_shopee_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return $so;
    }

    private function kartu(SalesOrder $so): Task
    {
        return Task::create(['title' => "Desain {$so->order_number} — KS-K1-M3", 'description' => 'Barang: 1× KS-K1-M3',
            'status' => 'open', 'skill' => 'desain', 'peran' => 'desain', 'creator_user_id' => \App\Models\User::factory()->create()->id, 'kunci_sumber' => "desain:so:{$so->id}",
            'taskable_type' => SalesOrder::class, 'taskable_id' => $so->id, 'source' => 'skill', 'meta' => ['order_number' => $so->order_number]]);
    }

    private function chatPembeli(SalesOrder $so): CrmConversation
    {
        $pembeli = 7000 + (int) substr($so->customer_po_number, 5);
        $c = CrmConversation::findOrCreateFor((string) $pembeli, CrmConversation::KANAL_SHOPEE, '55');
        DB::table('shopee_chats')->insert(['env' => 'live', 'shop_id' => 55, 'conversation_id' => $c->id, 'to_id' => $pembeli,
            'crm_conversation_id' => $c->id, 'last_message_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return $c;
    }

    private function jalan(): array
    {
        return app(SapaDesainService::class)->jalankan();
    }

    public function test_ks_tanpa_catatan_dan_chat_disapa_batas_jam_12_hari_ini(): void
    {
        $so = $this->so();
        $t = $this->kartu($so);

        $this->assertSame(1, $this->jalan()['disapa']);

        $s = CrmSapaDesain::firstOrFail();
        $this->assertSame(CrmSapaDesain::DISAPA, $s->status);
        $this->assertSame(now()->setTime(12, 0)->format('Y-m-d H:i'), $s->batas_at->format('Y-m-d H:i'));
        $this->assertCount(1, $this->terkirim);
        $this->assertStringContainsString('Kotak Saran', $this->terkirim[0]);
        $this->assertStringContainsString('jam 12.00 hari ini', $this->terkirim[0]);
        $this->assertStringContainsString('stiker standar tanpa nama instansi', $this->terkirim[0]);
        $this->assertSame(1, DB::table('task_histories')->where('task_id', $t->id)->where('summary', 'like', 'Disapa otomatis%')->count());

        $this->jalan();
        $this->assertCount(1, $this->terkirim, 'Tidak disapa dua kali.');
    }

    public function test_lewat_batas_tanpa_balasan_kartu_jadi_stiker_standar(): void
    {
        $so = $this->so();
        $t = $this->kartu($so);
        $this->jalan();

        $this->travelTo(now()->setTime(11, 55));
        $this->jalan();
        $this->assertNull($t->fresh()->meta['tahap'] ?? null, 'Belum lewat batas.');

        $this->travelTo(now()->setTime(12, 0));
        $this->assertSame(1, $this->jalan()['standar']);

        $t->refresh();
        $this->assertSame('cetak', $t->meta['tahap']);
        $this->assertTrue($t->meta['stiker_standar']);
        $this->assertStringStartsWith('Stiker standar — ', $t->title);
        $this->assertStringContainsString('STIKER STANDAR', $t->description);
        $this->assertSame(CrmSapaDesain::STANDAR, CrmSapaDesain::firstOrFail()->status);
    }

    /** Box Charger preorder (keputusan owner 8 Des 2026): sapaan awal tanpa tenggat, tenggat saat barang siap. */
    public function test_bc_dua_pesan_tenggat_setelah_barang_siap(): void
    {
        $so = $this->so('BC-2x1', [], now()->addDays(6));
        $t = $this->kartu($so);
        $c = $this->chatPembeli($so);
        $this->jalan();

        $s = CrmSapaDesain::firstOrFail();
        $this->assertSame(CrmSapaDesain::TUNGGU_STOK, $s->status);
        $this->assertNull($s->batas_at);
        $this->assertStringContainsString('Box Charger', $this->terkirim[0] ?? $s->teks);
        $this->assertStringNotContainsString('jam 12', $s->teks, 'Sapaan pertama tanpa tenggat.');

        // Hari berikutnya, barang belum ada → tak ada sapaan kedua, kartu tak berubah.
        $this->travelTo(now()->addDay()->setTime(13, 0));
        $this->jalan();
        $this->assertSame(CrmSapaDesain::TUNGGU_STOK, $s->fresh()->status);
        $this->assertSame(1, CrmMessage::where('conversation_id', $c->id)->count(), 'Hanya sapaan pertama (chat lama).');

        // Barang selesai diproduksi → sapaan kedua dengan tenggat 12.00 hari kerja berikutnya.
        DB::table('product_stocks')->insert(['product_id' => $so->items->first()->product_id, 'warehouse_id' => $so->warehouse_id,
            'qty_on_hand' => 5, 'created_at' => now(), 'updated_at' => now()]);
        $this->travelTo(now()->setTime(9, 0)->addDay());
        $this->jalan();

        $s->refresh();
        $this->assertSame(CrmSapaDesain::DISAPA, $s->status);
        $this->assertSame(now()->addDay()->setTime(12, 0)->format('Y-m-d H:i'), $s->batas_at->format('Y-m-d H:i'));
        $kedua = CrmMessage::where('conversation_id', $c->id)->latest('id')->firstOrFail();
        $this->assertStringContainsString('besok jam 12.00', $kedua->content);
        $this->assertNull($t->fresh()->meta['tahap'] ?? null);

        $this->travelTo($s->batas_at);
        $this->assertSame(1, $this->jalan()['standar']);
        $this->assertSame('cetak', $t->fresh()->meta['tahap']);
    }

    public function test_bc_dibalas_sebelum_barang_siap_berhenti(): void
    {
        $so = $this->so(['KS-K1-M3', 'BC-2x1']);
        $c = $this->chatPembeli($so);
        $this->jalan();
        $this->assertSame(CrmSapaDesain::TUNGGU_STOK, CrmSapaDesain::firstOrFail()->status, 'Campur KS+BC ikut alur BC.');
        $this->travel(2)->hours();
        CrmMessage::create(['conversation_id' => $c->id, 'direction' => CrmMessage::MASUK, 'message_type' => 'text',
            'content' => 'polos saja kak', 'sent_at' => now()]);

        $this->jalan();

        $this->assertSame(CrmSapaDesain::DIBALAS, CrmSapaDesain::firstOrFail()->status);
    }

    public function test_pembeli_membalas_otomasi_berhenti(): void
    {
        $so = $this->so();
        $t = $this->kartu($so);
        $this->jalan();
        $c = $this->chatPembeli($so);
        $this->travel(30)->minutes();
        CrmMessage::create(['conversation_id' => $c->id, 'direction' => CrmMessage::MASUK, 'message_type' => 'text',
            'content' => 'SMPN 1 Sleman kak', 'sent_at' => now()]);

        $this->assertSame(1, $this->jalan()['dibalas']);
        $this->travelTo(now()->setTime(13, 0));
        $this->jalan();

        $this->assertSame(CrmSapaDesain::DIBALAS, CrmSapaDesain::firstOrFail()->status);
        $this->assertSame($c->id, CrmSapaDesain::firstOrFail()->conversation_id);
        $this->assertNull($t->fresh()->meta['tahap'] ?? null);
    }

    public function test_ada_catatan_atau_produk_desain_lain_atau_bukan_shopee_tidak_disapa(): void
    {
        $this->so('KS-K1-M3', ['notes' => 'tambah bubble wrap']);
        $this->so(['KS-K1-M3', 'NM-A4-M1-TXT']);
        $this->so('KS-K1-M3', [], null, 'TP');
        $this->so('NM-A4-M1-TXT');

        $this->jalan();

        $this->assertSame([], $this->terkirim);
        $this->assertSame(2, CrmSapaDesain::where('status', CrmSapaDesain::DILEWATI)->count(), 'Catatan & NM tercatat dilewati; TP & NM saja tak pernah calon.');
    }

    public function test_pembeli_sudah_chat_sebelum_order_tidak_disapa(): void
    {
        $so = $this->so();
        $c = $this->chatPembeli($so);
        CrmMessage::create(['conversation_id' => $c->id, 'direction' => CrmMessage::MASUK, 'message_type' => 'text',
            'content' => 'kak bisa tulis nama sekolah?', 'sent_at' => now()->subDays(2)]);

        $this->jalan();

        $this->assertSame([], $this->terkirim);
        $this->assertSame(CrmSapaDesain::DILEWATI, CrmSapaDesain::firstOrFail()->status);
    }

    public function test_batas_hari_kerja_berikutnya_dan_batas_kirim_lebih_awal(): void
    {
        $svc = app(SapaDesainService::class);
        $senin = now()->startOfDay();

        $this->assertSame($senin->copy()->setTime(12, 0)->toDateTimeString(), $svc->batas($senin->copy()->setTime(9, 59), null)->toDateTimeString());
        $this->assertSame($senin->copy()->setTime(14, 0)->toDateTimeString(), $svc->batas($senin->copy()->setTime(10, 0), null)->toDateTimeString(), '10.00–12.00 → 14.00.');
        $this->assertSame($senin->copy()->setTime(14, 0)->toDateTimeString(), $svc->batas($senin->copy()->setTime(11, 59), null)->toDateTimeString());
        $this->assertSame($senin->copy()->addDay()->setTime(12, 0)->toDateTimeString(), $svc->batas($senin->copy()->setTime(12, 0), null)->toDateTimeString(), 'Sesudah 12.00 → besok 12.00.');
        $this->assertSame($senin->copy()->addDays(7)->setTime(12, 0)->toDateTimeString(),
            $svc->batas($senin->copy()->addDays(5)->setTime(13, 0), null)->toDateTimeString(), 'Sabtu siang → Senin, Minggu libur.');
        $this->assertSame($senin->copy()->addDays(7)->setTime(12, 0)->toDateTimeString(),
            $svc->batas($senin->copy()->addDays(6)->setTime(9, 0), null)->toDateTimeString(), 'Minggu pagi → Senin.');
        $this->assertSame($senin->copy()->addDay()->setTime(8, 0)->toDateTimeString(),
            $svc->batas($senin->copy()->setTime(14, 0), $senin->copy()->addDay()->setTime(10, 0))->toDateTimeString(), 'Batas kirim maju → 2 jam sebelumnya.');

        $so = $this->so('KS-K1-M3', [], now()->addDay()->setTime(23, 59));
        $this->travelTo(now()->setTime(16, 0));
        $this->jalan();
        $this->assertStringContainsString('besok jam 12.00', $this->terkirim[0]);
    }

    public function test_nonaktif_dan_pesanan_sebelum_fitur_tidak_disapa(): void
    {
        $lama = $this->so();
        DB::table('sales_orders')->where('id', $lama->id)->update(['created_at' => now()->subDays(2)]);
        $s = CrmSetting::for('sapa_desain');
        $s->config = ['mulai' => now()->subHour()->toDateTimeString()];
        $s->save();
        $this->jalan();
        $this->assertSame([], $this->terkirim);

        $this->so();
        $s->is_enabled = false;
        $s->save();
        $this->jalan();
        $this->assertSame([], $this->terkirim);
    }

    public function test_pesanan_void_sebelum_batas_dibatalkan(): void
    {
        $so = $this->so();
        $t = $this->kartu($so);
        $this->jalan();
        $so->update(['status' => 'void']);
        $this->travelTo(now()->setTime(12, 30));

        $this->jalan();

        $this->assertSame(CrmSapaDesain::BATAL, CrmSapaDesain::firstOrFail()->status);
        $this->assertNull($t->fresh()->meta['tahap'] ?? null);
    }
}
