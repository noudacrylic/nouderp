<?php

namespace Tests\Feature\CRM;

use App\Core\Inventory\Product;
use App\Core\Inventory\Warehouse;
use App\Models\Customer;
use App\Models\User;
use App\Modules\CRM\ChatManager;
use App\Modules\CRM\Models\CrmConversation;
use App\Modules\Sales\Models\SalesOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Menyusun Sales Order langsung dari layar chat.
 *
 * Yang dijaga di sini adalah hal-hal yang membuat pesanan dari chat bisa
 * dipercaya: hasilnya WAJIB draft (bukan pesanan yang terlanjur mengikat),
 * hitungannya harus sama persis dengan SO lewat form biasa, dan chat dari
 * nomor asing — keadaan yang paling sering — harus tetap bisa jadi pesanan.
 */
class BuatSoDariChatTest extends TestCase
{
    use RefreshDatabase;

    private int $warehouseId;
    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['crm.dry_run' => true]);
        app(ChatManager::class)->fake()->reset();
        Storage::fake('local');

        $this->warehouseId = Warehouse::create([
            'name' => 'Gudang Jual', 'is_sellable' => true, 'is_active' => true,
        ])->id;

        $this->productId = Product::create([
            'sku' => 'AKR-01', 'name' => 'Meja Akrilik', 'sale_type' => 'ready',
            'base_unit' => 'pcs', 'base_price' => 100000, 'is_active' => true, 'is_sellable' => true,
        ])->id;
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
    }

    private function percakapan(): CrmConversation
    {
        $p = CrmConversation::findOrCreateFor('628998844666');

        $p->forceFill([
            'window_expires_at' => now()->addHours(5),
            'last_message_at'   => now(),
        ])->save();

        return $p;
    }

    private function muatan(array $ganti = []): array
    {
        return array_replace_recursive([
            'warehouse_id'  => $this->warehouseId,
            'customer_name' => 'Pak Budi',
            'shipping_address' => 'Jl. Melati Utara No. 3',
            'items' => [[
                'product_id'     => $this->productId,
                'qty'            => 2,
                'unit_price'     => 100000,
                'discount_type'  => 'nominal',
                'discount_value' => 0,
            ]],
        ], $ganti);
    }

    public function test_pesanan_dari_chat_lahir_sebagai_draft(): void
    {
        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.buat-so', $this->percakapan()), $this->muatan())
            ->assertOk()
            ->assertJsonPath('success', true);

        $so = SalesOrder::first();

        $this->assertSame(
            'draft',
            $so->status,
            'SO dari chat harus draft — pesanan yang lahir dari percakapan masih berubah, '
            . 'dan yang terlanjur di-post cuma bisa dibatalkan lewat void.'
        );
        $this->assertEquals(200000, $so->grand_total);
    }

    /**
     * Chat dari nomor asing (Lead) adalah keadaan NORMAL — kebanyakan pesanan
     * lahir dari situ. Pelanggan barunya dibuat dan langsung ditautkan, supaya
     * chat berikutnya dari nomor itu mendarat pada riwayat yang sama.
     */
    public function test_lead_melahirkan_pelanggan_baru_dan_chatnya_ikut_tertaut(): void
    {
        $percakapan = $this->percakapan();
        $this->assertNull($percakapan->customer_id);

        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.buat-so', $percakapan), $this->muatan())
            ->assertOk();

        $pelanggan = Customer::where('name', 'Pak Budi')->first();

        $this->assertNotNull($pelanggan);
        $this->assertSame('628998844666', $pelanggan->phone);
        $this->assertSame($pelanggan->id, $percakapan->fresh()->customer_id);
    }

    /** Tanpa nama & tanpa pelanggan terpilih, pesanan ditolak — bukan dibuat diam-diam. */
    public function test_tanpa_pelanggan_ditolak_dengan_alasan_yang_terbaca(): void
    {
        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.buat-so', $this->percakapan()), $this->muatan(['customer_name' => '']))
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error', fn ($e) => str_contains((string) $e, 'pelanggan'));

        $this->assertSame(0, SalesOrder::count());
        $this->assertSame(0, Customer::count());
    }

    /**
     * Diskon nominal per baris = potongan PER UNIT, sama seperti form SO biasa.
     *
     * Kalau di sini ia diperlakukan sebagai potongan per baris, nota yang sama
     * menghasilkan total berbeda tergantung dibuat dari chat atau dari menu
     * Sales — dan selisihnya baru ketahuan saat pelanggan protes.
     */
    public function test_diskon_nominal_dihitung_per_unit_seperti_form_biasa(): void
    {
        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.buat-so', $this->percakapan()), $this->muatan([
                'items' => [['discount_value' => 5000]],
            ]))
            ->assertOk();

        // 2 × 100.000 = 200.000, diskon 5.000/unit × 2 = 10.000.
        $this->assertEquals(190000, SalesOrder::first()->grand_total);
    }

    /** Ongkir titipan dari tab Ongkir ikut tersimpan lengkap dengan kode kurirnya. */
    public function test_ongkir_dari_tab_ongkir_terbawa_beserta_kode_kurir(): void
    {
        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.buat-so', $this->percakapan()), $this->muatan([
                'shipping_gross'          => 22000,
                'shipping_discount_type'  => 'nominal',
                'shipping_discount_value' => 5000,
                'courier_name'            => 'JNE · REG',
                'shipping_provider'       => 'jubelio_shipment',
                'shipping_courier_code'   => '12',
                'shipping_service_code'   => '34',
            ]))
            ->assertOk();

        $so = SalesOrder::first();

        $this->assertEquals(22000, $so->shipping_gross);
        $this->assertEquals(17000, $so->shipping_cost);
        // Kode provider & layanan WAJIB tersimpan: itulah yang dibaca saat resi
        // dipesan nanti. Tanpa itu booking jatuh ke provider yang salah.
        $this->assertSame('jubelio_shipment', $so->shipping_provider);
        $this->assertSame('34', $so->shipping_service_code);
        $this->assertEquals(217000, $so->grand_total);
    }

    /** Batas DP ikut tersimpan — bawaannya 50% di layar, tapi tetap bisa diubah. */
    public function test_minimal_dp_tersimpan_di_so(): void
    {
        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.buat-so', $this->percakapan()), $this->muatan([
                'min_dp_percent' => 30,
            ]))
            ->assertOk();

        $this->assertEquals(30, SalesOrder::first()->min_dp_percent);
    }

    public function test_diskon_belanja_mengurangi_total(): void
    {
        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.buat-so', $this->percakapan()), $this->muatan([
                'global_discount_type'  => 'percent',
                'global_discount_value' => 10,
            ]))
            ->assertOk();

        $this->assertEquals(180000, SalesOrder::first()->grand_total);
    }

    /* ------------------------------------------------------ draft keranjang */

    /**
     * Alamat & ongkir yang sudah dicari WAJIB selamat dari muat ulang.
     *
     * Mencari kecamatan lalu menghitung ongkir adalah pekerjaan; sebelum ini
     * semuanya cuma hidup di memori browser, jadi satu kali refresh — atau
     * sekadar membuka chat lain lalu kembali — menghapusnya diam-diam dan
     * operator mengulang dari nol.
     */
    public function test_draft_ongkir_tersimpan_dan_muncul_lagi_di_layar(): void
    {
        $percakapan = $this->percakapan();

        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.draft-pesanan', $percakapan), [
                'bagian' => 'ongkir',
                'data'   => [
                    'berat'  => 890,
                    'tujuan' => ['label' => 'Banyumanik, Semarang', 'provider' => 'jubelio_shipment'],
                ],
            ])
            ->assertOk();

        $this->assertSame(890, $percakapan->fresh()->order_draft['ongkir']['berat']);

        $this->actingAs($this->admin())
            ->get(route('crm.inbox.show', $percakapan))
            ->assertOk()
            ->assertSee('Banyumanik, Semarang');
    }

    /**
     * Dua tab menyimpan sendiri-sendiri, jadi yang datang belakangan tidak boleh
     * menghapus pekerjaan tab sebelahnya.
     */
    public function test_menyimpan_satu_bagian_tidak_menghapus_bagian_lain(): void
    {
        $percakapan = $this->percakapan();
        $admin      = $this->admin();

        $this->actingAs($admin)->postJson(route('crm.inbox.draft-pesanan', $percakapan), [
            'bagian' => 'ongkir', 'data' => ['berat' => 890],
        ])->assertOk();

        $this->actingAs($admin)->postJson(route('crm.inbox.draft-pesanan', $percakapan), [
            'bagian' => 'pesanan', 'data' => ['catatan' => 'warna hitam'],
        ])->assertOk();

        $draft = $percakapan->fresh()->order_draft;

        $this->assertSame(890, $draft['ongkir']['berat']);
        $this->assertSame('warna hitam', $draft['pesanan']['catatan']);
    }

    public function test_draft_tab_custom_tersimpan_dan_dibawa_saat_chat_dibuka_lagi(): void
    {
        $percakapan = $this->percakapan();
        $admin      = $this->admin();
        $q = 'kategori=mahar&p=40&l=30&t=6&qty=2&packing=kayu';

        $this->actingAs($admin)->postJson(route('crm.inbox.draft-pesanan', $percakapan), [
            'bagian' => 'pesanan', 'data' => ['catatan' => 'warna hitam'],
        ])->assertOk();
        $this->actingAs($admin)->postJson(route('crm.inbox.draft-pesanan', $percakapan), [
            'bagian' => 'custom', 'data' => ['q' => $q],
        ])->assertOk();

        // Digabung per bagian: draft Pesanan tetap ada.
        $draft = $percakapan->fresh()->order_draft;
        $this->assertSame($q, $draft['custom']['q']);
        $this->assertSame('warna hitam', $draft['pesanan']['catatan']);

        // Halaman chat membawa draft ke komponen tab Custom.
        $this->actingAs($admin)->get(route('crm.inbox.show', $percakapan))
            ->assertOk()->assertSee('kategori=mahar', false)->assertSee('packing=kayu', false);

        // Kosongkan → bagian custom hilang, bagian lain utuh.
        $this->actingAs($admin)->postJson(route('crm.inbox.draft-pesanan', $percakapan), [
            'bagian' => 'custom', 'data' => null,
        ])->assertOk();
        $draft = $percakapan->fresh()->order_draft;
        $this->assertArrayNotHasKey('custom', $draft);
        $this->assertSame('warna hitam', $draft['pesanan']['catatan']);
    }

    public function test_bagian_draft_yang_tidak_dikenal_ditolak(): void
    {
        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.draft-pesanan', $this->percakapan()), [
                'bagian' => 'entah', 'data' => ['x' => 1],
            ])
            ->assertStatus(422);
    }

    public function test_tab_pesanan_muncul_dengan_segmen_lengkap(): void
    {
        $this->actingAs($this->admin())
            ->get(route('crm.inbox.show', $this->percakapan()))
            ->assertOk()
            ->assertSee('Buat Pesanan')
            ->assertSee('1 · Pelanggan', false)
            ->assertSee('2 · Produk', false)
            ->assertSee('3 · Ongkir', false)
            ->assertSee('4 · Catatan Pembeli', false)
            ->assertSee('5 · Lain-lain', false)
            ->assertSee('6 · Ringkasan', false)
            ->assertSee('Buat SO Draft');
    }

    /**
     * Kesepakatan dagang ikut tersimpan.
     *
     * Keep stock & tempo bukan hiasan: keduanya melonggarkan gerbang yang
     * menahan pesanan (bayar walau stok kurang, kirim sebelum dibayar). Kalau
     * disetujui lewat chat tapi tidak ikut tersimpan, pesanannya macet di
     * Pemrosesan Pesanan tanpa alasan yang terlihat.
     */
    public function test_keep_stock_dan_tempo_tersimpan_di_so(): void
    {
        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.buat-so', $this->percakapan()), $this->muatan([
                'allow_backorder' => true,
                'is_tempo'        => true,
                'tempo_days'      => 14,
            ]))
            ->assertOk();

        $so = SalesOrder::first();

        $this->assertTrue((bool) $so->allow_backorder);
        $this->assertTrue((bool) $so->is_tempo);
        $this->assertSame(14, (int) $so->tempo_days);
    }

    /** Tempo tanpa termin tetap sah — yang hilang cuma peringatan jatuh temponya. */
    public function test_tempo_boleh_tanpa_termin(): void
    {
        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.buat-so', $this->percakapan()), $this->muatan([
                'is_tempo' => true, 'tempo_days' => null,
            ]))
            ->assertOk();

        $so = SalesOrder::first();

        $this->assertTrue((bool) $so->is_tempo);
        $this->assertNull($so->tempo_days);
    }

    /** Bagian 7: desain gambar diserahkan ke Admin Desain beserta brief-nya. */
    public function test_desain_gambar_dan_brief_tersimpan_di_so(): void
    {
        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.buat-so', $this->percakapan()), $this->muatan([
                'desain_gambar' => true, 'desain_brief' => ' Akrilik 2mm, logo dari chat ',
            ]))
            ->assertOk();

        $so = SalesOrder::first();
        $this->assertTrue($so->desain_gambar);
        $this->assertSame('Akrilik 2mm, logo dari chat', $so->desain_brief);
    }

    /* --------------------------------------------------------- daftar pesanan */

    /**
     * Yang pertama terlihat saat tab dibuka adalah pesanan yang SEDANG berjalan.
     *
     * Pertanyaan yang paling sering datang lewat chat bukan "saya mau pesan"
     * melainkan "pesanan saya sudah sampai mana" — dan menjawabnya tidak boleh
     * menuntut pindah menu.
     */
    public function test_daftar_pesanan_membawa_status_tahap_berjalan(): void
    {
        $percakapan = $this->percakapan();

        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.buat-so', $percakapan), $this->muatan())
            ->assertOk();

        $daftar = $this->actingAs($this->admin())
            ->getJson(route('crm.inbox.pesanan', $percakapan))
            ->assertOk()
            ->json('pesanan');

        $this->assertCount(1, $daftar);
        $this->assertTrue($daftar[0]['draft']);
        // Draft belum jadi pesanan bagi pelanggan; menandainya "menunggu
        // pembayaran" membuat operator menagih sesuatu yang belum dikirimkan.
        $this->assertSame('Draft', $daftar[0]['status']);
        $this->assertEquals(200000, $daftar[0]['total']);
    }

    /**
     * SO yang sudah dikonfirmasi memakai status dari OrderProgressService —
     * sumber yang SAMA dengan halaman lacak yang dilihat pembeli. Kalau di sini
     * diturunkan sendiri, admin dan pembeli bisa membaca dua cerita berbeda
     * tentang pesanan yang sama.
     */
    public function test_pesanan_terkonfirmasi_memakai_status_dari_lacak_pesanan(): void
    {
        $percakapan = $this->percakapan();

        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.buat-so', $percakapan), $this->muatan())
            ->assertOk();

        SalesOrder::first()->forceFill(['status' => 'confirmed'])->save();

        $daftar = $this->actingAs($this->admin())
            ->getJson(route('crm.inbox.pesanan', $percakapan))
            ->assertOk()
            ->json('pesanan');

        $this->assertFalse($daftar[0]['draft']);
        $this->assertSame('Pembayaran', $daftar[0]['status']);
        $this->assertSame('Menunggu pembayaran', $daftar[0]['catatan']);
    }

    /** Pesanan yang dibatalkan tidak ikut ditampilkan — bukan pekerjaan berjalan. */
    public function test_pesanan_void_tidak_muncul_di_daftar(): void
    {
        $percakapan = $this->percakapan();

        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.buat-so', $percakapan), $this->muatan())
            ->assertOk();

        SalesOrder::first()->forceFill(['status' => 'void'])->save();

        $this->actingAs($this->admin())
            ->getJson(route('crm.inbox.pesanan', $percakapan))
            ->assertOk()
            ->assertJsonPath('pesanan', []);
    }

    /**
     * Kartu pesanan membawa BARANGNYA, gaya kartu marketplace.
     *
     * Pertanyaan lewat chat hampir selalu menyebut barangnya ("rak bolpoin saya
     * gimana"), bukan nomor SO. Kartu tanpa nama barang memaksa operator membuka
     * halaman SO satu per satu hanya untuk mencocokkan.
     */
    public function test_kartu_pesanan_membawa_daftar_barang_dan_ongkir(): void
    {
        $percakapan = $this->percakapan();

        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.buat-so', $percakapan), $this->muatan([
                'shipping_gross'    => 22000,
                'courier_name'      => 'JNE · REG',
                'shipping_provider' => 'jubelio_shipment',
            ]))
            ->assertOk();

        $daftar = $this->actingAs($this->admin())
            ->getJson(route('crm.inbox.pesanan', $percakapan))
            ->assertOk()
            ->json('pesanan.0');

        $this->assertSame('Meja Akrilik', $daftar['items'][0]['nama']);
        // SKU ikut: nama produk sering mirip satu sama lain, dan SKU-lah yang
        // dipakai gudang & produksi untuk memastikan barangnya.
        $this->assertSame('AKR-01', $daftar['items'][0]['sku']);
        $this->assertSame('2', $daftar['items'][0]['qty']);
        $this->assertEquals(200000, $daftar['items'][0]['total']);
        $this->assertEquals(22000, $daftar['ongkir']);
        $this->assertFalse($daftar['ambil']);

        // Pintu ke halaman SO: di sanalah item, ongkir, dan kesepakatan diubah.
        // Panel chat sengaja tidak menduplikasi satu pun dari itu.
        $this->assertSame(route('sales.orders.show', SalesOrder::first()->id), $daftar['url']);
    }

    /* --------------------------------------------------------------- promo */

    /**
     * Promo dihitung oleh PromotionService — mesin yang SAMA dengan Kasir, form
     * SO, dan etalase web.
     *
     * Menghitungnya ulang khusus untuk chat akan melahirkan versi kedua yang
     * cepat berbeda aturannya, dan bedanya baru ketahuan dari pelanggan yang
     * membandingkan harga di web dengan yang ditawarkan lewat chat.
     */
    public function test_promo_produk_terbaca_dari_mesin_promo_yang_sama(): void
    {
        $promo = \App\Modules\Sales\Models\Promotion::create([
            'name' => 'Diskon Akrilik', 'type' => 'item', 'discount_type' => 'percent',
            'discount_value' => 10, 'applies_to_all' => true, 'is_active' => true, 'priority' => 1,
        ]);

        $d = $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.promo', $this->percakapan()), [
                'items'    => [['product_id' => $this->productId, 'qty' => 2, 'unit_price' => 100000]],
                'subtotal' => 200000,
            ])
            ->assertOk()
            ->json();

        $this->assertSame($promo->name, $d['item_discounts'][$this->productId]['promotion_name']);
        $this->assertSame('percent', $d['item_discounts'][$this->productId]['discount_type']);
        $this->assertEquals(10, $d['item_discounts'][$this->productId]['discount_value']);
    }

    /**
     * Promo ongkir bertingkat butuh TOTAL BELANJA sebagai syaratnya — itulah
     * alasan kotak potongan ongkir pindah ke segmen Ongkir di tab Pesanan, satu-
     * satunya layar yang tahu berapa belanjanya.
     */
    public function test_promo_ongkir_bertingkat_ikut_terhitung(): void
    {
        $promo = \App\Modules\Sales\Models\Promotion::create([
            'name' => 'Gratis Ongkir 300rb', 'type' => 'shipping', 'discount_type' => 'nominal',
            'discount_value' => 0, 'applies_to_all' => true, 'is_active' => true, 'priority' => 1,
        ]);
        $promo->tiers()->create(['min_spend' => 300000, 'discount_type' => 'nominal', 'discount_value' => 10000]);

        // Belanja di bawah ambang → belum dapat potongan.
        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.promo', $this->percakapan()), [
                'items' => [['product_id' => $this->productId, 'qty' => 1, 'unit_price' => 100000]],
                'subtotal' => 100000, 'shipping_gross' => 22000,
            ])
            ->assertOk()
            ->assertJsonPath('shipping', null);

        // Belanja di atas ambang → potongan muncul.
        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.promo', $this->percakapan()), [
                'items' => [['product_id' => $this->productId, 'qty' => 4, 'unit_price' => 100000]],
                'subtotal' => 400000, 'shipping_gross' => 22000,
            ])
            ->assertOk()
            ->assertJsonPath('shipping.promotion_name', 'Gratis Ongkir 300rb');
    }

    /**
     * Nama produk boleh ditimpa untuk pesanan custom, TAPI produknya tetap
     * produk yang sama — stok, HPP, dan laporan tidak ikut berubah hanya karena
     * namanya ditulis ulang di nota.
     */
    public function test_nama_produk_bisa_ditimpa_tanpa_menukar_produknya(): void
    {
        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.buat-so', $this->percakapan()), $this->muatan([
                'items' => [['description' => 'Box Mahar 30×30 tutup emas']],
            ]))
            ->assertOk();

        $item = SalesOrder::first()->items()->first();

        $this->assertSame('Box Mahar 30×30 tutup emas', $item->description);
        $this->assertSame($this->productId, $item->product_id);
    }

    /**
     * Ambil di toko = tidak ada ongkir, walau tarifnya sempat dihitung.
     *
     * Tarif yang ikut tersimpan pada pesanan yang diambil sendiri akan menagih
     * pembeli untuk pengiriman yang tidak pernah terjadi — dan angkanya terlihat
     * sah di nota, jadi tidak ada yang mempertanyakannya.
     */
    public function test_ambil_di_toko_tidak_membawa_ongkir(): void
    {
        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.buat-so', $this->percakapan()), $this->muatan([
                'delivery_method' => 'ambil_toko',
                'shipping_gross'  => 22000,
                'courier_name'    => 'JNE · REG',
            ]))
            ->assertOk();

        $so = SalesOrder::first();

        $this->assertSame('ambil_toko', $so->delivery_method);
        $this->assertEquals(0, $so->shipping_cost);
        $this->assertEquals(200000, $so->grand_total, 'Total tidak boleh ketambahan ongkir.');
    }

    /* ------------------------------------------------------ batas wewenang */

    /**
     * CRM hanya MEMBUAT pesanan, tidak pernah mengubah yang sudah ada.
     *
     * Inilah batas yang menjaga sistem ongkir di layar chat tetap masuk akal:
     * tarif yang dihitung di sini menempel pada pesanan yang sedang disusun,
     * dan begitu SO-nya lahir, satu-satunya jalan mengubah ongkirnya adalah
     * halaman SO — lengkap dengan aturannya (yang sudah di-post tidak bisa
     * diubah, void perlu alasan, dan seterusnya).
     *
     * Tanpa batas ini, pelanggan dengan dua pesanan berjalan punya dua tarif
     * yang bisa saling tertukar tanpa jejak.
     */
    public function test_pesanan_kedua_tidak_menyentuh_pesanan_pertama(): void
    {
        $percakapan = $this->percakapan();

        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.buat-so', $percakapan), $this->muatan([
                'shipping_gross' => 22000,
                'courier_name'   => 'JNE · REG',
            ]))
            ->assertOk();

        $pertama = SalesOrder::first();

        // Pesanan kedua dengan ongkir & isi yang sama sekali berbeda.
        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.buat-so', $percakapan), $this->muatan([
                'items'          => [['qty' => 5]],
                'shipping_gross' => 95000,
                'courier_name'   => 'GoSend Instant',
            ]))
            ->assertOk();

        $this->assertSame(2, SalesOrder::count(), 'Tiap kiriman melahirkan SO baru, bukan menimpa yang lama.');

        $pertama->refresh();
        $this->assertEquals(22000, $pertama->shipping_gross);
        $this->assertSame('JNE · REG', $pertama->shipping_service_name);
        $this->assertEquals(222000, $pertama->grand_total);
    }

    /**
     * Batas itu harus TERBACA di layar, bukan cuma benar di kode.
     *
     * Operator yang punya dua pesanan berjalan akan mengira menghitung ulang di
     * panel chat memperbarui ongkir salah satunya. Kalimat ini yang mencegahnya.
     */
    public function test_batas_wewenang_ongkir_tertulis_di_panel(): void
    {
        $this->actingAs($this->admin())
            ->get(route('crm.inbox.show', $this->percakapan()))
            ->assertOk()
            ->assertSee('Ongkir di sini hanya untuk pesanan yang sedang disusun')
            ->assertSee('yang sudah di-post tidak bisa diubah');
    }

    /* -------------------------------------------------- rincian + link bayar */

    public function test_rincian_membawa_barang_ongkir_total_dan_tautan_bayar(): void
    {
        $percakapan = $this->percakapan();

        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.buat-so', $percakapan), $this->muatan([
                'shipping_gross'       => 22000,
                'courier_name'         => 'JNE · REG',
                'shipping_provider'    => 'jubelio_shipment',
                'shipping_service_code' => 'REG',
            ]))
            ->assertOk();

        $so = SalesOrder::first();

        $d = $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.pesanan.rincian', [$percakapan, $so]))
            ->assertOk()
            ->json();

        $this->assertStringContainsString('Meja Akrilik', $d['teks']);
        $this->assertStringContainsString('Rp 222.000', $d['teks']);
        $this->assertStringContainsString('Pengiriman', $d['teks']);
        // Tautan bayarnya WAJIB ikut — itu inti tombolnya.
        $this->assertNotNull($d['url']);
        $this->assertStringContainsString($d['url'], $d['teks']);
    }

    /** Lunas: tetap ada tautan — sebagai halaman status/lacak, bukan tagihan baru. */
    public function test_rincian_pesanan_lunas_tetap_membawa_tautan_status(): void
    {
        $percakapan = $this->percakapan();
        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.buat-so', $percakapan), $this->muatan())->assertOk();
        $so = SalesOrder::first();
        $rincian = fn () => $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.pesanan.rincian', [$percakapan, $so]))->assertOk()->json();

        // Belum pernah diberi link bayar → halaman lacak pesanan.
        $so->forceFill(['paid_amount' => $so->grand_total, 'delivery_method' => 'ambil_toko'])->save();
        $d = $rincian();
        $this->assertStringContainsString('sudah lunas', $d['teks']);
        $this->assertNotNull($d['url']);
        $this->assertStringContainsString('/pesanan/' . $so->fresh()->public_token, $d['url']);
        $this->assertStringContainsString($d['url'], $d['teks']);
        $this->assertSame(0, \App\Models\MidtransTransaction::count(), 'Tak boleh membuat tautan bayar baru');

        // Pernah diberi link bayar → link yang sama (kini halaman status).
        $trx = app(\App\Modules\Payment\Services\PaymentLinkService::class)->getOrCreateForSalesOrder($so, null, null);
        $trx->forceFill(['status' => 'settlement'])->save();
        $this->assertStringContainsString('/pay/' . $trx->link_token, $rincian()['url']);
    }

    /**
     * Pesanan milik pelanggan LAIN tidak boleh bocor lewat chat ini.
     *
     * Nomor SO ada di URL, jadi tanpa penjaga ini satu tebakan angka membuka
     * rincian harga dan tautan bayar pelanggan lain.
     */
    public function test_rincian_pesanan_pelanggan_lain_ditolak(): void
    {
        $percakapan = $this->percakapan();

        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.buat-so', $percakapan), $this->muatan())
            ->assertOk();

        $lain = Customer::create(['code' => 'CUST-X', 'name' => 'Orang Lain', 'is_active' => true]);
        SalesOrder::first()->forceFill(['customer_id' => $lain->id])->save();

        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.pesanan.rincian', [$percakapan, SalesOrder::first()]))
            ->assertNotFound();
    }

    /** Chat yang belum tertaut pelanggan tidak punya pesanan untuk ditampilkan. */
    public function test_lead_tanpa_pelanggan_memberi_daftar_kosong(): void
    {
        $this->actingAs($this->admin())
            ->getJson(route('crm.inbox.pesanan', $this->percakapan()))
            ->assertOk()
            ->assertJsonPath('pesanan', []);
    }

    /**
     * Alamat lengkap (jalan) + wilayah dari tab Ongkir mendarat di pelanggan.
     * SO tidak punya kolom alamat; pemesanan resi membacanya dari pelanggan,
     * jadi tanpa ini SO dari chat tidak bisa dipesankan resinya.
     */
    public function test_alamat_lengkap_dan_wilayah_disimpan_ke_pelanggan(): void
    {
        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.buat-so', $this->percakapan()), $this->muatan([
                'delivery_method'  => 'kurir',
                'shipping_address' => 'Jl. Kelud Raya No. 12, RT 03/RW 05 (depan masjid)',
                'shipping_area'    => [
                    'district' => 'Gajahmungkur', 'city' => 'KOTA SEMARANG', 'province' => 'JAWA TENGAH',
                    'postal_code' => '50237', 'jubelio_area_id' => 'JB-123',
                    'latitude' => -7.01, 'longitude' => 110.41,
                ],
            ]))
            ->assertOk();

        $c = Customer::where('name', 'Pak Budi')->first();

        $this->assertSame('Jl. Kelud Raya No. 12, RT 03/RW 05 (depan masjid)', $c->shipping_address);
        $this->assertSame('Gajahmungkur', $c->district);
        $this->assertSame('50237', $c->postal_code);
        $this->assertSame('JB-123', $c->jubelio_area_id);
        $this->assertEquals(-7.01, (float) $c->latitude);
        // Nomor chat jadi nomor penerima — kurir wajib punya nomor.
        $this->assertSame('628998844666', $c->recipient_phone);
    }

    /** SO kedua tanpa mencari wilayah lagi tidak boleh menghapus alamat yang sudah benar. */
    public function test_alamat_kosong_tidak_menghapus_alamat_lama(): void
    {
        $lama = Customer::create([
            'code' => 'CUST-ALM', 'name' => 'Bu Sari', 'is_active' => true,
            'shipping_address' => 'Jl. Lama 1', 'postal_code' => '50237', 'jubelio_area_id' => 'JB-1',
            'recipient_phone' => '08111',
        ]);

        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.buat-so', $this->percakapan()), $this->muatan([
                'customer_id' => $lama->id, 'delivery_method' => 'kurir',
                'shipping_address' => null, 'shipping_area' => null,
            ]))
            ->assertOk();

        $lama->refresh();
        $this->assertSame('Jl. Lama 1', $lama->shipping_address);
        $this->assertSame('JB-1', $lama->jubelio_area_id);
        $this->assertSame('08111', $lama->recipient_phone);
    }

    /** Pesanan kurir tanpa alamat ditolak — dan ditolak sebelum pelanggan baru sempat dibuat. */
    public function test_kurir_tanpa_alamat_ditolak(): void
    {
        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.buat-so', $this->percakapan()), $this->muatan([
                'delivery_method' => 'kurir', 'shipping_address' => '  ',
            ]))
            ->assertStatus(422)
            ->assertJsonPath('error', 'Alamat lengkap wajib diisi untuk pesanan yang dikirim.');

        $this->assertFalse(Customer::where('name', 'Pak Budi')->exists());
    }

    public function test_ambil_di_toko_tidak_mengubah_alamat(): void
    {
        $this->actingAs($this->admin())
            ->postJson(route('crm.inbox.buat-so', $this->percakapan()), $this->muatan([
                'delivery_method'  => 'ambil_toko',
                'shipping_address' => 'Jl. Seharusnya Tidak Tersimpan',
            ]))
            ->assertOk();

        $this->assertNull(Customer::where('name', 'Pak Budi')->value('shipping_address'));
    }

    /** Kartu Pengiriman SO mengirim jubelio_area_id — dulu dibuang validate(). */
    public function test_kartu_pengiriman_so_menyimpan_area_jubelio(): void
    {
        $c = Customer::create(['code' => 'CUST-JB', 'name' => 'Pak Jubel', 'is_active' => true]);

        $this->actingAs($this->admin())
            ->postJson('/erp/api/customers/' . $c->id . '/shipping', [
                'shipping_address' => 'Jl. Baru 5', 'postal_code' => '50237', 'jubelio_area_id' => 'JB-77',
            ])
            ->assertOk()
            ->assertJsonPath('jubelio_area_id', 'JB-77');

        $this->assertSame('JB-77', $c->fresh()->jubelio_area_id);
    }

    public function test_instruksi_packing_disunting_dari_panel_pesanan(): void
    {
        $percakapan = $this->percakapan();
        $admin = $this->admin();
        $this->actingAs($admin)->postJson(route('crm.inbox.buat-so', $percakapan), $this->muatan())->assertOk();
        $so = SalesOrder::first();
        $so->forceFill(['status' => 'confirmed', 'notes' => 'Tulisan warna putih'])->save();

        $r = $this->actingAs($admin)->postJson(route('crm.inbox.pesanan.instruksi', [$percakapan, $so]), ['instruksi' => '  Packing kayu  '])->assertOk();
        $this->assertSame('Packing kayu', $so->fresh()->seller_notes, 'sama dengan kolom Instruksi Pemrosesan Pesanan');
        $kartu = collect($r->json('pesanan'))->firstWhere('id', $so->id);
        $this->assertSame('Packing kayu', $kartu['instruksi']);
        $this->assertSame('Tulisan warna putih', $kartu['catatan_pembeli']);

        $this->actingAs($admin)->postJson(route('crm.inbox.pesanan.instruksi', [$percakapan, $so]), ['instruksi' => ''])->assertOk();
        $this->assertNull($so->fresh()->seller_notes);

        // Pesanan yang tidak tampil di chat ini ditolak.
        $lain = CrmConversation::findOrCreateFor('628111222333');
        $this->actingAs($admin)->postJson(route('crm.inbox.pesanan.instruksi', [$lain, $so]), ['instruksi' => 'x'])->assertNotFound();

        $this->actingAs($admin)->get(route('crm.inbox.show', $percakapan))->assertOk()->assertSee('Instruksi packing');
    }

    public function test_batas_kirim_tampil_di_kartu_pesanan_selama_belum_dikirim(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-09 10:00:00'));
        $percakapan = $this->percakapan();
        $admin = $this->admin();
        $this->actingAs($admin)->postJson(route('crm.inbox.buat-so', $percakapan), $this->muatan())->assertOk();
        $so = SalesOrder::first();

        // Belum dibayar → belum ada tenggat kerja.
        $so->forceFill(['status' => 'confirmed', 'order_date' => '2026-11-09'])->save();
        $r = $this->actingAs($admin)->postJson(route('crm.inbox.pesanan.instruksi', [$percakapan, $so]), ['instruksi' => 'x'])->assertOk();
        $this->assertNull(collect($r->json('pesanan'))->firstWhere('id', $so->id)['batas_kirim']);

        // Tempo (lolos gerbang bayar), ready stock → tanggal SO + 1 hari, sama dengan Pemrosesan.
        $so->forceFill(['is_tempo' => true])->save();
        $r = $this->actingAs($admin)->postJson(route('crm.inbox.pesanan.instruksi', [$percakapan, $so]), ['instruksi' => 'x'])->assertOk();
        $b = collect($r->json('pesanan'))->firstWhere('id', $so->id)['batas_kirim'];
        $this->assertSame('Batas kirim', $b['judul']);
        $this->assertSame('besok', $b['relatif']);
        $this->assertStringContainsString('10 Nov 2026', $b['teks']);

        // Marketplace: tenggat asli Jubelio (berjam) yang dipakai.
        \App\Modules\Marketplace\Jubelio\Models\JubelioOrderLink::create([
            'sales_order_id' => $so->id, 'jubelio_salesorder_id' => 999001, 'mp_due_date' => '2026-11-09 08:00:00',
        ]);
        $r = $this->actingAs($admin)->postJson(route('crm.inbox.pesanan.instruksi', [$percakapan, $so]), ['instruksi' => 'x'])->assertOk();
        $b = collect($r->json('pesanan'))->firstWhere('id', $so->id)['batas_kirim'];
        $this->assertSame('lewat', $b['nada']);
        $this->assertStringContainsString('08:00', $b['teks']);
        $this->assertSame('lewat 2 jam', $b['relatif']);

        // Hitung mundur seperti kartu POS: < 12 jam = mendesak.
        \App\Modules\Marketplace\Jubelio\Models\JubelioOrderLink::where('sales_order_id', $so->id)->update(['mp_due_date' => '2026-11-09 15:30:00']);
        $r = $this->actingAs($admin)->postJson(route('crm.inbox.pesanan.instruksi', [$percakapan, $so]), ['instruksi' => 'x'])->assertOk();
        $b = collect($r->json('pesanan'))->firstWhere('id', $so->id)['batas_kirim'];
        $this->assertSame('5 jam 30 mnt lagi', $b['relatif']);
        $this->assertSame('mepet', $b['nada']);
    }
}
