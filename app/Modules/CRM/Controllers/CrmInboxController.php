<?php

namespace App\Modules\CRM\Controllers;

use App\Core\Inventory\Product;
use App\Core\Inventory\ProductLink;
use App\Core\Inventory\Warehouse;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\User;
use App\Modules\CRM\ChatManager;
use App\Modules\CRM\Models\CrmAttachment;
use App\Models\SalesQuotation;
use App\Modules\CRM\Models\CrmConversation;
use App\Modules\CRM\Models\CrmLabel;
use App\Modules\CRM\Models\CrmMarketplaceLink;
use App\Modules\CRM\Models\CrmMessage;
use App\Modules\CRM\Models\CrmTemplate;
use App\Modules\CRM\Models\CrmStockWatch;
use App\Modules\CRM\Services\CrmReplyService;
use App\Modules\CRM\Services\NamaKontakService;
use App\Modules\CRM\Services\NotifikasiChatService;
use App\Modules\CRM\Services\PencarianProdukService;
use App\Modules\CRM\Support\PhoneNumber;
use App\Modules\CRM\Services\StockWatchService;
use App\Modules\CRM\Services\WahaHealthService;
use App\Modules\CRM\Services\WebhookHealthService;
use App\Models\ProductPrice;
use App\Modules\Marketplace\Jubelio\Services\JubelioProductSyncService;
use App\Modules\Marketplace\Jubelio\Services\JubelioStockSyncService;
use App\Modules\Marketplace\Shopee\Models\ShopeeItem;
use App\Modules\Marketplace\Shopee\Models\ShopeeShop;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Services\PromotionService;
use App\Modules\Sales\Services\QuotationDraftService;
use App\Modules\Sales\Services\SalesOrderService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * Inbox CRM: daftar percakapan, triase, kepemilikan, dan balasan.
 *
 * Antreannya berbasis "BOLA DI SIAPA", bukan sekadar "sudah/belum dikerjakan".
 * Diskusi custom menggantung berminggu-minggu; tanpa pemisahan itu, percakapan
 * lama yang sedang menunggu jawaban pelanggan akan menenggelamkan yang benar-
 * benar mendesak, dan daftarnya berhenti dipercaya.
 */
class CrmInboxController extends Controller
{
    /**
     * Batas atas pertumbuhan daftar chat (dikali per_page_size()).
     *
     * Ada supaya `?muat=999999` dari URL yang diketik tangan tidak menarik
     * seluruh tabel percakapan ke satu permintaan — daftar ini disegarkan tiap
     * 8 detik, jadi satu kueri raksasa akan diulang terus-menerus.
     */
    private const MUAT_MAKS = 50;

    /**
     * Relasi yang WAJIB ikut termuat setiap kali gelembung digambar.
     *
     * Dikumpulkan jadi satu tetapan karena gelembungnya disusun dari TIGA
     * tempat (muat halaman, jawaban kirim, polling pesan baru) memakai partial
     * yang sama. Kalau daftarnya ditulis ulang di masing-masing, satu yang
     * tertinggal menghasilkan N+1 diam-diam — kutipan tiap gelembung ditanya
     * satu per satu ke basis data, dan cuma terasa saat thread sudah panjang.
     */
    private const MUATAN_GELEMBUNG = [
        'attachments',
        'dikutipWamid.attachments',
        'dikutipVendor.attachments',
        'diteruskanDari.conversation.customer:id,name',
    ];

    /**
     * Kunci sesi untuk mode WhatsApp Web.
     *
     * Disimpan di SESI, bukan di parameter URL: operator berpindah-pindah
     * antar percakapan, saringan, dan halaman sepanjang hari, dan mode yang
     * ikut hilang tiap pindah halaman akan mengembalikan kolom thread kosong
     * di tengah layar yang sudah sengaja disempitkan ke setengah monitor.
     */
    private const KUNCI_MODE_WA = 'crm.mode_wa';

    /**
     * Angka lencana menu CRM, untuk diperbarui di halaman yang sedang terbuka.
     *
     * Dulu angkanya hanya dihitung saat halaman dimuat, jadi admin yang sedang
     * mengerjakan layar lain baru tahu ada chat masuk setelah berpindah
     * halaman. Hitungannya sama persis dengan yang dirender sidebar.
     */
    public function lencana(Request $request)
    {
        return response()->json([
            'belum_dibaca' => should_show_menu_group('crm') ? \App\Modules\CRM\Support\BelumDibaca::untuk($request->user()) : 0,
        ]);
    }

    public function index(Request $request)
    {
        return view('erp.crm.inbox.workspace', $this->ruangKerja($request, null, $this->modeWaAktif($request)));
    }

    /**
     * Nyalakan/matikan mode WhatsApp Web.
     *
     * Sengaja sakelar, bukan pengaturan global: ini keadaan darurat sementara
     * selama Coexistence belum keluar di akun Meta, dan begitu chat resmi
     * hidup lagi ia harus bisa dimatikan seketika tanpa deploy.
     */
    public function modeWa(Request $request)
    {
        $request->session()->put(
            self::KUNCI_MODE_WA,
            ! $request->session()->get(self::KUNCI_MODE_WA, false),
        );

        return back();
    }

    /**
     * Buka kontak dari nomor/nama yang dilihat di WhatsApp Web — TANPA mengirim apa pun.
     *
     * Di mode WhatsApp Web pesan masuk tidak lewat ERP, jadi percakapannya
     * belum ada untuk dipilih. Padahal tab Pesanan & Buat SO menempel ke
     * percakapan (draft keranjang, pelanggan, tautan SO). Maka percakapan
     * dibuat/diambil di sini dari nomor saja — tanpa template, tanpa biaya.
     *
     * Pelanggan ditautkan hanya kalau dipilih eksplisit dari hasil pencarian:
     * mencocokkan nomor diam-diam gampang salah (format HP di master pelanggan
     * berantakan), dan tab Pesanan toh masih bisa memilih pelanggan sendiri.
     */
    public function bukaKontak(Request $request, NamaKontakService $namaKontak)
    {
        $data = $request->validate([
            'nomor'       => 'required|string|max:30',
            'nama'        => 'nullable|string|max:255',
            'customer_id' => 'nullable|integer|exists:customers,id',
        ]);

        $nomor = PhoneNumber::normalize($data['nomor']);

        if (! $nomor || strlen($nomor) < 9) {
            return back()->with('error', 'Nomor HP tidak valid: ' . $data['nomor']);
        }

        $percakapan = CrmConversation::findOrCreateFor($nomor);

        if (! empty($data['customer_id']) && ! $percakapan->customer_id) {
            $percakapan->forceFill(['customer_id' => (int) $data['customer_id']])->save();
        }

        // Nama ketikan hanya untuk lead: pelanggan tertaut sudah punya nama master,
        // dan nama manual yang sudah ada tidak ditimpa (lihat NamaKontakService).
        $nama = trim((string) ($data['nama'] ?? ''));
        if ($nama !== '' && ! $percakapan->customer_id && $percakapan->name_source !== CrmConversation::NAMA_MANUAL) {
            $namaKontak->simpanManual($percakapan, $nama);
        }

        return redirect()->route('crm.inbox.show', $percakapan);
    }

    /**
     * Apakah mode WhatsApp Web sedang menyala — HANYA untuk layar desktop.
     *
     * PWA CS (/cs) sengaja tidak pernah menanyakannya meski berbagi
     * ruangKerja() yang sama: di HP tidak ada jendela web.whatsapp.com untuk
     * ditempeli, dan mode ini mengosongkan gelembung. Kalau sesinya ikut
     * terbaca di sana, satu klik di desktop membuat layar chat HP orang itu
     * tampak kosong tanpa sebab yang terlihat.
     */
    /** Banyaknya chip label bawaan bagi admin yang belum pernah mengatur. */
    private const LABEL_TAMPIL_BAWAAN = 5;

    /**
     * Kode label yang chipnya tampil di kolom kiri untuk admin ini.
     *
     * Sisanya tidak hilang — pindah ke dropdown "Lainnya". Null (belum pernah
     * diatur) = beberapa label teratas menurut urutan master, supaya kepala
     * kolom tetap ringkas sejak hari pertama tanpa harus diatur dulu.
     */
    private function labelTampil(?User $pengguna): array
    {
        $pilihan = $pengguna?->crm_label_tampil;

        if (! is_array($pilihan)) {
            return CrmLabel::terpakai()->take(self::LABEL_TAMPIL_BAWAAN)->pluck('kode')->all();
        }

        return array_values(array_map('strval', $pilihan));
    }

    /**
     * Simpan chip label yang mau ditampilkan admin ini (dropdown "Lainnya").
     * Boleh kosong: semua label lalu tinggal di dropdown.
     */
    public function simpanLabelTampil(Request $request)
    {
        $data = $request->validate([
            'kode'   => 'array',
            'kode.*' => 'string|max:50',
        ]);

        $sah = CrmLabel::terpakai()->pluck('kode')->all();

        $request->user()->update([
            'crm_label_tampil' => array_values(array_intersect($sah, $data['kode'] ?? [])),
        ]);

        return back();
    }

    private function modeWaAktif(Request $request): bool
    {
        return (bool) $request->session()->get(self::KUNCI_MODE_WA, false);
    }

    /**
     * Data satu layar kerja: daftar kiri + (opsional) thread tengah + rail kanan.
     *
     * Dipakai index() maupun show() supaya kolom kirinya IDENTIK — termasuk
     * filter, pembatas per agen, dan penomoran halaman. Kalau daftarnya disusun
     * dua kali dengan aturan yang sedikit beda, membuka satu thread akan
     * mengubah isi daftar di sebelahnya tanpa sebab yang terlihat.
     */
    /**
     * Bahan kolom KIRI saja — daftar percakapan berikut penghitung chipnya.
     *
     * Dipisah dari ruangKerja() karena dipanggil dua kali dengan ongkos yang
     * sangat berbeda: sekali saat halaman dibuka, lalu berulang setiap
     * beberapa detik oleh penyegar daftar. Yang berat di ruangKerja() —
     * gelembung thread, ringkasan pesanan, daftar gudang — tidak boleh ikut
     * terbawa ke jalur yang jalan terus-menerus.
     *
     * Saringannya sendiri tetap tinggal di dasarPercakapan() & saringPercakapan(),
     * jadi daftar yang disegarkan mustahil menyimpang dari daftar yang
     * digambar saat halaman dimuat.
     */
    private function dataDaftar(Request $request, ?CrmConversation $terpilih = null): array
    {
        $pengguna   = $request->user();
        $lihatSemua = (bool) $pengguna?->isSuperAdmin();

        /*
         * Pembatas bawaan "hanya milik saya" untuk agen DICABUT: tab bawaannya
         * kini "Belum dioper", yang memang milik bersama. Variabelnya tetap
         * dikirim (selalu false) karena layar PWA lama masih membacanya.
         */
        $dibatasiKeSaya = false;

        $dasar = $this->dasarPercakapan($request);

        /*
         * SENGAJA MENYIMPANG dari pola paginasi index ERP.
         *
         * Daftar chat tidak dipecah jadi halaman melainkan MEMANJANG: yang
         * dikirim selalu dari baris pertama, cuma batasnya yang tumbuh. Dua
         * alasan, keduanya terbukti dipakai orang:
         *   • chat dicari dengan menggulir, bukan dengan mengingat nomor
         *     halaman — "halaman 5" tak berarti apa-apa di daftar yang
         *     urutannya berubah tiap ada pesan masuk;
         *   • urutan bergeser terus. Pada paginasi biasa, satu pesan baru
         *     mendorong satu baris dari halaman 1 ke halaman 2, dan baris itu
         *     LOMPAT melewati mata orang yang sedang membaca halaman 2.
         *
         * Konsekuensinya penyegar daftar wajib ikut membawa `muat`, kalau
         * tidak setiap putaran akan memangkas daftar kembali jadi 20 baris di
         * bawah tangan orang yang baru saja menggulir jauh.
         */
        $muat = max(1, min((int) $request->input('muat', 1), self::MUAT_MAKS));

        $percakapan = $this->saringPercakapan($request, $dasar)
            /*
             * `pesanTerakhir.attachments` ikut dimuat karena cuplikan dokumen
             * menyebut nama berkasnya (CrmMessage::ringkas). Tanpa itu satu
             * baris dokumen = satu kueri tambahan, dan daftar ini disegarkan
             * tiap 8 detik.
             */
            ->with(['customer:id,name', 'owner:id,name', 'pesanTerakhir.attachments'])
            ->paginate(per_page_size() * $muat, ['*'], 'page', 1)
            ->withQueryString();

        $data = [
            'percakapan'        => $percakapan,
            'cuplikanCari'      => $request->filled('search')
                ? self::cuplikanIsi((string) $request->search, $percakapan->pluck('id')->all()) : [],
            'muat'              => $muat,
            'adaLagi'           => $percakapan->total() > $percakapan->count(),
            'jumlah'            => $this->jumlahPerLabel($dasar),
            'labelOpsi'         => CrmLabel::terpakai(),
            'labelTampil'       => $this->labelTampil($pengguna),
            'jumlahSemua'       => (clone $dasar())->count(),
            'jumlahBelumDibaca' => (clone $dasar())->perluDibaca()->count(),
            'jumlahMenungguAdmin' => (clone $dasar())->whereNotNull('menunggu_admin_at')->count(),
            'lihatSemua'        => $lihatSemua,
            /*
             * Hanya yang memegang akses CRM — sama dengan penerima notifikasi
             * chat masuk (User::bisaChatCrm). Dulu memakai assignable(), jadi
             * dropdown oper berisi seluruh akun ERP: chat bisa dioper ke orang
             * gudang/produksi yang tak pernah membuka Inbox dan menganggur di sana.
             */
            'pemilikOpsi'       => User::bisaChatCrm()->orderBy('name')->get(['id', 'name']),
            /*
             * Penyaring "Agen lain…" ditambah orang yang MASIH memegang chat
             * walau aksesnya sudah dicabut. Tanpa itu chat mereka tak bisa
             * dicari lagi lewat dropdown ini — padahal justru chat itulah yang
             * perlu ditemukan untuk dioper ke agen yang masih aktif.
             */
            /*
             * SENGAJA dua kueri datar + daftar id, BUKAN whereIn(subkueri):
             * subkueri bersarang berisi EXISTS (scope bisaChatCrm) membuat
             * MariaDB 10.4.32 lokal crash (access violation) — server DB mati
             * tiap Inbox dibuka.
             */
            'pemilikSaringOpsi' => User::query()
                ->whereIn('id', User::bisaChatCrm()->pluck('id')
                    ->merge(CrmConversation::query()->whereNotNull('owner_user_id')->distinct()->pluck('owner_user_id'))
                    ->unique()->values()->all())
                ->orderBy('name')
                ->get(['id', 'name']),
            'dibatasiKeSaya'    => $dibatasiKeSaya,
            'pemilikKini'       => self::pemilikKini($request),
            /*
             * Jumlah yang BELUM dipegang siapa pun ditampilkan ke semua orang.
             * Tanpa angka ini, chat pelanggan baru (yang memang lahir tanpa
             * pemilik) tidak muncul di daftar bawaan agen dan bisa menganggur
             * berjam-jam tanpa ada yang tahu ia ada.
             */
            'belumDioper' => CrmConversation::query()
                ->where('status', CrmConversation::STATUS_AKTIF)
                ->whereNull('owner_user_id')
                ->count(),
            /*
             * Berapa chat SAYA yang masih menunggu dijawab.
             *
             * Sengaja TIDAK ikut penyaring yang sedang aktif, sama seperti
             * `belumDioper`: tab ini sebuah tujuan, bukan gambaran daftar yang
             * sedang dilihat. Agen yang sedang membuka "Semua" justru butuh
             * tahu ada berapa miliknya yang menumpuk — angka yang ikut
             * tersaring akan selalu menunjukkan 0 tepat saat ia sedang melihat
             * ke tempat lain, dan itu kebalikan dari gunanya.
             */
            'belumDibacaSaya' => $pengguna
                ? CrmConversation::query()
                    ->where('status', CrmConversation::STATUS_AKTIF)
                    ->where('owner_user_id', $pengguna->id)
                    ->perluDibaca()
                    ->count()
                : 0,
            /*
             * Chat belum dibaca per pemegang ('' = belum dioper), untuk angka di
             * tab "Semua" dan di dropdown agen. Lencana menu CRM super admin
             * menghitung seluruh inbox; tanpa angka per tempat ini, chat yang
             * membuatnya menyala harus dicari satu per satu.
             */
            'belumDibacaPerPemilik' => CrmConversation::query()
                ->where('status', CrmConversation::STATUS_AKTIF)
                ->perluDibaca()
                ->selectRaw('owner_user_id, COUNT(*) AS n')
                ->groupBy('owner_user_id')
                ->pluck('n', 'owner_user_id')
                ->mapWithKeys(fn ($n, $pemilik) => [(string) $pemilik => (int) $n])
                ->all(),
            'terpilih' => $terpilih,
        ];

        /*
         * Sidik jari daftar YANG DIGAMBAR halaman ini, ditulis ke HTML-nya.
         *
         * Penyegar dulu cuma merekam sidik server pada tarikan pertama dan
         * menganggap layar sudah sama dengan itu. Halaman yang dipulihkan
         * dari cache (tombol ←, PWA dibuka lagi) melanggar anggapan itu:
         * daftar lama terlanjur dianggap terbaru, dan chat yang sudah dibalas
         * tampil lagi sebagai pesan masuk sampai ada pesan baru berikutnya.
         */
        $data['sidikDaftar'] = $this->sidikDaftar($data);

        return $data;
    }

    private function ruangKerja(Request $request, ?CrmConversation $terpilih = null, bool $modeWa = false): array
    {
        /*
         * Saringannya sendiri hidup di dasarPercakapan() & saringPercakapan() —
         * dipisah supaya tombol Ekspor memakai saringan yang sama persis dengan
         * daftar yang sedang dilihat orang. Yang tinggal di sini hanya dua
         * penanda yang ikut dibaca layar.
         */
        $potongan = $terpilih && ! $modeWa
            ? $this->potonganPesan($terpilih)
            : ['pesan' => collect(), 'ada_lagi' => false];

        return $this->dataDaftar($request, $terpilih) + [
            'dryRun'     => app(ChatManager::class)->isDryRun(),
            /*
             * Mode aman memang tidak memancing kabar balik apa pun, jadi
             * pemeriksanya dilewati — kalau tidak, pita peringatan menyala
             * terus dan berhenti dipercaya justru saat betulan rusak.
             */
            'webhookSepi' => app(ChatManager::class)->isDryRun()
                ? null
                : app(WebhookHealthService::class)->sepi(),
            /*
             * Status sesi WAHA dibaca dari hasil pemeriksaan TERAKHIR yang
             * disimpan penjadwal, bukan dengan menelepon WAHA di sini. Kalau
             * dipanggil langsung, layar inbox menggantung sampai timeout
             * justru pada saat WAHA-nya sedang mati — yaitu saat pita ini
             * paling dibutuhkan.
             */
            'wahaStatus' => app(WahaHealthService::class)->statusTersimpan(),
            /*
             * Sesi NOMOR UTAMA, dipisah dari sesi notifikasi karena akibat
             * putusnya berbeda dan orang yang harus bertindak juga berbeda.
             * Notifikasi mati = antrean tertahan lalu naik ke jalur berbayar,
             * tak ada yang hilang. Nomor utama mati = chat pelanggan masih
             * masuk ke HP tapi BERHENTI tercermin ke sini — dan diamnya
             * layar ini terbaca persis seperti hari sepi.
             */
            'wahaStatusUtama' => app(WahaHealthService::class)->statusTersimpan(\App\Modules\CRM\Support\PeranWaha::UTAMA),
            /*
             * Gudang asal untuk panel ongkir di rail. Hanya yang aktif — gudang
             * mati tetap muncul di daftar cuma untuk ditolak saat dicek.
             */
            'gudang'         => Warehouse::where('is_active', 1)->orderBy('name')->get(['id', 'name']),
            'gudangTerpilih' => Warehouse::defaultId(),
            'pesananTerkait' => $terpilih ? $this->ringkasPesanan($terpilih) : [],
            'penawaranTerkait' => $terpilih ? $this->ringkasPenawaran($terpilih) : [],
            'modeWa'   => $modeWa,
            // Kotak ketik diganti keterangan untuk chat milik agen lain.
            'bolehBalas' => $terpilih ? $terpilih->bolehDibalasOleh($request->user()) : false,
            /*
             * Gelembung tidak DIMUAT sama sekali di mode WhatsApp Web, bukan
             * sekadar disembunyikan lewat CSS: thread panjang menyeret ratusan
             * pesan berikut lampiran & kutipannya (lihat MUATAN_GELEMBUNG)
             * untuk digambar ke kolom yang tidak ada di layar.
             */
            'pesan'    => $potongan['pesan'],
            'adaPesanLama' => $potongan['ada_lagi'],
            'snippets' => $this->snippets(),
            /*
             * Template pembuka chat untuk popup "Mulai Chat". Hanya yang sudah
             * APPROVED di Meta: di luar jendela 24 jam tidak ada jalur lain,
             * dan template yang masih PENDING ditolak vendor saat dikirim —
             * gagalnya baru ketahuan sesudah admin mengetik isian.
             */
            'templateMeta' => CrmTemplate::aktif()
                ->keMeta()
                ->where('meta_status', CrmTemplate::META_APPROVED)
                ->orderBy('title')
                ->get(),
        ];
    }

    /**
     * Saringan PEMILIK + status, sebagai penutup karena dipakai dua kali:
     * sekali untuk daftarnya, sekali untuk angka di tiap tombol label. Kalau
     * angkanya dihitung dari seluruh percakapan sementara daftarnya cuma milik
     * satu agen, tombol bertuliskan "12" akan membuka daftar berisi dua — dan
     * angkanya berhenti dipercaya.
     *
     * Daftar BAWAAN untuk agen non-super-admin hanya berisi chat miliknya —
     * tapi ini penyaringan tampilan, BUKAN penguncian: begitu ia memilih
     * pemilik lain atau mencari, seluruh percakapan tetap terbuka, dan thread
     * mana pun tetap bisa dibuka lewat tautan langsung. Sengaja begitu: saat
     * satu orang berhalangan, chat pelanggannya tidak boleh jadi tak terlihat
     * siapa pun.
     */
    private function dasarPercakapan(Request $request): \Closure
    {
        $pemilik = self::pemilikKini($request);
        $status  = $request->string('status')->toString();
        // Saluran: 'whatsapp' (resmi + nomor utama) atau 'shopee'; kosong = semua. Ikut di
        // penutup dasar supaya angka di tombol label menghitung saluran yang sama.
        $kanal   = $request->string('kanal')->toString();

        /*
         * Pencarian & tab "Semua" melihat SELURUH chat, Open maupun Close —
         * keduanya dipakai mencari orang ("SO-xxxx itu chat yang mana?",
         * menghubungi pelanggan lama), dan pelanggan lama justru hampir selalu
         * sudah Close. Tab kerja (Belum dioper, Milik Saya, satu agen) hanya
         * berisi yang Open. Chip "Close" mempersempit ke yang tertutup saja.
         */
        $menyeluruh = $request->filled('search') || $pemilik === 'semua';
        $status     = $status !== '' ? $status : ($menyeluruh ? null : CrmConversation::STATUS_AKTIF);

        return function () use ($status, $pemilik, $menyeluruh, $kanal) {
            return CrmConversation::query()
                ->when($kanal === 'shopee', fn ($q) => $q->where('channel', CrmConversation::KANAL_SHOPEE))
                ->when($kanal === 'whatsapp', fn ($q) => $q->where('channel', '!=', CrmConversation::KANAL_SHOPEE))
                ->when($status, fn ($q) => $q->where('status', $status))
                ->when(! $menyeluruh, fn ($q) => $pemilik === 'belum'
                    ? $q->whereNull('owner_user_id')
                    : $q->where('owner_user_id', $pemilik));
        };
    }

    /**
     * Tab yang sedang dibuka. Bawaan "Belum dioper" — antrean kerja bersama:
     * chat Open yang belum dipegang siapa pun.
     */
    public static function pemilikKini(Request $request): string
    {
        $pemilik = (string) $request->input('pemilik', '');

        return $pemilik !== '' ? $pemilik : 'belum';
    }

    /**
     * Saringan yang terlihat di layar (label, belum dibaca, pencarian).
     *
     * Dipisah supaya Ekspor memakai saringan yang SAMA PERSIS dengan daftarnya.
     * Kalau disalin, tombol Ekspor cepat mengunduh kumpulan yang berbeda dari
     * yang sedang dilihat orang — dan itu baru ketahuan setelah berkasnya
     * dipakai menyusun pengetahuan agen.
     */
    private function saringPercakapan(Request $request, \Closure $dasar)
    {
        $antrean     = $request->string('antrean')->toString();
        $belumDibaca = $request->boolean('belum_dibaca');
        $menunggu    = $request->boolean('menunggu_admin');

        return $dasar()
            ->when($antrean, fn ($q) => $q->where('queue_state', $antrean))
            ->when($belumDibaca, fn ($q) => $q->perluDibaca())
            ->when($menunggu, fn ($q) => $q->whereNotNull('menunggu_admin_at'))
            ->when($request->filled('search'), function ($q) use ($request) {
                $cari = trim((string) $request->search);
                $q->where(fn ($w) => $w
                    ->where('contact_key', 'like', "%{$cari}%")
                    ->orWhere('display_name', 'like', "%{$cari}%")
                    ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$cari}%"))
                    /*
                     * Nomor pesanan ikut dicari lewat pelanggannya — pertanyaan
                     * yang datang ke admin hampir selalu berbunyi "SO-xxxx itu
                     * chat yang mana?", dan tanpa jalur ini ia harus buka menu
                     * Penjualan dulu cuma untuk mendapatkan nomor teleponnya.
                     */
                    ->orWhereIn('customer_id', SalesOrder::query()
                        ->where('order_number', 'like', "%{$cari}%")
                        ->whereNotNull('customer_id')
                        // Pelanggan marketplace ("Shopee", "Tokopedia") menampung
                        // ribuan pesanan orang berbeda — lewat jalur ini satu nomor
                        // SP- menyeret chat siapa pun yang tertempel ke sana.
                        ->whereHas('customer', fn ($c) => $c->where('is_marketplace', false))
                        ->select('customer_id'))
                    /*
                     * Pesanan marketplace tidak bisa dicari lewat pelanggannya
                     * (lihat di atas), jadi yang dipakai TAUTAN chat↔pesanan
                     * (tab Pesanan). Nomor Jubelio ikut dicari: yang disebut
                     * pembeli adalah nomor di aplikasinya, bukan nomor SO kita.
                     */
                    ->orWhereIn('id', DB::table('crm_pesanan_chat')
                        ->whereIn('sales_order_id', SalesOrder::query()
                            ->where('order_number', 'like', "%{$cari}%")
                            ->orWhere('customer_po_number', 'like', "%{$cari}%")
                            ->orWhereIn('id', DB::table('jubelio_order_links')
                                ->where('jubelio_salesorder_no', 'like', "%{$cari}%")
                                ->whereNotNull('sales_order_id')
                                ->select('sales_order_id'))
                            ->select('id'))
                        ->select('conversation_id'))
                    // Chat Shopee juga lewat ID pembeli di salinan pesanan: tak semua pesanan
                    // tertaut. ID diambil dulu, JANGAN subquery: digabung OR di atas, MariaDB
                    // mengulangnya tiap baris chat dan pencarian menggantung (>25 detik, 2 Nov 2026).
                    ->when($this->pembeliShopeeDariNomor($cari), fn ($s, $pembeli) => $s->orWhere(fn ($k) => $k
                        ->where('channel', CrmConversation::KANAL_SHOPEE)
                        ->whereIn('contact_key', $pembeli)))
                    // Isi pesan (permintaan owner 8 Des 2026): "30x40 bening", "gantungan". ID dulu,
                    // bukan subquery — alasan yang sama dengan pembeli Shopee di atas.
                    ->when(self::percakapanDariIsiPesan($cari), fn ($s, $ids) => $s->orWhereIn('id', $ids)));
            })
            // Yang belum pernah ada pesannya pun harus muncul; ORDER BY kolom
            // nullable menaruhnya di ujung, jadi dipakai created_at sebagai jaring.
            ->orderByRaw('COALESCE(last_message_at, created_at) DESC');
    }

    /** Pencarian isi pesan: minimal sekian huruf, chat terbaru dulu, paling banyak sekian chat. */
    private const CARI_ISI_MIN   = 3;
    private const CARI_ISI_MAKS  = 200;

    /**
     * Chat yang isi pesannya memuat kata yang dicari — terbaru dulu. ±0,3–0,7 detik di 175 ribu
     * pesan (diukur 8 Des 2026, tanpa indeks FULLTEXT); daftar disegarkan tiap 8 detik, jadi
     * hasilnya disimpan sebentar.
     *
     * @return int[]
     */
    public static function percakapanDariIsiPesan(string $cari): array
    {
        $cari = trim($cari);
        if (mb_strlen($cari) < self::CARI_ISI_MIN) {
            return [];
        }

        return \Illuminate\Support\Facades\Cache::remember('crm-cari-isi:' . md5(mb_strtolower($cari)), 60, fn () => DB::table('crm_messages')
            ->where('content', 'like', '%' . addcslashes($cari, '%_\\') . '%')
            ->groupBy('conversation_id')
            ->orderByRaw('MAX(id) DESC')
            ->limit(self::CARI_ISI_MAKS)
            ->pluck('conversation_id')
            ->map(fn ($id) => (int) $id)->all());
    }

    /**
     * Cuplikan pesan yang cocok dengan pencarian, per chat yang tampil — ditampilkan di daftar
     * menggantikan pesan terakhir, supaya terlihat KENAPA chat itu muncul. Kata yang dicari
     * dipisah (awal/cocok/akhir) supaya view bisa menebalkannya tanpa HTML mentah; satu pesan
     * sebelumnya ikut sebagai konteks percakapan (permintaan owner 8 Des 2026).
     *
     * @param  int[]  $ids
     * @return array<int, array{awal:string, cocok:string, akhir:string, keluar:bool, sebelum:?array{teks:string, keluar:bool}}>
     */
    public static function cuplikanIsi(string $cari, array $ids): array
    {
        $cari = trim($cari);
        if (mb_strlen($cari) < self::CARI_ISI_MIN || ! $ids) {
            return [];
        }

        $pesan = DB::table('crm_messages')
            ->whereIn('conversation_id', $ids)
            ->where('content', 'like', '%' . addcslashes($cari, '%_\\') . '%')
            ->orderByDesc('id')
            ->get(['id', 'conversation_id', 'content', 'direction'])
            ->unique('conversation_id');

        $rapikan = fn ($t) => trim(preg_replace('/\s+/u', ' ', (string) $t));
        $hasil = [];
        foreach ($pesan as $m) {
            $isi = $rapikan($m->content);
            $pos = mb_stripos($isi, $cari);
            $pos = $pos === false ? 0 : $pos;
            $panjang = mb_strlen($cari);
            $mulai = max(0, $pos - 60);
            $selesai = min(mb_strlen($isi), $pos + $panjang + 100);

            $sebelum = DB::table('crm_messages')->where('conversation_id', $m->conversation_id)
                ->where('id', '<', $m->id)->whereNotNull('content')->where('content', '!=', '')
                ->orderByDesc('id')->first(['content', 'direction']);

            $hasil[(int) $m->conversation_id] = [
                'awal'    => ($mulai > 0 ? '…' : '') . mb_substr($isi, $mulai, $pos - $mulai),
                'cocok'   => mb_substr($isi, $pos, $panjang),
                'akhir'   => mb_substr($isi, $pos + $panjang, $selesai - $pos - $panjang) . ($selesai < mb_strlen($isi) ? '…' : ''),
                'keluar'  => $m->direction === CrmMessage::KELUAR,
                'sebelum' => $sebelum ? [
                    'teks'   => \Illuminate\Support\Str::limit($rapikan($sebelum->content), 80),
                    'keluar' => $sebelum->direction === CrmMessage::KELUAR,
                ] : null,
            ];
        }

        return $hasil;
    }

    /**
     * ID pembeli (teks, sama dengan contact_key) dari potongan nomor pesanan Shopee. Minimal
     * 6 karakter supaya pencarian pendek tak menyeret ribuan chat.
     *
     * @return string[]
     */
    private function pembeliShopeeDariNomor(string $cari): array
    {
        if (strlen($cari) < 6) {
            return [];
        }

        return DB::table('shopee_orders')
            ->where('order_sn', 'like', '%' . preg_replace('/^SP-/i', '', $cari) . '%')
            ->whereNotNull('buyer_user_id')
            ->limit(50)
            ->pluck('buyer_user_id')
            ->map(fn ($id) => (string) $id)
            ->unique()->values()->all();
    }

    /**
     * Unduh percakapan yang SEDANG DISARING sebagai satu berkas teks.
     *
     * Ini bahan mentah untuk menyusun pengetahuan agen: yang paling ampuh
     * membuat agen terdengar seperti kita bukan instruksi gaya, melainkan
     * puluhan balasan asli. Mengambilnya satu per satu dari layar terlalu
     * lambat untuk dikerjakan, jadi tidak akan pernah dikerjakan.
     *
     * Formatnya sengaja teks biasa, bukan CSV atau JSON: tujuannya dibaca dan
     * ditempel ke ruang diskusi, bukan diolah mesin.
     */
    public function ekspor(Request $request)
    {
        $batasChat  = 30;
        $batasPesan = 100;

        $percakapan = $this->saringPercakapan($request, $this->dasarPercakapan($request))
            ->with(['customer:id,name', 'owner:id,name'])
            ->limit($batasChat)
            ->get();

        $baris = [
            '# Ekspor percakapan CRM',
            '',
            'Diunduh: ' . now()->translatedFormat('l, d M Y H:i'),
            'Jumlah percakapan: ' . $percakapan->count() . ' (maksimal ' . $batasChat . ' per unduhan)',
        ];

        if ($request->filled('search')) {
            $baris[] = 'Pencarian: ' . $request->string('search');
        }

        if ($request->filled('antrean')) {
            $baris[] = 'Label: ' . CrmLabel::nama($request->string('antrean')->toString());
        }

        foreach ($percakapan as $p) {
            $pesan = $p->messages()
                ->with('attachments')
                ->latest('id')
                ->limit($batasPesan)
                ->get()
                ->reverse();

            $baris[] = '';
            $baris[] = '---';
            $baris[] = '';
            $baris[] = '## ' . $p->namaTampil() . ' (' . $p->contact_key . ')';
            $baris[] = '';
            $baris[] = '- Label: ' . CrmLabel::nama($p->queue_state);
            $baris[] = '- Pemilik: ' . ($p->owner?->name ?: 'belum dioper');
            $baris[] = '- Status: ' . ($p->customer_id ? 'pelanggan terdaftar' : 'lead');

            if (filled($p->notes)) {
                $baris[] = '- Catatan internal: ' . str_replace("\n", ' ', $p->notes);
            }

            $baris[] = '';

            if ($pesan->isEmpty()) {
                $baris[] = '_(belum ada pesan)_';
                continue;
            }

            foreach ($pesan as $m) {
                /*
                 * "Pelanggan" dan "Kami", bukan nama admin. Yang sedang disusun
                 * adalah contoh bagi agen — nama siapa yang kebetulan membalas
                 * hari itu cuma derau, dan menyertakannya mengundang agen
                 * memakai nama orang yang tidak ada di percakapan berikutnya.
                 */
                $siapa = $m->isInbound() ? 'Pelanggan' : 'Kami';
                $isi   = trim((string) $m->content);

                if ($isi === '' && $m->attachments->isNotEmpty()) {
                    $isi = '[' . $m->attachments->count() . ' lampiran]';
                }

                if ($isi === '') {
                    continue;
                }

                $baris[] = '**' . $siapa . '** (' . $m->sent_at?->format('d/m H:i') . '): '
                    . str_replace("\n", ' ', $isi);
            }
        }

        $nama = 'chat-crm-' . now()->format('Ymd-Hi') . '.md';

        return response(implode("\n", $baris), 200, [
            'Content-Type'        => 'text/markdown; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $nama . '"',
        ]);
    }

    /**
     * Template untuk pintasan "/" di kotak ketik; yang paling sering dipakai di atas.
     *
     * HANYA yang milik sendiri. Yang didaftarkan ke Meta bertebaran {{1}},
     * {{2}} di dalam bodynya — disisipkan mentah ke kotak ketik, yang sampai ke
     * pelanggan adalah kalimat berkurung kurawal. Tempatnya di layar Chat Baru,
     * yang memang meminta isian tiap variabel.
     */
    /**
     * Thread dibuka dengan pesan TERBARU saja; yang lebih tua dimuat saat
     * digulir ke atas (pesanLama). Dulu seluruh riwayat digambar sekaligus:
     * chat 355 pesan = HTML 1,3 MB yang harus diunduh & digambar HP setiap
     * chat dibuka, padahal yang dibaca hampir selalu belasan pesan terakhir.
     */
    public const PESAN_SEKALI_MUAT = 60;

    /**
     * Potongan pesan berurutan lama → baru.
     *
     * $sebelum: hanya pesan yang lebih tua dari ini (urutan sent_at, id —
     * sama dengan urutan tampil). $sampai: muat mundur sampai pesan ini ikut
     * termuat (lompat ke kutipan lama), berapa pun jumlahnya.
     *
     * @return array{pesan: Collection, ada_lagi: bool}
     */
    private function potonganPesan(CrmConversation $percakapan, ?CrmMessage $sebelum = null, ?CrmMessage $sampai = null): array
    {
        $lebihTua = function ($q, CrmMessage $acuan, bool $termasuk = false) {
            $q->where(fn ($w) => $w
                ->where('sent_at', '<', $acuan->sent_at)
                ->orWhere(fn ($x) => $x->where('sent_at', $acuan->sent_at)->where('id', $termasuk ? '<=' : '<', $acuan->id)));
        };

        $q = $percakapan->messages()->with(self::MUATAN_GELEMBUNG);

        if ($sebelum) {
            $lebihTua($q, $sebelum);
        }

        if ($sampai) {
            // Semua pesan dari $sampai ke atas (sampai $sebelum) + sedikit konteks.
            $q->where(fn ($w) => $w
                ->where('sent_at', '>', $sampai->sent_at)
                ->orWhere(fn ($x) => $x->where('sent_at', $sampai->sent_at)->where('id', '>=', $sampai->id)));
            $pesan = $q->orderByDesc('sent_at')->orderByDesc('id')->get();
        } else {
            $pesan = $q->orderByDesc('sent_at')->orderByDesc('id')->limit(self::PESAN_SEKALI_MUAT + 1)->get();
        }

        if ($sampai) {
            $pesan   = $pesan->reverse()->values();
            $adaLagi = $pesan->isNotEmpty()
                && $percakapan->messages()->where(fn ($q) => $lebihTua($q, $pesan->first()))->exists();
        } else {
            $adaLagi = $pesan->count() > self::PESAN_SEKALI_MUAT;
            $pesan   = $pesan->take(self::PESAN_SEKALI_MUAT)->reverse()->values();
        }

        return ['pesan' => self::pasangPercakapan($pesan, $percakapan), 'ada_lagi' => $adaLagi];
    }

    /** Pesan yang lebih tua dari gelembung teratas — dipanggil saat thread digulir ke atas. */
    public function pesanLama(Request $request, CrmConversation $conversation)
    {
        $milikSini = fn ($id) => $id ? $conversation->messages()->whereKey((int) $id)->first() : null;

        $sebelum = $milikSini($request->input('sebelum'));
        abort_unless($sebelum, 404);

        $sampai = $milikSini($request->input('sampai'));
        // Kutipan yang ternyata LEBIH BARU dari gelembung teratas sudah tampil; abaikan.
        if ($sampai && ($sampai->sent_at > $sebelum->sent_at || ($sampai->sent_at == $sebelum->sent_at && $sampai->id >= $sebelum->id))) {
            $sampai = null;
        }

        $conversation->loadMissing('customer');
        $potongan = $this->potonganPesan($conversation, $sebelum, $sampai);

        return response()->json([
            'html'     => $potongan['pesan']->isEmpty() ? '' : view('erp.crm.inbox._bubbles', ['pesan' => $potongan['pesan']])->render(),
            'ada_lagi' => $potongan['ada_lagi'],
        ]);
    }

    /**
     * Pasang percakapan yang SUDAH dimuat ke tiap gelembung & kutipannya.
     *
     * Tanpa ini `labelPengirim()` (nama di atas gelembung masuk & kotak
     * kutipan) memuat ulang percakapan + pelanggannya satu per satu: chat 355
     * pesan = ±530 kueri dan hampir 1 detik hanya untuk nama yang sama.
     */
    private static function pasangPercakapan(Collection $pesan, CrmConversation $percakapan): Collection
    {
        foreach ($pesan as $m) {
            $m->setRelation('conversation', $percakapan);

            foreach (['dikutipWamid', 'dikutipVendor'] as $rel) {
                $kutip = $m->relationLoaded($rel) ? $m->getRelation($rel) : null;

                if ($kutip && (int) $kutip->conversation_id === (int) $percakapan->id) {
                    $kutip->setRelation('conversation', $percakapan);
                }
            }
        }

        return $pesan;
    }

    private function snippets()
    {
        return CrmTemplate::aktif()
            ->milikSendiri()
            ->orderBy('sort_order')
            ->orderByDesc('used_count')
            ->orderBy('title')
            ->get();
    }

    public function show(Request $request, CrmConversation $conversation)
    {
        /*
         * Coba tautkan ulang saat dibuka. Webhook hanya mencocokkan nomor saat
         * pesan masuk, jadi pelanggan (atau nomor cabangnya) yang dicatat
         * sesudahnya tak pernah ketemu — chatnya tetap Lead tanpa riwayat
         * pesanan, dan Buat SO lalu melahirkan pelanggan kembar.
         */
        if (! $conversation->customer_id && str_starts_with((string) $conversation->channel, 'whatsapp')) {
            if ($customer = app(\App\Modules\CRM\Services\IncomingWebhookService::class)->cocokkanPelanggan($conversation->contact_key)) {
                $conversation->forceFill(['customer_id' => $customer->id])->save();
            }
        }

        if ($pesan = $this->ambilDariMeja($request, $conversation)) {
            // URL dibersihkan dari ?meja= supaya muat ulang tidak mengambil ulang.
            return redirect()->route('crm.inbox.show', $conversation)->with('success', $pesan);
        }

        $conversation->load(['customer', 'owner']);

        /*
         * Membuka thread menandai TERBACA, tapi TIDAK memindahkan antrean.
         * Membaca bukan menjawab — kalau membuka saja sudah menggeser bola ke
         * pelanggan, pekerjaan yang belum dikerjakan akan hilang dari daftar.
         */
        if ($conversation->unread_count > 0) {
            $conversation->forceFill(['unread_count' => 0])->save();
        }

        return view('erp.crm.inbox.workspace', $this->ruangKerja($request, $conversation, $this->modeWaAktif($request)));
    }

    /**
     * PWA CRM (`/cs`) — daftar chat layar penuh di HP.
     *
     * Sengaja duduk di controller ini, bukan di controller PWA sendiri: datanya
     * berasal dari ruangKerja() yang sama, dan menyusunnya ulang di tempat lain
     * berarti dua daftar chat dengan aturan penyaring yang bisa menyimpang
     * diam-diam — persis yang dihindari saat index() & show() disatukan.
     */
    public function pwaDaftar(Request $request)
    {
        return view('cs.chat', $this->ruangKerja($request));
    }

    /** PWA CRM — satu percakapan layar penuh. Kembarannya show() untuk desktop. */
    public function pwaThread(Request $request, CrmConversation $conversation)
    {
        $conversation->load(['customer', 'owner']);

        // Sama seperti show(): membuka menandai TERBACA, tapi tidak memindahkan antrean.
        if ($conversation->unread_count > 0) {
            $conversation->forceFill(['unread_count' => 0])->save();
        }

        return view('cs.thread', $this->ruangKerja($request, $conversation));
    }

    /** Saran AI (CS Shopee / CS WhatsApp) yang berlaku untuk percakapan ini (kotak 💡, dibaca berkala). */
    public function saranAi(CrmConversation $conversation, \App\Modules\CRM\Services\SaranAiService $layanan)
    {
        $s = $layanan->agenUntuk($conversation) ? $layanan->berlaku($conversation) : null;

        return response()->json(['saran' => $s ? [
            'id'        => $s->id,
            'butir'     => $s->butir,
            'teks'      => $s->teks,
            'lempar_ke' => $s->lempar_ke,
            'alasan'    => $s->alasan,
            'abaikan'   => route('crm.inbox.saran-ai.abaikan', [$conversation->id, $s->id]),
            // Pesanan yang disiapkan AI (WA): ringkasan + tombol "Buat pesanan & sisipkan tautan bayar".
            'pesanan'   => $s->pesanan ? $s->pesanan_ringkasan : null,
            'pesanan_url' => $s->pesanan ? route('crm.inbox.saran-ai.pesanan', [$conversation->id, $s->id]) : null,
            // Harga custom hitungan AI: ditahan, admin mengecek angkanya sebelum Pakai.
            'harga_custom' => $s->harga_custom,
        ] : null]);
    }

    /**
     * Mode saran: admin menyetujui pesanan yang disiapkan AI → SO draft + tautan bayar,
     * lalu teks saran + rincian masuk kotak ketik (dikirim admin sendiri). Pagar AI
     * (stok, harga, ongkir, batas total) diperiksa ulang di PesananAiService.
     */
    public function pesananSaranAi(Request $request, CrmConversation $conversation, \App\Modules\CRM\Models\CrmSaranAi $saran, \App\Modules\CRM\Services\PesananAiService $pesanan)
    {
        abort_unless($saran->conversation_id === $conversation->id, 404);
        if ($alasan = $conversation->alasanTakBolehDibalas($request->user())) {
            return response()->json(['success' => false, 'error' => $alasan], 403);
        }

        try {
            $hasil = $pesanan->wujudkan($saran, $request->user()?->id);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'nomor'   => $hasil['so']->order_number,
            'teks'    => trim((string) $saran->teks) . "\n\n" . $hasil['teks'],
        ]);
    }

    public function abaikanSaranAi(Request $request, CrmConversation $conversation, \App\Modules\CRM\Models\CrmSaranAi $saran, \App\Modules\CRM\Services\SaranAiService $layanan)
    {
        abort_unless($saran->conversation_id === $conversation->id, 404);
        $layanan->abaikan($saran, $request->user(), $request->input('catatan'));

        return response()->json(['ok' => true]);
    }

    public function balas(Request $request, CrmConversation $conversation, CrmReplyService $balasan)
    {
        if ($tolak = $this->tolakBalas($request, $conversation)) {
            return $tolak;
        }

        /*
         * Kotak ketik mengirim lewat FormData, dan input berkas yang KOSONG
         * tetap ikut terkirim sebagai entri hampa. Kalau dibiarkan, aturan
         * 'file|image' menolaknya dan balasan teks biasa gagal dengan pesan
         * "data tidak valid" yang tidak menjelaskan apa-apa.
         */
        if ($request->hasFile('gambar')) {
            $berkas = array_values(array_filter(
                (array) $request->file('gambar'),
                fn ($f) => $f !== null && $f->getSize() > 0
            ));

            $berkas ? $request->files->set('gambar', $berkas) : $request->files->remove('gambar');
        }

        $aturan = [
            // Teks boleh kosong ASAL ada gambar — admin sering menempel tangkapan
            // layar tanpa satu kata pun ("ini maksud saya"), dan menuntut teks
            // di situ cuma memaksa mengetik titik.
            'teks'     => 'required_without:gambar|nullable|string|max:4000',
            // wamid Meta panjangnya ~80 karakter; batasnya dilonggarkan supaya
            // kutipan tidak ditolak validasi hanya karena bentuk id berubah.
            'reply_to' => 'nullable|string|max:255',
            // Penanda sekali-kirim dari kotak ketik; lihat penjaga di bawah.
            'kirim_key' => 'nullable|string|max:64',
            // Saran AI yang di-Pakai (kotak 💡); untuk mencatat dipakai/diubah/diabaikan.
            'saran_ai'  => 'nullable|integer',
            'gambar'   => 'nullable|array|max:5',
            /*
             * Semua jenis berkas boleh — WhatsApp memang menerima gambar, video,
             * audio, dan dokumen. Batas ukurannya BERBEDA per jenis, jadi yang
             * diperiksa di sini cuma pagar tertingginya; jenis & batas
             * sesungguhnya diputuskan MediaKind di bawah.
             */
            'gambar.*' => 'file|max:' . (int) (\App\Modules\CRM\Support\MediaKind::batasTertinggi() / 1024),
        ];

        $pesanGalat = [
            'gambar.*.max'  => 'Berkas terlalu besar untuk WhatsApp.',
            'gambar.*.file' => 'Berkas gagal terunggah — coba lampirkan ulang.',
        ];

        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), $aturan, $pesanGalat);

        /*
         * Batas per JENIS diperiksa di sini, bukan lewat aturan tunggal: gambar
         * 5 MB, video/audio 16 MB, dokumen 100 MB. Ditolak sekarang dengan
         * kalimat yang menyebut jenis & batasnya, bukan setelah berkasnya
         * terlanjur terunggah ke vendor lalu ditolak Meta tanpa keterangan.
         */
        $validator->after(function ($v) use ($request) {
            foreach ((array) $request->file('gambar') as $i => $berkas) {
                if (! $berkas) {
                    continue;
                }

                $jenis = \App\Modules\CRM\Support\MediaKind::for($berkas->getClientMimeType());

                if ($berkas->getSize() > $jenis['max_bytes']) {
                    $v->errors()->add(
                        "gambar.{$i}",
                        $berkas->getClientOriginalName() . ' melebihi batas '
                        . \App\Modules\CRM\Support\MediaKind::keterangan($jenis['type']) . '.'
                    );
                }
            }
        });

        if ($validator->fails()) {
            /*
             * Kegagalan unggah nyaris mustahil didiagnosis dari layar: pesannya
             * generik dan berkasnya sudah lenyap. Jadi keadaan berkasnya dicatat
             * apa adanya — nama, ukuran, mime, dan KODE GALAT PHP, yang biasanya
             * justru itu penyebabnya (melebihi batas ini, folder temp tak bisa
             * ditulis, unggahan terpotong).
             */
            Log::warning('[CRM] balasan ditolak validasi', [
                'errors' => $validator->errors()->toArray(),
                'berkas' => collect((array) $request->file('gambar'))->map(fn ($f) => $f ? [
                    'nama'  => $f->getClientOriginalName(),
                    'mime'  => $f->getClientMimeType(),
                    'ukuran' => $f->getSize(),
                    'valid' => $f->isValid(),
                    'kode'  => $f->getError(),
                    'pesan' => $f->getErrorMessage(),
                ] : null)->all(),
            ]);

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'error'   => implode(' ', $validator->errors()->all()),
                    'errors'  => $validator->errors()->toArray(),
                ], 422);
            }

            return back()->withInput()->withErrors($validator);
        }

        $data = $validator->validated();

        /*
         * Penjaga sekali-kirim.
         *
         * Gelembung yang gagal di layar punya tombol "Coba lagi" yang mengulang
         * muatan yang SAMA PERSIS, kuncinya ikut. Itu perlu karena kegagalan
         * yang paling sering justru bukan penolakan vendor, melainkan jawaban
         * yang hilang di jalan — pesannya sendiri sudah telanjur keluar. Tanpa
         * penjaga ini, satu klik "Coba lagi" berarti pelanggan menerima pesan
         * yang sama dua kali, dan itu tidak bisa ditarik kembali.
         *
         * Kuncinya dicatat SESUDAH berhasil, bukan sebelum: kalau dicatat di
         * depan, kegagalan yang sungguhan di sisi vendor ikut terkunci dan
         * "Coba lagi" tak akan pernah bisa berhasil.
         */
        $kunci = isset($data['kirim_key'])
            ? 'crm:kirim:' . $conversation->id . ':' . sha1($data['kirim_key'])
            : null;

        if ($kunci && Cache::has($kunci)) {
            $hasil = ['success' => true];
        } else {
            $hasil = $balasan->balas(
                $conversation,
                (string) ($data['teks'] ?? ''),
                $request->user()?->id,
                $data['reply_to'] ?? null,
                $request->file('gambar', [])
            );

            if ($kunci && $hasil['success']) {
                Cache::put($kunci, true, now()->addMinutes(10));
            }
        }

        if ($hasil['success']) {
            $conversation->catatDibalasOleh($request->user());
            app(\App\Modules\CRM\Services\SaranAiService::class)->catatBalasan(
                $conversation, isset($data['saran_ai']) ? (int) $data['saran_ai'] : null,
                (string) ($data['teks'] ?? ''), $request->user()
            );
        }

        /*
         * Permintaan dari kotak ketik dikirim lewat fetch, jadi jawabannya JSON
         * berisi gelembung siap tempel. Tanpa ini seluruh halaman dimuat ulang
         * tiap kali mengirim — posisi gulir hilang, thread berkedip, dan
         * mengetik cepat jadi menyiksa.
         */
        if ($request->wantsJson()) {
            if (! $hasil['success']) {
                return response()->json(['success' => false, 'error' => $hasil['error']], 422);
            }

            $baru = $conversation->messages()
                ->with(self::MUATAN_GELEMBUNG)
                ->where('id', '>', (int) $request->input('after', 0))
                ->orderBy('sent_at')->orderBy('id')
                ->get();

            return response()->json([
                'success' => true,
                'html'    => view('erp.crm.inbox._bubbles', ['pesan' => $baru])->render(),
                'last_id' => (int) ($baru->max('id') ?: $request->input('after', 0)),
            ]);
        }

        return $hasil['success']
            ? back()->with('success', 'Balasan terkirim.')
            : back()->withInput()->with('error', $hasil['error']);
    }

    /**
     * Cari percakapan tujuan untuk "Teruskan".
     *
     * Jendela 24 jam tiap tujuan ikut dilaporkan supaya yang tertutup bisa
     * ditandai DI DAFTARNYA, bukan setelah admin memilih lalu ditolak. Yang
     * tertutup tetap ditampilkan (kadang justru itu yang dicari, untuk tahu
     * kenapa tidak bisa), tapi tombolnya mati.
     */
    public function cariPercakapan(Request $request)
    {
        $cari    = trim((string) $request->input('q', ''));
        $kecuali = (int) $request->input('kecuali', 0);

        $daftar = CrmConversation::query()
            ->with('customer:id,name')
            // Open maupun Close: sejak ada Close, chat lama hampir semuanya
            // tertutup, padahal tujuan teruskan justru sering pelanggan lama.
            // Percakapan asalnya sendiri tidak boleh jadi tujuan — meneruskan
            // pesan ke chat yang sama cuma menggandakannya di tempat semula.
            ->when($kecuali, fn ($q) => $q->whereKeyNot($kecuali))
            // Chat Shopee belum bisa dikirimi dari ERP (Tahap A, baca saja).
            ->where('channel', '!=', CrmConversation::KANAL_SHOPEE)
            ->when($cari !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('contact_key', 'like', "%{$cari}%")
                ->orWhere('display_name', 'like', "%{$cari}%")
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$cari}%"))))
            ->orderByRaw('COALESCE(last_message_at, created_at) DESC')
            ->limit(20)
            ->get();

        return response()->json([
            'hasil' => $daftar->map(fn (CrmConversation $p) => [
                'id'      => $p->id,
                'nama'    => $p->namaTampil(),
                'nomor'   => $p->contact_key,
                // Thread nomor utama (self-host) tak mengenal jendela 24 jam —
                // sama dengan penjaga di CrmReplyService::pastikanJendela().
                'terbuka' => $p->tanpaJendela() || $p->windowIsOpen(),
            ])->all(),
        ]);
    }

    /**
     * Kontak untuk popup "Mulai Chat": percakapan yang sudah ada DAN pelanggan
     * ERP yang punya nomor.
     *
     * Dua sumber, bukan satu, karena keduanya memang dua keadaan berbeda:
     * pelanggan lama yang jendelanya sudah tutup hidup di crm_conversations,
     * sedangkan yang meninggalkan nomor di toko baru ada di master pelanggan.
     * Menyediakan yang pertama saja memaksa admin mengetik ulang nomor dari
     * layar lain — persis titik paling mudah salah kirim ke orang lain.
     *
     * Deduplikasi memakai nomor yang SUDAH dinormalkan: "0855…" di master dan
     * "62855…" di percakapan adalah orang yang sama, dan menampilkannya dua
     * kali membuat admin menebak mana yang benar.
     */
    public function cariKontak(Request $request)
    {
        $cari = trim((string) $request->input('q', ''));

        /*
         * Mode WhatsApp Web mencari PELANGGAN saja: percakapan ERP di mode itu
         * tidak pernah berisi chat sungguhan, jadi menawarkannya hanya membuat
         * operator bingung memilih antara "kontak CRM" dan "pelanggan" untuk
         * orang yang sama.
         */
        $hanyaPelanggan = $request->input('hanya') === 'pelanggan';

        $percakapan = $hanyaPelanggan ? collect() : CrmConversation::query()
            ->with('customer:id,name')
            // Termasuk yang Close — "pelanggan lama" di atas memang tinggal di sana.
            ->when($cari !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('contact_key', 'like', "%{$cari}%")
                ->orWhere('display_name', 'like', "%{$cari}%")
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$cari}%"))))
            ->orderByRaw('COALESCE(last_message_at, created_at) DESC')
            ->limit(15)
            ->get();

        $hasil  = [];
        $sudah  = [];

        foreach ($percakapan as $p) {
            $sudah[$p->contact_key] = true;

            $hasil[] = [
                'nama'    => $p->namaTampil(),
                'nomor'   => $p->contact_key,
                'sumber'  => 'chat',
                'terbuka' => $p->windowIsOpen(),
            ];
        }

        $pelanggan = Customer::query()
            ->whereNotNull('phone')
            ->where('phone', '!=', '')
            ->when($cari !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('name', 'like', "%{$cari}%")
                ->orWhere('phone', 'like', "%{$cari}%")))
            ->orderBy('name')
            ->limit(15)
            ->get(['id', 'name', 'phone']);

        foreach ($pelanggan as $c) {
            $nomor = PhoneNumber::normalize($c->phone);

            if (! $nomor || isset($sudah[$nomor])) {
                continue;
            }

            $sudah[$nomor] = true;

            $hasil[] = [
                'nama'        => $c->name,
                'nomor'       => $nomor,
                'sumber'      => 'pelanggan',
                'terbuka'     => false,
                'customer_id' => $c->id,
            ];
        }

        return response()->json(['hasil' => array_slice($hasil, 0, 20)]);
    }

    /**
     * Teruskan satu pesan ke percakapan lain.
     *
     * Tujuannya diterima sebagai id percakapan, BUKAN nomor telepon: nomor
     * bebas berarti layar ini diam-diam jadi alat kirim ke nomor mana pun,
     * lengkap dengan seluruh jebakan jendela 24 jam yang sudah dijaga di
     * tempat lain.
     */
    public function teruskan(Request $request, CrmMessage $message, CrmReplyService $balasan)
    {
        $data = $request->validate([
            'tujuan_id' => ['required', 'integer', Rule::exists('crm_conversations', 'id')],
        ], [
            'tujuan_id.required' => 'Pilih dulu percakapan tujuannya.',
        ]);

        $tujuan = CrmConversation::findOrFail($data['tujuan_id']);

        if ($tujuan->is($message->conversation)) {
            return $this->jawabTeruskan($request, false, 'Tidak bisa meneruskan pesan ke percakapan yang sama.');
        }

        if ($alasan = $tujuan->alasanTakBolehDibalas($request->user())) {
            return $this->jawabTeruskan($request, false, 'Chat tujuan: ' . $alasan);
        }

        $hasil = $balasan->teruskan($message, $tujuan, $request->user()?->id);

        if ($hasil['success']) {
            $tujuan->catatDibalasOleh($request->user());
        }

        return $this->jawabTeruskan(
            $request,
            (bool) $hasil['success'],
            $hasil['success']
                ? 'Pesan diteruskan ke ' . $tujuan->namaTampil() . '.'
                : (string) $hasil['error'],
            $tujuan
        );
    }

    private function jawabTeruskan(Request $request, bool $sukses, string $pesan, ?CrmConversation $tujuan = null)
    {
        if ($request->wantsJson()) {
            return response()->json(
                ['success' => $sukses, 'pesan' => $pesan, 'tujuan_url' => $tujuan && $sukses ? route('crm.inbox.show', $tujuan->id) : null],
                $sukses ? 200 : 422
            );
        }

        return back()->with($sukses ? 'success' : 'error', $pesan);
    }

    /**
     * Cari produk untuk panel Produk di rail kanan.
     *
     * Dasarnya SKU GUDANG, bukan produk etalase — pertanyaan yang datang di chat
     * hampir selalu "stoknya ada berapa" dan "harganya berapa", dan dua angka itu
     * hidup di SKU. Halaman etalase-nya ditemukan lewat varian yang menunjuk SKU
     * ini; kalau tidak ada, tautan webnya memang tidak ada dan lebih baik
     * dikatakan begitu daripada mengirim tautan ke halaman 404.
     *
     * `mode` memisahkan dua sub-tab yang memang punya pekerjaan berbeda:
     *  - `web`    : barang yang halaman etalasenya TERBIT — yang dikirim ke
     *               pembeli adalah stok, harga (setelah promo) dan tautannya.
     *  - `custom` : barang buatan (made_to_order). Tidak punya halaman etalase,
     *               harganya sering baru ditetapkan saat ditanya, dan yang
     *               dikirim adalah tautan lapaknya.
     * Tanpa pemisahan ini satu daftar panjang bercampur, dan sub-tab Custom
     * penuh barang ready yang tak akan pernah diedit harganya dari sini.
     */
    public function cariProduk(Request $request, PencarianProdukService $pencarian)
    {
        $cari   = trim((string) $request->input('q', ''));
        $mode   = $request->input('mode') === 'custom' ? 'custom' : 'web';
        $chatId = (int) $request->input('chat', 0);

        /*
         * Pencariannya sendiri pindah ke PencarianProdukService saat agen AI
         * lahir: alat `cari_produk` milik agen membaca sumber yang sama persis.
         * Kalau disalin, stok & diskon dihitung dua kali dengan aturan yang
         * cepat berbeda, dan bedanya baru ketahuan dari pembeli.
         */
        return response()->json($mode === 'custom'
            ? $pencarian->custom($cari, $chatId, segarkanShopee: true, paksa: $request->boolean('segar'))
            : $pencarian->web($cari, $chatId));
    }

    /** Tambah satu tautan luar (Shopee dsb.) pada sebuah SKU. */
    public function tambahTautanProduk(Request $request, Product $product)
    {
        $data = $request->validate([
            'judul' => ['required', 'string', 'max:120'],
            'url'   => ['required', 'url', 'max:500'],
        ]);

        $tautan = $product->links()->create($data + [
            'urutan'     => (int) $product->links()->max('urutan') + 1,
            'created_by' => auth()->id(),
        ]);

        return response()->json([
            'tautan' => ['id' => $tautan->id, 'judul' => $tautan->judul, 'url' => $tautan->url],
        ]);
    }

    /** Ubah judul/alamat satu tautan luar — salah ketik baru ketahuan belakangan. */
    public function ubahTautanProduk(Request $request, ProductLink $link)
    {
        $data = $request->validate([
            'judul' => ['required', 'string', 'max:120'],
            'url'   => ['required', 'url', 'max:500'],
        ]);

        $link->update($data);

        return response()->json([
            'tautan' => ['id' => $link->id, 'judul' => $link->judul, 'url' => $link->url],
        ]);
    }

    /** Hapus satu tautan luar. */
    public function hapusTautanProduk(ProductLink $link)
    {
        $link->delete();

        return response()->json(['ok' => true]);
    }

    /**
     * Ubah harga & berat satu SKU custom dari layar chat, lalu (opsional)
     * dorong ke Jubelio.
     *
     * Kenapa boleh diedit dari sini: barang custom harganya baru lahir saat
     * ditanya. Memaksa admin membuka menu Produk di tab lain berarti ia
     * meninggalkan chat yang sedang berjalan, dan yang terjadi di lapangan
     * adalah harga itu tidak pernah dicatat sama sekali — cuma diketik di
     * WhatsApp lalu hilang.
     *
     * Beratnya ikut karena keduanya selalu berubah bersama: barang yang lebih
     * besar lebih mahal DAN lebih berat, dan berat yang tertinggal salah
     * membuat ongkirnya salah di setiap pesanan berikutnya.
     */
    public function simpanHargaProduk(Request $request, Product $product, JubelioProductSyncService $jubelio)
    {
        $data = $request->validate([
            'harga'         => ['required', 'numeric', 'min:0'],
            'berat'         => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'kirim_jubelio' => ['nullable', 'boolean'],
        ]);

        $harga = (float) $data['harga'];
        $berat = isset($data['berat']) ? (int) $data['berat'] : null;

        /*
         * Harga produk berstok hidup di baris product_prices, bukan di kolom
         * produk — dan observer harga yang menandai "perlu didorong ke Jubelio"
         * memantau baris itu. Menulis ke base_price untuk produk berstok berarti
         * angkanya tersimpan di tempat yang tidak pernah dibaca display_price.
         */
        if (in_array($product->type, ['service', 'non_stock'], true)) {
            $product->forceFill([
                ($product->type === 'service' ? 'base_price' : 'cost_price') => $harga,
            ])->save();
        } else {
            $baris = $product->prices()->orderBy('id')->first();

            $baris
                ? $baris->update(['price' => $harga])
                : ProductPrice::create([
                    'product_id' => $product->id,
                    'unit_name'  => $product->unit ?: 'pcs',
                    'price'      => $harga,
                ]);
        }

        if ($berat !== null) {
            $product->forceFill(['weight_gram' => $berat])->save();
        }

        $product->refresh();

        $catatan = ['Harga & berat tersimpan.'];

        /*
         * Produk yang tak disinkron ke Jubelio (custom CS* — hanya dijual di Shopee)
         * dikirim LANGSUNG ke Shopee: harga, berat, dibaca balik dari Shopee. Jubelio
         * tidak disentuh sama sekali (30 Okt 2026).
         */
        if ($request->boolean('kirim_jubelio') && $this->jalurShopee($product)) {
            $h = app(\App\Modules\Marketplace\Shopee\Services\ShopeeHargaService::class)->kirim($product, $harga);
            $catatan[] = $h['pesan'];

            if ($h['ok']) {
                \App\Modules\Analysis\Models\ProductChannelPrice::updateOrCreate(
                    ['product_id' => $product->id, 'channel' => 'shopee'],
                    ['price' => $harga]
                )->forceFill(['pushed_price' => $harga, 'pushed_at' => now()])->save();
            }
            if ($berat !== null && $berat > 0 && ! $h['tanpa_listing']) {
                $catatan[] = app(\App\Modules\Marketplace\Shopee\Services\ShopeeListingService::class)->kirimBerat($product, $berat)['pesan'];
            }
        } elseif ($request->boolean('kirim_jubelio')) {
            $h = $jubelio->pushPrice($product);

            $catatan[] = match ($h) {
                // Sejak 17 Des 2026 toko marketplace memegang harga khususnya sendiri (harga
                // dasar = harga pembeli langsung, lebih murah) — yang ini tidak ikut berubah.
                'pushed'  => $product->isMadeToOrder()
                    ? 'Harga terkirim ke Jubelio & diteruskan ke marketplace.'
                    : 'Harga dasar (web/ERP) terkirim ke Jubelio. Harga khusus marketplace tidak berubah — '
                        . 'ubah lewat Analisa ▸ Harga Produk ▸ "Terapkan ke marketplace".',
                'skipped' => 'Harga TIDAK dikirim ke Jubelio — lihat Riwayat Sinkron.',
                default   => 'Harga GAGAL dikirim ke Jubelio — lihat Riwayat Sinkron.',
            };

            if ($h !== 'failed') {
                $product->forceFill(['jubelio_price_pending' => false])->save();
            }

            /*
             * Produk CUSTOM dijual di Shopee sebagai "wadah bayar" (tautan Kirim
             * Shopee), dan toko Shopee-nya memegang HARGA KHUSUS yang menimpa harga
             * default — jadi mengirim harga default saja tak mengubah apa pun di
             * lapak (14 Okt 2026: CS1 default 615rb, Shopee tetap 5jt). Harga dari
             * CRM ditulis juga ke harga khusus Shopee. Hanya Shopee, hanya custom:
             * produk lain sengaja boleh berharga Shopee beda (potongannya beda).
             */
            if ($h === 'pushed' && $product->isMadeToOrder()) {
                $catatan[] = $this->kirimHargaShopeeCustom($product, $harga);
            }

            if ($berat !== null && $berat > 0) {
                $b = $jubelio->pushWeight($product, $berat);
                $catatan[] = $b['ok'] ? 'Berat terkirim ke Jubelio.' : ('Berat: ' . $b['message']);
            }
        }

        return response()->json([
            'ok'    => true,
            'pesan' => implode(' ', $catatan),
            'harga' => (float) $product->display_price,
            'berat' => (int) ($product->weight_gram ?? 0),
        ]);
    }

    /**
     * Tulis harga produk custom ke harga KHUSUS toko Shopee di Jubelio (lalu
     * diteruskan ke lapak), dan catat di Analisa ▸ Harga supaya halaman itu
     * tidak menampilkan harga Shopee basi.
     */
    private function kirimHargaShopeeCustom(Product $product, float $harga): string
    {
        $shopee = app(\App\Modules\Analysis\Services\ChannelPricingService::class)->channel('shopee');

        if (! $shopee || empty($shopee['store_ids'])) {
            return 'Harga khusus Shopee tidak dikirim: toko Shopee belum dipetakan di Pengaturan Jubelio.';
        }

        $hasil = app(\App\Modules\Marketplace\Jubelio\Services\JubelioProductSyncService::class)
            ->pushStorePrice($product, $shopee['store_ids'], $harga);

        if (! $hasil['ok']) {
            return 'Harga khusus Shopee GAGAL dikirim: ' . $hasil['message'];
        }

        \App\Modules\Analysis\Models\ProductChannelPrice::updateOrCreate(
            ['product_id' => $product->id, 'channel' => 'shopee'],
            ['price' => $harga]
        )->forceFill(['pushed_price' => $harga, 'pushed_at' => now()])->save();

        return 'Harga Shopee ikut diganti.';
    }

    /**
     * Setel stok sebuah produk DI JUBELIO dari layar chat.
     *
     * Stok ERP TIDAK disentuh, dan itu bukan kelalaian melainkan intinya.
     * Barang custom belum ada wujudnya sampai dipesan — SKU-nya cuma wadah —
     * jadi angka yang diketik di sini adalah "berapa yang sanggup dikerjakan",
     * bukan "berapa yang ada di rak". Menuliskannya ke stok ERP berarti
     * mengarang persediaan, dan HPP serta laporan ikut karangan.
     */
    /**
     * Setel stok listing Shopee LANGSUNG — untuk produk yang tak disinkron ke Jubelio
     * (custom CS*). Sama seperti stok Jubelio: stok ERP tidak disentuh.
     */
    public function simpanStokShopee(Request $request, Product $product)
    {
        $data = $request->validate([
            'stok' => ['required', 'integer', 'min:0', 'max:1000000'],
        ]);

        abort_unless($this->jalurShopee($product), 422, 'Produk ini stoknya dipegang Jubelio — kirim lewat Jubelio.');

        $hasil = app(\App\Modules\Marketplace\Shopee\Services\ShopeeListingService::class)->kirimStok($product, (int) $data['stok']);

        return response()->json(['ok' => $hasil['ok'], 'pesan' => $hasil['pesan']], $hasil['ok'] ? 200 : 422);
    }

    /** Minimal beli listing Shopee produk custom (owner 10 Des 2026). */
    public function simpanMinBeliShopee(Request $request, Product $product)
    {
        $data = $request->validate([
            'min_beli' => ['required', 'integer', 'min:1', 'max:1000'],
        ]);

        abort_unless($this->jalurShopee($product), 422, 'Produk ini dipegang Jubelio — atur minimal beli di Seller Centre.');

        $hasil = app(\App\Modules\Marketplace\Shopee\Services\ShopeeListingService::class)->kirimMinBeli($product, (int) $data['min_beli']);

        return response()->json(['ok' => $hasil['ok'], 'pesan' => $hasil['pesan']], $hasil['ok'] ? 200 : 422);
    }

    /** Produk custom yang hanya dijual di Shopee: tidak disinkron ke Jubelio. */
    private function jalurShopee(Product $product): bool
    {
        return ! $product->sync_to_jubelio;
    }

    public function simpanStokJubelio(Request $request, Product $product, JubelioStockSyncService $stok)
    {
        $data = $request->validate([
            'stok' => ['required', 'numeric', 'min:0', 'max:1000000'],
        ]);

        $hasil = $stok->setStokManual($product, (float) $data['stok']);

        return response()->json(
            ['ok' => $hasil['ok'], 'pesan' => $hasil['message']],
            $hasil['ok'] ? 200 : 422
        );
    }

    /**
     * Kirim PANCINGAN: template bertombol yang membuka kembali jendela 24 jam.
     *
     * Satu-satunya jalan keluar dari kebuntuan yang paling sering terjadi di
     * layar ini — pembahasan yang belum kelar bertemu hari libur, jendelanya
     * habis, dan Senin pagi tak satu kalimat pun bisa dikirim sampai pelanggan
     * kebetulan menyapa duluan. Berbayar, jadi tombolnya sengaja hanya muncul
     * di keadaan yang memang membutuhkannya (lihat kirimPancingan()).
     */
    public function pancingan(Request $request, CrmConversation $conversation, CrmReplyService $balasan)
    {
        if ($tolak = $this->tolakBalas($request, $conversation)) {
            return $tolak;
        }

        $hasil = $balasan->kirimPancingan($conversation, $request->user()?->id);

        return back()->with(
            $hasil['success'] ? 'success' : 'error',
            $hasil['success']
                ? 'Pancingan terkirim. Begitu ' . $conversation->namaTampil()
                  . ' menekan tombolnya, jendela 24 jam terbuka lagi dan chat bisa dilanjutkan seperti biasa.'
                : $hasil['error']
        );
    }

    /**
     * Tandai chat ini sudah dibaca di HP CS.
     *
     * Dipisah jadi tombolnya sendiri, tidak ditumpangkan ke aksi "buka thread",
     * karena akibatnya sampai ke PELANGGAN: centang biru. Chat yang cuma
     * dilirik di ERP tidak boleh terbaca sebagai "sudah dilihat" — "dibaca tapi
     * didiamkan" terasa lebih buruk daripada "belum dibaca".
     */
    public function tandaiDibaca(Request $request, CrmConversation $conversation, CrmReplyService $balasan)
    {
        $hasil = $balasan->tandaiDibaca($conversation);

        return back()->with(
            $hasil['success'] ? 'success' : 'error',
            $hasil['success']
                ? 'Chat ' . $conversation->namaTampil() . ' ditandai sudah dibaca — '
                    . ($conversation->shopee() ? 'tanda belum dibacanya hilang di Seller Centre.' : 'notifikasinya hilang dari HP CS.')
                : $hasil['error']
        );
    }

    /**
     * Kirim FOTO produk berikut captionnya — bukan sekadar tautannya.
     *
     * WhatsApp tidak selalu memunculkan pratinjau untuk tautan yang dikirim;
     * kalau pengambil pratinjaunya gagal membuka halaman etalase, yang sampai
     * ke pembeli hanya sebaris URL telanjang. Mengirim fotonya sendiri membuat
     * pratinjau itu jadi urusan kita, bukan urusan pengambil halaman milik
     * orang lain.
     */
    public function kirimFotoProduk(Request $request, CrmConversation $conversation, CrmReplyService $balasan)
    {
        $data = $request->validate([
            'foto'    => ['required', 'url', 'max:1000'],
            'caption' => ['nullable', 'string', 'max:1024'],
        ]);

        if ($alasan = $conversation->alasanTakBolehDibalas($request->user())) {
            return response()->json(['success' => false, 'error' => $alasan], 403);
        }

        $hasil = $balasan->kirimFoto(
            $conversation,
            $data['foto'],
            (string) ($data['caption'] ?? ''),
            $request->user()?->id
        );

        if (! $hasil['success']) {
            return response()->json(['success' => false, 'error' => $hasil['error']], 422);
        }

        $conversation->catatDibalasOleh($request->user());

        $baru = $conversation->messages()
            ->with(self::MUATAN_GELEMBUNG)
            ->where('id', '>', (int) $request->input('after', 0))
            ->orderBy('sent_at')->orderBy('id')
            ->get();

        return response()->json([
            'success' => true,
            'html'    => view('erp.crm.inbox._bubbles', ['pesan' => $baru])->render(),
            'last_id' => (int) ($baru->max('id') ?: $request->input('after', 0)),
        ]);
    }

    /* ------------------------------------------------------ titipan stok */

    /**
     * Tandai sebuah SKU: "kabari pelanggan ini kalau stoknya sudah ada".
     *
     * Ditempel ke PERCAKAPAN, bukan ke pelanggan master: yang menitipkan
     * sering belum pernah jadi pelanggan — ia baru bertanya. Memaksa ada
     * record pelanggan lebih dulu berarti janjinya tidak bisa dicatat justru
     * pada saat paling sering diucapkan.
     */
    public function tandaiTitipanStok(Request $request, CrmConversation $conversation, StockWatchService $titipan)
    {
        $data = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'qty'        => ['nullable', 'numeric', 'min:1', 'max:100000'],
        ]);

        $product = Product::findOrFail($data['product_id']);

        $watch = $titipan->tandai(
            $conversation,
            $product,
            (float) ($data['qty'] ?? 1),
            $request->user()?->id
        );

        /*
         * Diperiksa SEKARANG JUGA. Stoknya bisa saja sudah ada — barang masuk
         * kemarin, pelanggannya belum sempat dikabari. Menunggu perubahan stok
         * berikutnya berarti titipan itu menggantung sampai ada pergerakan yang
         * mungkin baru datang minggu depan.
         */
        $hasil = $titipan->periksa([$product->id]);

        return response()->json([
            'ok'       => true,
            'ditandai' => $hasil['dikabari'] === 0,
            'pesan'    => $hasil['dikabari'] > 0
                ? 'Stoknya ternyata sudah ada — kabar langsung diantrekan untuk pelanggan ini.'
                : 'Ditandai. Pelanggan akan dikabari begitu stoknya masuk.',
            'watch_id' => $watch->id,
        ]);
    }

    /** Batalkan titipan tanpa mengabari (salah tandai, atau pelanggan berubah pikiran). */
    public function hapusTitipanStok(CrmStockWatch $watch, StockWatchService $titipan)
    {
        $titipan->batalkan($watch);

        return response()->json(['ok' => true]);
    }

    /** Titipan yang masih aktif untuk satu percakapan — dipakai panel Produk. */
    public function daftarTitipanStok(CrmConversation $conversation, StockWatchService $titipan)
    {
        return response()->json([
            'titipan' => $titipan->untukPercakapan($conversation)->map(fn ($w) => [
                'id'         => $w->id,
                'product_id' => $w->product_id,
                'nama'       => $w->product?->name,
                'sku'        => $w->product?->sku,
                'qty'        => (float) $w->qty,
            ])->values(),
        ]);
    }

    /* --------------------------------------------------- tautan marketplace */

    /**
     * Daftar tautan marketplace yang berdiri sendiri (nama diketik manual).
     *
     * Sengaja TIDAK menempel ke SKU: yang dijual di lapak sering bukan satu SKU
     * gudang — paket bundling, listing lama yang namanya sudah dikenal pembeli,
     * barang titipan. Memaksanya punya SKU berarti mengarang produk ERP hanya
     * demi tempat menyimpan sebuah alamat, dan produk karangan itu ikut bocor ke
     * laporan stok.
     */
    public function daftarTautanPasar(Request $request)
    {
        $cari = trim((string) $request->input('q', ''));

        // Chat Shopee hanya ditawari link Shopee: link lapak lain di chat Shopee
        // melanggar kebijakan Shopee dan memancing pembeli keluar dari tokonya.
        // Chat WhatsApp ditawari semuanya.
        $chat = $request->filled('chat') ? CrmConversation::find($request->integer('chat')) : null;
        $hanyaShopee = (bool) $chat?->shopee();

        $katalog = $this->katalogShopee($chat);
        // Penyaringan di sini, bukan di SQL: kartu harus tetap membawa SEMUA SKU & rentang
        // harga listingnya walau yang dicari cuma cocok dengan satu varian.
        $cocok = fn (array $t) => $cari === '' || mb_stripos($t['nama'], $cari) !== false
            || collect($t['sku'])->contains(fn ($s) => mb_stripos($s, $cari) !== false);

        $manual = CrmMarketplaceLink::query()
            ->orderBy('urutan')->orderBy('id')
            ->limit(200)
            ->get(['id', 'nama', 'url'])
            ->map(fn ($t) => self::barisManual($t) + ['sku' => $katalog->get(self::itemIdShopee($t->url))['sku'] ?? []])
            ->filter($cocok)
            ->when($hanyaShopee, fn ($c) => $c->where('lapak', 'Shopee'))
            ->values();

        // Listing yang sudah diketik manual tidak diulang dari katalog: nama
        // ketikan tim biasanya nama yang memang dikenal pembeli.
        $sudahAda = $manual->map(fn ($t) => self::itemIdShopee($t['url']))->filter()->all();

        $shopee = $katalog
            ->filter(fn ($t) => $t['aktif'] && $cocok($t))
            ->reject(fn ($t) => in_array($t['item_id'], $sudahAda, true))
            ->sortBy('nama', SORT_NATURAL | SORT_FLAG_CASE)
            ->take(200)
            ->map(fn ($t) => collect($t)->except('aktif')->all())
            ->values();

        return response()->json([
            'tautan'       => $manual->concat($shopee)->values(),
            'hanya_shopee' => $hanyaShopee,
        ]);
    }

    /**
     * Listing Shopee dari katalog Peta SKU — satu kartu per LISTING, bukan per varian,
     * karena yang dikirim ke pembeli adalah halaman listingnya. Yang tak aktif ikut
     * (aktif=false) supaya link ketikan ke listing itu tetap bisa menyebut SKU-nya.
     *
     * @return Collection<int, array> per item_id
     */
    private function katalogShopee(?CrmConversation $chat): Collection
    {
        $shop = $chat?->shopee()
            ? ShopeeShop::where('shop_id', (int) $chat->business_number_id)->latest('terhubung_at')->first()
            : null;
        $shop ??= ShopeeShop::aktif();

        if (! $shop) {
            return collect();
        }

        $produk = app(\App\Modules\CRM\Services\ProdukDibahasService::class);

        return ShopeeItem::query()
            ->where('env', $shop->env)->where('shop_id', $shop->shop_id)
            ->orderBy('model_id')
            ->get(['item_id', 'nama', 'harga', 'status', 'item_sku', 'model_sku'])
            ->groupBy('item_id')
            ->map(function ($semua, $itemId) use ($shop, $produk) {
                $aktif  = $semua->where('status', 'NORMAL');
                $varian = $aktif->isNotEmpty() ? $aktif : $semua;

                return [
                    'id'         => 'sp-' . $itemId,
                    'item_id'    => (int) $itemId,
                    'nama'       => $varian->first()->nama,
                    'url'        => "https://shopee.co.id/product/{$shop->shop_id}/{$itemId}",
                    'sumber'     => 'shopee',
                    'lapak'      => 'Shopee',
                    'harga_min'  => $varian->min(fn ($v) => (float) $v->harga) ?: null,
                    'harga_maks' => $varian->max(fn ($v) => (float) $v->harga) ?: null,
                    'sku'        => $produk->daftarSku($varian),
                    'aktif'      => $aktif->isNotEmpty(),
                ];
            });
    }

    private static function barisManual(CrmMarketplaceLink $t): array
    {
        return [
            'id' => $t->id, 'nama' => $t->nama, 'url' => $t->url,
            'sumber' => 'manual', 'lapak' => self::lapakDariUrl($t->url),
        ];
    }

    private static function lapakDariUrl(string $url): ?string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return match (true) {
            str_contains($host, 'shopee') || str_contains($host, 'shp.ee') => 'Shopee',
            str_contains($host, 'tokopedia') => 'Tokopedia',
            str_contains($host, 'tiktok') => 'TikTok',
            str_contains($host, 'lazada') => 'Lazada',
            default => null,
        };
    }

    /** item_id dari link listing Shopee: /product/<shop>/<item> atau …-i.<shop>.<item>. */
    private static function itemIdShopee(string $url): ?int
    {
        return preg_match('~(?:/product/\d+/|-i\.\d+\.)(\d+)~', $url, $m) ? (int) $m[1] : null;
    }

    public function simpanTautanPasar(Request $request)
    {
        $data = $request->validate([
            'nama' => ['required', 'string', 'max:160'],
            'url'  => ['required', 'url', 'max:500'],
        ]);

        $tautan = CrmMarketplaceLink::create($data + [
            'urutan'     => (int) CrmMarketplaceLink::max('urutan') + 1,
            'created_by' => auth()->id(),
        ]);

        return response()->json(['tautan' => self::barisManual($tautan)]);
    }

    public function ubahTautanPasar(Request $request, CrmMarketplaceLink $tautan)
    {
        $data = $request->validate([
            'nama' => ['required', 'string', 'max:160'],
            'url'  => ['required', 'url', 'max:500'],
        ]);

        $tautan->update($data);

        return response()->json(['tautan' => self::barisManual($tautan)]);
    }

    public function hapusTautanPasar(CrmMarketplaceLink $tautan)
    {
        $tautan->delete();

        return response()->json(['ok' => true]);
    }

    /**
     * Sajikan satu lampiran KELUAR lewat tautan bertanda tangan — TANPA login.
     *
     * Ada karena Meta harus mengambil sendiri berkas yang kita kirim; vendor
     * hanya menerima `media_url`, bukan berkas yang diunggah. Tiga pagarnya:
     *
     *  1. Tanda tangan (middleware `signed`) — alamatnya tak bisa ditebak
     *     maupun diubah, dan mati sendiri setelah beberapa menit.
     *  2. HANYA arah KELUAR. Berkas kiriman PELANGGAN tak pernah bisa diambil
     *     lewat rute ini, bahkan dengan tanda tangan yang sah — itu batas yang
     *     memisahkan "berkas yang memang sedang kami kirim" dari "seluruh isi
     *     lampiran pelanggan".
     *  3. Berkas yang sudah disapu masa simpan menjawab 410, bukan 404 kosong.
     */
    public function mediaPublik(CrmAttachment $attachment)
    {
        abort_unless($attachment->message?->direction === CrmMessage::KELUAR, 404);

        if ($attachment->sudahDisapu()) {
            abort(410, 'Lampiran sudah dihapus otomatis (lewat masa simpan).');
        }

        abort_unless($attachment->tersimpanAman(), 404);

        return Storage::disk($attachment->disk)->response(
            $attachment->path,
            $attachment->original_name,
            ['Content-Type' => $attachment->mime ?: 'application/octet-stream']
        );
    }

    /**
     * Unduh lampiran yang masih tertunda, sekarang juga.
     *
     * Pengunduhnya memang berjalan lewat penjadwal (sengaja: mengunduh di dalam
     * permintaan webhook membuat vendor menunggu, mengulang, lalu mematikan
     * endpoint). Tapi penjadwal bisa mati — di lokal ia bahkan tak pernah hidup —
     * dan tanpa tombol ini gejalanya adalah lampiran yang menggantung selamanya
     * dengan tulisan "menunggu diunduh" tanpa ada yang bisa dilakukan admin.
     */
    public function unduhLampiran(\App\Modules\CRM\Services\CrmMediaStore $media)
    {
        $tertunda = CrmAttachment::belumTerunduh()->orderByDesc('id')->limit(50)->get();

        if ($tertunda->isEmpty()) {
            return back()->with('success', 'Tidak ada lampiran yang menunggu diunduh.');
        }

        $berhasil = $tertunda->filter(fn (CrmAttachment $l) => $media->unduh($l))->count();
        $gagal    = $tertunda->count() - $berhasil;

        return back()->with(
            $gagal ? 'error' : 'success',
            "{$berhasil} lampiran tersimpan" . ($gagal ? ", {$gagal} gagal — alasannya tertulis di tiap lampiran." : '.')
        );
    }

    /**
     * Tombol "Unduh sekarang" di gelembung lampiran: unduh SATU lampiran ini
     * tanpa menunggu giliran penjadwal. Yang pernah gagal ikut dicoba ulang —
     * yang menekan tombol sedang melihatnya, jadi URL mati pun langsung ketahuan.
     */
    public function unduhSatuLampiran(\App\Modules\CRM\Services\CrmMediaStore $media, CrmAttachment $attachment)
    {
        if ($attachment->sudahDisapu()) {
            return back()->with('error', 'Lampiran ini sudah dihapus otomatis (lewat masa simpan).');
        }

        if ($attachment->download_error) {
            $attachment->forceFill(['download_error' => null])->save();
        }

        return $media->unduh($attachment)
            ? back()
            : back()->with('error', 'Lampiran gagal diunduh: ' . ($attachment->fresh()->download_error ?: 'sebab tidak diketahui.'));
    }

    /** Simpan template baru lewat jalur pintas (CRUD penuhnya di layar Template Pesan). */
    public function simpanTemplateCepat(Request $request)
    {
        $data = $request->validate([
            'title'    => 'required|string|max:120',
            'body'     => 'required|string|max:2000',
            'category' => 'nullable|string|max:60',
        ]);

        CrmTemplate::create($data + ['created_by' => $request->user()?->id]);

        return back()->with('success', 'Template disimpan.');
    }

    /**
     * Hapus template lewat jalur pintas.
     *
     * Yang sudah didaftarkan ke Meta DITOLAK di sini: menghapus barisnya tidak
     * menghapus templatenya di Meta, dan namanya tetap terpakai di sana — yang
     * tersisa cuma template yang hidup tapi tak bisa lagi dipilih dari mana pun.
     */
    public function hapusTemplateCepat(CrmTemplate $template)
    {
        if ($template->keMeta()) {
            return back()->with('error',
                'Template "' . $template->title . '" sudah didaftarkan ke Meta — hapus lewat layar Template Pesan.');
        }

        $template->delete();

        return back()->with('success', 'Template dihapus.');
    }

    /**
     * Pesan yang lahir SESUDAH id tertentu — dipanggil berkala oleh thread.
     *
     * Dibuat sesederhana mungkin (kirim id terakhir, terima gelembung siap
     * tempel) karena inilah satu-satunya bagian yang jalan terus-menerus:
     * apa pun yang mahal di sini akan dikerjakan ratusan kali sejam.
     */
    public function pesanBaru(Request $request, CrmConversation $conversation)
    {
        $setelah = (int) $request->input('after', 0);

        $baru = $conversation->messages()
            ->with(self::MUATAN_GELEMBUNG)
            ->where('id', '>', $setelah)
            ->orderBy('sent_at')->orderBy('id')
            ->get();

        $conversation->loadMissing('customer');
        self::pasangPercakapan($baru, $conversation);

        // Pesan yang sudah tampil di layar admin sama saja dengan sudah dibaca;
        // membiarkan penghitung menumpuk membuat lencana "baru" berbohong.
        if ($baru->isNotEmpty() && $conversation->unread_count > 0) {
            $conversation->forceFill(['unread_count' => 0])->save();
        }

        return response()->json([
            'html'    => $baru->isEmpty() ? '' : view('erp.crm.inbox._bubbles', ['pesan' => $baru])->render(),
            'last_id' => (int) ($baru->max('id') ?: $setelah),
            'window_open' => $conversation->windowIsOpen(),
            'centang' => $this->centangTerakhir($conversation),
            // Hanya saat kartu produk baru masuk: tulisan "Dibahas" di atas kotak balasan berganti.
            'produk_dibahas' => $baru->contains(fn ($m) => app(\App\Modules\CRM\Services\ProdukDibahasService::class)->kartuProduk($m->raw))
                ? view('erp.crm.inbox._produk_dibahas', ['percakapan' => $conversation])->render()
                : null,
        ]);
    }

    /**
     * Kolom kiri yang sudah digambar ulang — dipanggil berkala oleh workspace.
     *
     * Thread yang sedang terbuka sudah menarik pesannya sendiri, tapi DAFTAR-nya
     * tidak pernah bergerak: chat lain yang baru masuk, urutan yang berubah,
     * dan lencana belum-dibaca semuanya menunggu orang menekan muat ulang. Di
     * layar yang dipakai seperti aplikasi chat, diamnya daftar terbaca persis
     * seperti tidak ada pesan yang datang.
     *
     * Dibandingkan lewat SIDIK JARI, bukan dikirim mentah tiap kali: kolom ini
     * jauh lebih besar dari satu gelembung, dan sebagian besar putaran tidak
     * membawa perubahan apa pun. Yang berubah cuma beberapa kali sehari.
     */
    public function daftarSegar(Request $request)
    {
        $terpilih = ($id = (int) $request->input('terpilih')) > 0
            ? CrmConversation::find($id)
            : null;

        $data  = $this->dataDaftar($request, $terpilih);
        $sidik = $data['sidikDaftar'];

        if ($sidik === (string) $request->input('sidik')) {
            return response()->json(['sama' => true, 'sidik' => $sidik]);
        }

        /*
         * Daftar ini dipakai DUA aplikasi, dan HTML pengganti harus tahu ia
         * untuk yang mana.
         *
         * Tanpa `aplikasi=cs`, baris hasil penyegaran di PWA akan menunjuk
         * `/erp/crm/{id}` — satu ketukan melempar CS keluar dari aplikasinya ke
         * layar tiga kolom yang tidak muat di HP, dan untuk akun chat-saja
         * halaman itu malah ditolak.
         *
         * `tumbuhOtomatis` juga WAJIB ikut: ia yang menggambar penanda ujung
         * daftar. Tanpanya, penggulir-otomatis mati diam-diam sesudah
         * penyegaran pertama — daftar berhenti memanjang dan satu-satunya jalan
         * tersisa tombol "Muat lagi".
         */
        $pwa = $request->input('aplikasi') === 'cs';

        /*
         * `basisFilter` WAJIB ikut, dan ini yang paling mudah terlewat.
         *
         * Tautan chip penyaring dirangkai dari alamat LAYAR. Kalau tidak
         * diserahkan, partialnya jatuh ke url()->current() — yang di sini
         * adalah endpoint JSON ini sendiri. Akibatnya muncul BELAKANGAN dan
         * karena itu menipu: halaman yang baru dimuat semuanya benar, lalu
         * sesudah penyegaran pertama setiap chip di kolom kiri membuka
         * halaman teks mentah berisi JSON.
         */
        $html = view('erp.crm.inbox._daftar', $data + [
            'tumbuhOtomatis' => true,
            'rutaChat'       => $pwa ? 'cs.thread' : 'crm.inbox.show',
            'basisFilter'    => $pwa
                ? route('cs.chat')
                : ($terpilih ? route('crm.inbox.show', $terpilih) : route('crm.inbox.index')),
        ] + ($pwa ? ['gayaWadah' => 'bg-white'] : []))->render();

        return response()->json([
            'sama'  => false,
            'sidik' => $sidik,
            'html'  => $html,
        ]);
    }

    /**
     * Sidik jari daftar — dihitung dari DATA, bukan dari HTML hasil render.
     *
     * Menyidik HTML-nya terdengar lebih sederhana dan memang sempat dipakai,
     * tapi kolom ini memuat waktu relatif ("2 menit yang lalu") yang berubah
     * tiap detik: sidiknya lalu tidak pernah sama dua kali, dan daftar ditukar
     * di setiap putaran — persis beban yang hendak dihindari, ditambah menu
     * titik-tiga yang tertutup sendiri tiap 8 detik.
     *
     * Yang dimasukkan hanya yang benar-benar mengubah tampilan satu baris.
     * `windowIsOpen()` ikut sebagai HASILnya (bukan tanggal kedaluwarsanya)
     * supaya label "jendela tutup" yang menyala karena waktu lewat tetap
     * terkejar.
     */
    private function sidikDaftar(array $data): string
    {
        $baris = $data['percakapan']->getCollection()->map(fn ($p) => implode('|', [
            $p->id,
            $p->last_message_at?->getTimestamp(),
            $p->unread_count,
            $p->menunggu_admin_at?->getTimestamp(),
            $p->queue_state,
            $p->status,
            $p->owner_user_id,
            $p->customer_id,
            $p->display_name,
            $p->name_source,
            $p->customer?->name,
            $p->owner?->name,
            $p->windowIsOpen() ? 1 : 0,
            // Cuplikan ikut disidik lewat id pesan terakhirnya: pesan baru di
            // chat yang tanggalnya kebetulan sama tetap mengubah tampilan baris.
            $p->pesanTerakhir?->id,
        ]))->implode("
");

        return sha1(implode('#', [
            $baris,
            $data['percakapan']->currentPage(),
            $data['percakapan']->total(),
            $data['jumlahSemua'],
            $data['jumlahBelumDibaca'],
            $data['jumlahMenungguAdmin'],
            $data['belumDioper'],
            $data['belumDibacaSaya'],
            json_encode($data['belumDibacaPerPemilik']),
            json_encode($data['jumlah']),
            $data['terpilih']?->id,
        ]));
    }

    /**
     * Status centang pesan keluar terbaru, buat dinaikkan di layar tanpa
     * menggambar ulang gelembungnya.
     *
     * Ikut menumpang polling yang sudah ada, bukan permintaan sendiri: status
     * 'delivered'/'read' datang BERMENIT setelah pesannya dikirim, jadi tak
     * mungkin ikut jawaban kirim, dan menambah satu polling lagi berarti
     * menggandakan lalu lintas yang jalan terus-menerus.
     *
     * Dibatasi 30 terakhir — pesan lama statusnya sudah lama diam, dan yang
     * terlihat di layar toh cuma bagian bawah thread.
     */
    private function centangTerakhir(CrmConversation $conversation): array
    {
        return $conversation->messages()
            ->where('direction', CrmMessage::KELUAR)
            ->orderByDesc('id')
            ->limit(30)
            ->get(['id', 'direction', 'status'])
            ->mapWithKeys(fn (CrmMessage $m) => [$m->id => $m->centang()])
            ->reject(fn (string $c) => $c === 'tidak')
            ->all();
    }

    /**
     * Pesanan WA/web yang punya halaman lacak. Ambil di toko ikut (25 Nov 2026): halamannya
     * tetap berguna untuk memantau progres produksi & mengunduh nota, walau tanpa resi.
     */
    private function bisaDilacak(SalesOrder $so): bool
    {
        return $so->status !== 'draft'
            && ! $so->dibatalkan()
            && ! $so->customer?->is_marketplace;
    }

    /**
     * Kalimat berisi tautan lacak pesanan, untuk DISISIPKAN ke kotak balasan.
     *
     * Disisipkan, bukan langsung dikirim — sama seperti "Rincian": tautan
     * lacak hampir selalu menjawab "sudah sampai mana", yang perlu pengantar.
     * Token publiknya baru dibuat di sini (ensurePublicToken), saat memang
     * ada yang hendak membagikannya.
     */
    public function lacakPesanan(CrmConversation $conversation, SalesOrder $order)
    {
        // Pesanan milik pelanggan LAIN tidak boleh bocor lewat chat ini.
        abort_unless($this->pesananMilikChat($conversation, $order), 404);

        if (! $this->bisaDilacak($order->loadMissing('customer:id,is_marketplace'))) {
            return response()->json(['error' => 'Pesanan ini tidak punya halaman lacak (draft, ambil di toko, atau marketplace).'], 422);
        }

        $order->ensurePublicToken();

        return response()->json([
            'teks' => 'Pesanan ' . $order->order_number . ' bisa dipantau di sini kak: ' . $order->publicTrackUrl(),
        ]);
    }

    /**
     * Rincian pesanan siap kirim: daftar barang, ongkir, total, plus tautan bayar.
     *
     * Kalimat pembayarannya diambil dari PaymentLinkService — sumber yang sama
     * dengan modal "Link Bayar" di halaman SO. Menulis versi sendiri di sini
     * berarti ada dua tempat yang masing-masing berjanji kepada pelanggan soal
     * masa berlaku tautan, dan keduanya akan cepat berbeda isi.
     */
    /**
     * Kirim faktur pesanan sebagai GAMBAR ke chat ini.
     *
     * Chat Shopee tak bisa menerima PDF dan memblokir nomor telepon / alamat web,
     * jadi di sana notanya dicetak tanpa baris kontak toko. Faktur yang dikirim
     * hanya yang sudah POSTED — draft belum jadi tagihan bagi pembeli.
     */
    public function notaPesanan(
        Request $request,
        CrmConversation $conversation,
        SalesOrder $order,
        CrmReplyService $balasan,
        \App\Modules\CRM\Services\NotaGambarService $nota
    ) {
        $data = $request->validate(['nama' => ['nullable', 'string', 'max:120']]);

        // Pesanan milik pelanggan LAIN tidak boleh bocor lewat chat ini.
        abort_unless($this->pesananMilikChat($conversation, $order), 404);

        if ($alasan = $conversation->alasanTakBolehDibalas($request->user())) {
            return response()->json(['success' => false, 'error' => $alasan], 403);
        }

        $faktur = $order->invoices()->where('status', 'posted')->latest('id')->first();
        if (! $faktur) {
            return response()->json(['success' => false, 'error' => 'Faktur pesanan ini belum terbit (belum posted).'], 422);
        }

        try {
            $gambar = $nota->render($faktur, $conversation->shopee(), $data['nama'] ?? null);
        } catch (\Throwable $e) {
            Log::warning('Nota gambar gagal dibuat', ['invoice' => $faktur->id, 'error' => $e->getMessage()]);

            return response()->json(['success' => false, 'error' => 'Gambar nota gagal dibuat — coba lagi.'], 500);
        }

        try {
            $hasil = $balasan->balas($conversation, '', $request->user()?->id, null, [$gambar]);
        } finally {
            @unlink($gambar->getPathname());
        }

        if (! $hasil['success']) {
            return response()->json(['success' => false, 'error' => $hasil['error']], 422);
        }

        $conversation->catatDibalasOleh($request->user());

        $baru = $conversation->messages()
            ->with(self::MUATAN_GELEMBUNG)
            ->where('id', '>', (int) $request->input('after', 0))
            ->orderBy('sent_at')->orderBy('id')
            ->get();

        return response()->json([
            'success' => true,
            'nomor'   => $faktur->invoice_number,
            'html'    => view('erp.crm.inbox._bubbles', ['pesan' => $baru])->render(),
            'last_id' => (int) ($baru->max('id') ?: $request->input('after', 0)),
        ]);
    }

    public function rincianPesanan(
        CrmConversation $conversation,
        SalesOrder $order,
        \App\Modules\Payment\Services\PaymentLinkService $links
    ) {
        // Pesanan milik pelanggan LAIN tidak boleh bocor lewat chat ini.
        if (! $conversation->customer_id || $order->customer_id !== $conversation->customer_id) {
            abort(404);
        }

        return response()->json(app(\App\Modules\CRM\Services\PesananChatService::class)->rincian($order, auth()->id()));
    }

    /* Aturan pelanggan & alamat SO/penawaran dari chat tinggal di PesananChatService (dipakai juga agen AI). */
    private function pelangganUntukSo(CrmConversation $conversation, array $data): int
    {
        return app(\App\Modules\CRM\Services\PesananChatService::class)->pelangganUntukSo($conversation, $data);
    }

    private function alamatKirimKurang(array $data): ?string
    {
        return app(\App\Modules\CRM\Services\PesananChatService::class)->alamatKirimKurang($data);
    }

    private function simpanAlamatPelanggan(int $customerId, CrmConversation $conversation, array $data): void
    {
        app(\App\Modules\CRM\Services\PesananChatService::class)->simpanAlamatPelanggan($customerId, $conversation, $data);
    }

    private function rupiah(float|int|string $n): string
    {
        return 'Rp ' . number_format((float) $n, 0, ',', '.');
    }

    /**
     * Promo yang berlaku untuk keranjang yang sedang disusun.
     *
     * Menumpang PromotionService — mesin yang sama dengan Kasir, form SO, dan
     * etalase web. Promo yang dihitung ulang di sini akan jadi versi kedua yang
     * cepat berbeda aturannya, dan bedanya baru ketahuan dari pelanggan yang
     * membandingkan harga di web dengan yang ditawarkan lewat chat.
     *
     * Punya pintu sendiri (bukan memanggil sales.promosi.resolve) karena
     * EnsureMenuAccess mengikat izin ke menu pemilik route-nya: operator CRM
     * yang tidak punya menu Promosi akan kena 403 di tengah menyusun pesanan.
     */
    public function promoKeranjang(Request $request, CrmConversation $conversation, PromotionService $promosi)
    {
        $items = array_map(fn ($it) => [
            'product_id' => (int) ($it['product_id'] ?? 0),
            'qty'        => (float) ($it['qty'] ?? 1),
            'unit_price' => (float) ($it['unit_price'] ?? 0),
        ], (array) $request->input('items', []));

        return response()->json($promosi->resolve([
            'items'          => $items,
            'subtotal'       => (float) $request->input('subtotal', 0),
            'shipping_gross' => (float) $request->input('shipping_gross', 0),
        ]));
    }

    /** Daftar pesanan pelanggan ini — dipanggil ulang setelah SO baru dibuat. */
    /**
     * Cari pesanan untuk ditautkan ke chat (CRM Tahap 3): nomor SO, nomor
     * pesanan marketplace (yang diminta dari pelanggan Shopee yang butuh
     * desain/print), atau nama pelanggan.
     */
    public function cariPesananTautan(Request $request)
    {
        $cari = trim((string) $request->input('q', ''));

        if (mb_strlen($cari) < 3) {
            return response()->json(['hasil' => []]);
        }

        $mp = DB::table('jubelio_order_links')
            ->where('jubelio_salesorder_no', 'like', "%{$cari}%")
            ->limit(20)
            ->pluck('sales_order_id')
            ->filter()
            ->all();

        $hasil = SalesOrder::query()
            ->with('customer:id,name')
            ->whereNotIn('status', ['void', 'cancelled'])
            ->where(fn ($q) => $q
                ->where('order_number', 'like', "%{$cari}%")
                ->orWhere('customer_po_number', 'like', "%{$cari}%")
                ->orWhereIn('id', $mp)
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$cari}%")))
            ->latest('id')
            ->limit(10)
            ->get();

        $tautan = DB::table('crm_pesanan_chat')->whereIn('sales_order_id', $hasil->pluck('id'))
            ->pluck('conversation_id', 'sales_order_id');

        return response()->json(['hasil' => $hasil->map(fn (SalesOrder $so) => [
            'id'        => $so->id,
            'nomor'     => $so->order_number,
            'mp'        => $so->customer_po_number,
            'pelanggan' => $so->customer?->name,
            'tanggal'   => optional($so->order_date)->format('d M Y'),
            'total'     => (float) $so->grand_total,
            'chat'      => isset($tautan[$so->id]) ? (int) $tautan[$so->id] : null,
        ])->all()]);
    }

    /**
     * Tombol "Chat" di kartu Pemrosesan Pesanan: buka chat pembeli pesanan ini.
     *
     * Urutannya: chat yang DITAUTKAN ke pesanan ini (satu-satunya jalur bagi
     * pesanan marketplace), lalu chat pelanggannya / nomor tujuannya — yang
     * paling baru bergerak. Belum pernah chat sama sekali → Inbox dengan popup
     * Mulai Chat terisi nomornya, supaya yang menekan tombol tidak perlu
     * menyalin nomor dari kartu.
     *
     * Dicari saat diklik, bukan saat kartu dirender: daftar Pemrosesan
     * Pesanan memuat ratusan kartu, dan kebanyakan tombolnya tak pernah ditekan.
     */
    public function chatPesanan(SalesOrder $order)
    {
        $tertaut = DB::table('crm_pesanan_chat')
            ->where('sales_order_id', $order->id)
            ->value('conversation_id');

        if ($tertaut) {
            return redirect()->route('crm.inbox.show', $tertaut);
        }

        $order->loadMissing('customer');

        if ($order->customer?->is_marketplace) {
            return back()->with('info', "Pesanan {$order->order_number} belum ditautkan ke chat mana pun. Tautkan lewat tab Pesanan di CRM.");
        }

        $nomor = PhoneNumber::normalize($order->tujuan()?->nomorNotifikasi());

        $chat = CrmConversation::query()
            ->where(fn ($q) => $q
                ->when($order->customer_id, fn ($w) => $w->where('customer_id', $order->customer_id))
                ->when($nomor, fn ($w) => $w->orWhere('contact_key', $nomor)))
            ->when(! $order->customer_id && ! $nomor, fn ($q) => $q->whereRaw('1 = 0'))
            ->orderByRaw('COALESCE(last_message_at, created_at) DESC')
            ->first();

        if ($chat) {
            return redirect()->route('crm.inbox.show', $chat);
        }

        if (! $nomor) {
            return back()->with('error', "Pelanggan pesanan {$order->order_number} belum punya chat dan nomor WhatsApp-nya kosong.");
        }

        return redirect()->route('crm.inbox.index')
            ->with('mulai_chat', ['nomor' => $nomor, 'nama' => $order->namaTujuan()]);
    }

    /** Tautkan satu pesanan ke chat ini — labelnya langsung ikut tahapan pesanan itu. */
    public function tautkanPesanan(Request $request, CrmConversation $conversation, SalesOrder $order)
    {
        if ($alasan = $conversation->alasanTakBolehDibalas($request->user())) {
            return response()->json(['success' => false, 'error' => $alasan], 403);
        }

        app(\App\Modules\CRM\Services\LabelPesananService::class)
            ->tautkan($conversation, $order, $request->user()?->id);

        return response()->json([
            'success' => true,
            'label'   => CrmLabel::nama($conversation->fresh()->queue_state),
            'pesanan' => $this->ringkasPesanan($conversation->fresh()),
        ]);
    }

    /**
     * Instruksi packing/pengiriman (sales_orders.seller_notes) dari panel Pesanan chat — kolom
     * yang sama dengan "Instruksi" di kartu Pemrosesan Pesanan. Hanya untuk pesanan yang
     * memang tampil di chat ini.
     */
    public function instruksiPesanan(Request $request, CrmConversation $conversation, SalesOrder $order)
    {
        $data = $request->validate(['instruksi' => ['nullable', 'string', 'max:2000']]);

        if (! collect($this->ringkasPesanan($conversation))->contains('id', $order->id)) {
            return response()->json(['success' => false, 'error' => 'Pesanan ini tidak ada di chat ini.'], 404);
        }

        $order->update(['seller_notes' => trim((string) ($data['instruksi'] ?? '')) ?: null]);

        return response()->json(['success' => true, 'pesanan' => $this->ringkasPesanan($conversation)]);
    }

    public function lepasPesanan(Request $request, CrmConversation $conversation, SalesOrder $order)
    {
        if ($alasan = $conversation->alasanTakBolehDibalas($request->user())) {
            return response()->json(['success' => false, 'error' => $alasan], 403);
        }

        app(\App\Modules\CRM\Services\LabelPesananService::class)->lepas($conversation, $order);

        return response()->json(['success' => true, 'pesanan' => $this->ringkasPesanan($conversation)]);
    }

    /** Tombol "Cek pesanan" di chat Shopee: ambil pesanan terbaru tanpa menunggu jadwal. */
    public function cekPesananShopee(CrmConversation $conversation, \App\Modules\CRM\Services\ChatPesananService $chat)
    {
        abort_unless($conversation->shopee(), 404);

        $h = $chat->cekPesananShopee($conversation);
        if ($h['error']) {
            return response()->json(['success' => false, 'error' => $h['error']], 422);
        }

        $pesanan = $this->ringkasPesanan($conversation);
        $belumSo = collect($h['belum_so']);

        return response()->json([
            'success' => true,
            'pesanan' => $pesanan,
            'info'    => match (true) {
                $belumSo->where('belum_bayar', true)->isNotEmpty() => 'Pesanan ' . $belumSo->where('belum_bayar', true)->pluck('order_sn')->implode(', ') . ' belum dibayar pembeli.',
                $belumSo->isNotEmpty() => 'Pesanan ' . $belumSo->pluck('order_sn')->implode(', ') . ' sudah ada di Shopee, SO-nya belum terbentuk. Coba lagi ±5 menit.',
                $pesanan === []        => 'Pembeli ini belum punya pesanan.',
                default                => 'Daftar pesanan sudah terbaru.',
            },
        ]);
    }

    public function daftarPesanan(CrmConversation $conversation)
    {
        return response()->json([
            'pesanan'   => $this->ringkasPesanan($conversation),
            'penawaran' => $this->ringkasPenawaran($conversation),
        ]);
    }

    /**
     * Penawaran pelanggan ini yang BELUM jadi pesanan.
     *
     * Yang sudah dikonversi sengaja tidak ikut: SO hasil konversinya sudah
     * muncul di daftar pesanan, dan menampilkan keduanya membuat satu
     * kesepakatan terbaca seperti dua — operator lalu menagih dua kali, atau
     * membuka penawaran mati untuk menjawab pertanyaan tentang pesanan yang
     * hidup.
     *
     * Yang dibatalkan juga dibuang. Sisanya (draft, terkirim, kedaluwarsa)
     * tetap tampil: selama belum dikonversi dan belum dibatalkan, ia masih
     * pekerjaan yang menggantung.
     */
    private function ringkasPenawaran(CrmConversation $conversation): array
    {
        if (! $conversation->customer_id) {
            return [];
        }

        return SalesQuotation::query()
            ->where('customer_id', $conversation->customer_id)
            ->whereNull('sales_order_id')
            ->whereRaw("LOWER(COALESCE(status, '')) NOT IN (?, ?)", ['converted', 'cancelled'])
            ->latest('id')
            ->limit(10)
            ->with('items.product:id,name,sku')
            ->get()
            ->map(fn (SalesQuotation $q) => [
                'id'    => $q->id,
                'nomor' => $q->quotation_number,
                'items' => $q->items->take(3)->map(fn ($i) => [
                    'nama'  => $i->description ?: ($i->product?->name ?? 'Produk'),
                    'sku'   => $i->product?->sku,
                    'qty'   => rtrim(rtrim(number_format((float) $i->qty, 2, ',', '.'), '0'), ','),
                    'total' => (float) $i->subtotal,
                ])->values()->all(),
                'sisa_item' => max(0, $q->items->count() - 3),
                'tanggal'   => optional($q->quotation_date)->format('d M Y'),
                'total'     => (float) $q->grand_total,
                'status'    => ucfirst((string) ($q->status ?: 'draft')),
                // Halaman Penawaran = tempat perihal, kalimat pembuka, cetak,
                // dan tombol Konversi berada. Panel chat sengaja tidak
                // menduplikasi satu pun dari itu.
                'url'       => route('sales.quotations.edit', $q->id),
                // Pratinjau memakai halaman CETAK, bukan PDF: berkas PDF
                // dikirim dengan Content-Disposition attachment, jadi menaruhnya
                // di bingkai pratinjau memicu unduhan alih-alih menampilkan apa
                // pun. Halaman cetak isinya persis sama dan sudah HTML.
                // `pratinjau=1` menyembunyikan toolbar halaman cetak dan
                // mengunci lebarnya di A4 — lihat body.pratinjau di view itu.
                'pratinjau' => route('sales.quotations.print', [$q->id, 'pratinjau' => 1]),
                'pdf'       => route('sales.quotations.pdf', $q->id),
            ])
            ->all();
    }

    /**
     * Pesanan pelanggan ini beserta tahap yang sedang berjalan.
     *
     * Statusnya diambil dari OrderProgressService — sumber yang sama dengan
     * halaman lacak pesanan yang dilihat pembeli. Menurunkan status sendiri di
     * sini berarti admin dan pembeli bisa membaca dua cerita berbeda tentang
     * pesanan yang sama, dan yang salah selalu ketahuan belakangan lewat
     * pertanyaan "katanya sudah dikirim?".
     *
     * Dibatasi 10 terbaru: tiap pesanan butuh beberapa kueri untuk diketahui
     * tahapnya, dan rail ini ikut dirender setiap kali chat dibuka.
     */
    /** Pesanan pelanggan chat ini, tertaut ke chat ini, atau (Shopee) milik pembelinya. */
    private function pesananMilikChat(CrmConversation $conversation, SalesOrder $order): bool
    {
        return ($conversation->customer_id && $order->customer_id === $conversation->customer_id)
            || in_array($order->id, app(\App\Modules\CRM\Services\LabelPesananService::class)->idTertaut($conversation), true)
            || in_array($order->id, app(\App\Modules\CRM\Services\ChatPesananService::class)->idPesananPembeliShopee($conversation), true);
    }

    private function ringkasPesanan(CrmConversation $conversation): array
    {
        /*
         * Pesanan TERTAUT (CRM Tahap 3) ikut tampil walau atas nama pelanggan
         * lain — pesanan Shopee tercatat atas nama pelanggan marketplace, bukan
         * orang yang chat. Pesanan pelanggan sendiri tetap tampil seperti dulu.
         * Chat Shopee: pesanan pembelinya ikut tampil walau belum tertaut.
         */
        $tertaut = app(\App\Modules\CRM\Services\LabelPesananService::class)->idTertaut($conversation);
        $tampil = array_merge($tertaut, app(\App\Modules\CRM\Services\ChatPesananService::class)->idPesananPembeliShopee($conversation));

        if (! $conversation->customer_id && ! $tampil) {
            return [];
        }

        $progress = app(\App\Modules\Sales\Services\OrderProgressService::class);

        return SalesOrder::query()
            ->where(fn ($q) => $q
                ->when($conversation->customer_id, fn ($w) => $w->where('customer_id', $conversation->customer_id))
                ->orWhereIn('id', $tampil ?: [0]))
            ->whereNotIn('status', ['void', 'cancelled'])
            ->latest('id')
            /*
             * Batasnya dinaikkan sejak pesanan SELESAI disembunyikan di panel.
             * "Selesai" disimpulkan OrderProgressService, bukan kolom basis
             * data, jadi ia tidak bisa disaring di SQL — kalau batasnya tetap
             * 10, pelanggan langganan dengan 10 pesanan selesai terbaru akan
             * menyembunyikan pesanan BERJALAN yang lebih lama, dan panelnya
             * tampak kosong justru saat ada yang perlu ditindaklanjuti.
             */
            ->limit(25)
            ->with(['items.product:id,name,sku,sale_type,lead_time_days', 'customer:id,is_marketplace'])
            ->get()
            ->pipe(function ($daftar) use ($progress, $tertaut) {
              // Batas kirim — rumus yang sama dengan kartu Pemrosesan Pesanan (dihitung sekali).
              $batas = app(\App\Modules\POS\Services\FulfillmentReadinessService::class)->batasKirim($daftar);
              return $daftar->map(function (SalesOrder $so) use ($progress, $tertaut, $batas) {
                $p = $progress->for($so);

                $tahap = collect($p['steps'])->firstWhere('key', $p['current']);

                // Tanggal bayar pertama = patokan estimasi waktu kerja ("sudah
                // berapa hari sejak DP?"). Tanggal lunas ikut bila pembayarannya
                // lebih dari sekali.
                $bayar = $so->advances()->where('status', 'posted')
                    ->orderBy('advance_date')->orderBy('id')->pluck('advance_date');
                $bayarPertama = $bayar->first() ? \Illuminate\Support\Carbon::parse($bayar->first()) : null;
                $lunasPada = ($p['payment']['state'] ?? null) === 'paid' && $bayar->count() > 1
                    ? \Illuminate\Support\Carbon::parse($bayar->last()) : null;

                return [
                    'bayar' => $bayarPertama ? [
                        'label'   => ($p['payment']['state'] ?? null) === 'paid' && ! $lunasPada ? 'Dibayar' : 'DP',
                        'tanggal' => $bayarPertama->translatedFormat('d M Y'),
                        'hari'    => (int) $bayarPertama->copy()->startOfDay()->diffInDays(now()->startOfDay()),
                        'lunas'   => $lunasPada?->translatedFormat('d M Y'),
                    ] : null,
                    /*
                     * Barangnya ikut ditampilkan, bukan cuma nomor & total —
                     * gaya kartu pesanan marketplace. Pertanyaan lewat chat
                     * hampir selalu menyebut BARANGNYA ("rak bolpoin saya
                     * gimana"), bukan nomor SO, jadi kartu tanpa nama barang
                     * memaksa operator membuka halaman SO untuk mencocokkan.
                     */
                    'items' => $so->items->take(3)->map(fn ($i) => [
                        'nama' => $i->description ?: ($i->product?->name ?? 'Produk'),
                        // SKU ikut karena nama produk sering mirip satu sama lain
                        // ("Kotak Saran 1 Kotak" vs "2 Kotak"); SKU-lah yang
                        // dipakai gudang & produksi untuk memastikan barangnya.
                        'sku'  => $i->product?->sku,
                        'qty'  => rtrim(rtrim(number_format((float) $i->qty, 2, ',', '.'), '0'), ','),
                        'total' => (float) $i->line_total,
                    ])->values()->all(),
                    'sisa_item' => max(0, $so->items->count() - 3),
                    'ongkir'    => (float) $so->shipping_cost,
                    'kurir'     => $so->shipping_service_name,
                    'ambil'     => $so->delivery_method === 'ambil_toko',
                    'id'      => $so->id,
                    'nomor'   => $so->order_number,
                    // Tertaut = pesanan ini yang menggerakkan label chat (yang
                    // terbaru di antaranya). Nomor marketplace ikut supaya
                    // pesanan Shopee dikenali tanpa membuka SO-nya.
                    'tertaut' => in_array($so->id, $tertaut, true),
                    'mp'      => $so->customer_po_number,
                    // Cabang tujuan, bila pesanan ini untuk cabang. Orang cabang
                    // yang menghubungi kita perlu langsung melihat pesanan MANA
                    // yang miliknya di antara pesanan perusahaan yang sama.
                    'cabang'  => $so->customer_branch_id ? $so->customerBranch?->name : null,
                    'tanggal' => optional($so->order_date)->format('d M Y'),
                    'total'   => (float) $so->grand_total,
                    'draft'   => $so->status === 'draft',
                    // Draft belum jadi pesanan bagi pelanggan; menandainya
                    // "menunggu pembayaran" membuat operator menagih sesuatu
                    // yang belum pernah dikirimkan.
                    'status'  => $so->status === 'draft' ? 'Draft' : ($tahap['label'] ?? '—'),
                    'catatan' => $so->status === 'draft' ? 'Belum dikonfirmasi' : ($tahap['note'] ?? ''),
                    // Catatan pembeli & Instruksi packing — sama dengan kartu Pemrosesan Pesanan,
                    // supaya CS meneruskan permintaan pembeli ke packing tanpa membuka POS.
                    'catatan_pembeli' => $so->notes,
                    'instruksi'       => $so->seller_notes,
                    'selesai' => $p['current'] === 'selesai',
                    // Halaman SO = tempat SEMUA perubahan dikerjakan: ubah item,
                    // ongkir, kesepakatan, sampai posting. Panel chat sengaja
                    // tidak menduplikasi satu pun dari itu — dua tempat yang
                    // sama-sama bisa mengubah pesanan akan berbeda aturannya.
                    'url'     => route('sales.orders.show', $so->id),
                    /*
                     * Lacak hanya untuk pesanan WA & web yang DIKIRIM (kurir
                     * maupun instant). Marketplace dilacak di aplikasinya
                     * sendiri; ambil di toko tak punya paket; draft belum jadi
                     * pesanan bagi pembeli. Token halaman lacak dibuat saat
                     * diklik, bukan di sini — rail ini dirender tiap chat dibuka.
                     */
                    'lacak'   => $this->bisaDilacak($so),
                    // Faktur posted terbaru — syarat tombol "Kirim nota" (gambar).
                    'faktur'  => $so->invoices()->where('status', 'posted')->latest('id')->value('invoice_number'),
                    'url_lacak' => route('sales.orders.public-tracking', $so->id),
                    // Hanya selama barang belum berangkat (produksi/packing): admin tahu
                    // tenggatnya tanpa membuka Pemrosesan Pesanan.
                    'batas_kirim' => in_array($p['current'], ['produksi', 'packing'], true) && $so->status !== 'draft'
                        ? $this->labelBatasKirim($batas[$so->id] ?? null, $so->delivery_method === 'ambil_toko') : null,
                ];
              });
            })
            ->all();
    }

    /** @param  array{deadline: ?\Carbon\Carbon, terlambat: bool}|null  $b */
    private function labelBatasKirim(?array $b, bool $ambil): ?array
    {
        $d = $b['deadline'] ?? null;
        if (! $d) return null;

        $d = \Illuminate\Support\Carbon::parse($d)->timezone(config('app.timezone'));
        $berjam = $d->format('H:i') !== '00:00';      // marketplace: tenggat berjam; lokal: per tanggal
        $hari = (int) now()->startOfDay()->diffInDays($d->copy()->startOfDay(), false);

        if ($berjam) {
            // Hitung mundur seperti kartu Pemrosesan Pesanan (_so_card): "5 jam lagi" / "lewat 2 jam";
            // < 12 jam = mendesak.
            $mnt = (int) now()->diffInMinutes($d, false);
            $abs = abs($mnt);
            $cd  = $abs >= 1440 ? intdiv($abs, 1440) . ' hari'
                 : ($abs >= 60 ? intdiv($abs, 60) . ' jam' . ($abs % 60 ? ' ' . ($abs % 60) . ' mnt' : '') : max(1, $abs) . ' mnt');
            $relatif = $b['terlambat'] ? "lewat $cd" : "$cd lagi";
            $nada = $b['terlambat'] ? 'lewat' : ($mnt <= 720 ? 'mepet' : 'aman');
        } else {
            $relatif = match (true) {
                $b['terlambat'] => 'lewat',
                $hari === 0     => 'hari ini',
                $hari === 1     => 'besok',
                default         => "$hari hari lagi",
            };
            $nada = $b['terlambat'] ? 'lewat' : ($hari <= 0 ? 'mepet' : 'aman');
        }

        return [
            'judul'   => $ambil ? 'Batas siap' : 'Batas kirim',
            'teks'    => $d->translatedFormat($berjam ? 'D, d M H:i' : 'D, d M Y'),
            'relatif' => $relatif,
            'nada'    => $nada,
        ];
    }

    /**
     * Simpan keranjang yang sedang disusun (alamat, ongkir, produk) ke percakapan.
     *
     * Isinya sengaja TIDAK divalidasi per medan: ini potret setengah jadi dari
     * layar, bukan pesanan. Memaksanya lolos aturan SO berarti draft yang baru
     * terisi separuh ditolak — padahal justru keadaan setengah jadi itulah yang
     * paling perlu diselamatkan dari muat ulang. Yang dijaga cuma ukurannya,
     * supaya kolomnya tidak bisa dipakai menitipkan data sembarangan.
     *
     * Pemeriksaan sesungguhnya tetap terjadi di buatSo(): apa pun isi draftnya,
     * SO baru lahir setelah lolos validasi di sana.
     */
    public function simpanDraftPesanan(Request $request, CrmConversation $conversation)
    {
        $bagian = (string) $request->input('bagian');

        if (! in_array($bagian, ['ongkir', 'pesanan', 'custom'], true)) {
            return response()->json(['success' => false, 'error' => 'Bagian draft tidak dikenal.'], 422);
        }

        $data = $request->input('data');

        if ($data !== null && strlen((string) json_encode($data)) > 60000) {
            return response()->json(['success' => false, 'error' => 'Draft terlalu besar.'], 422);
        }

        /*
         * DIGABUNG per bagian, bukan ditimpa utuh: tab Ongkir dan tab Pesanan
         * menyimpan sendiri-sendiri, dan simpanan yang datang belakangan akan
         * menghapus pekerjaan tab sebelahnya kalau seluruh kolom ditulis ulang.
         */
        $draft = (array) ($conversation->order_draft ?? []);
        $draft[$bagian] = $data;

        $conversation->forceFill([
            'order_draft' => array_filter($draft, fn ($v) => ! empty($v)) ?: null,
        ])->save();

        return response()->json(['success' => true]);
    }

    /**
     * "Isi dari alamat" tab Ongkir: AI membaca alamat (kolom Alamat Lengkap, atau
     * chat terakhir bila kosong) lalu sistem memilih wilayah kurir yang cocok.
     * Lihat WilayahDariAlamatService.
     */
    public function wilayahDariAlamat(Request $request, CrmConversation $conversation)
    {
        $data = $request->validate([
            'alamat'   => 'nullable|string|max:1000',
            'provider' => 'nullable|string|max:40',
        ]);

        $alamat = $data['alamat'] ?? null;
        if (blank($alamat)) {
            $alamat = (string) data_get($conversation->order_draft, 'pesanan.alamat', '');
        }

        return response()->json(app(\App\Modules\CRM\Services\WilayahDariAlamatService::class)
            ->cari($conversation, $alamat, $data['provider'] ?? null));
    }

    /**
     * Buat Sales Order DRAFT dari layar chat.
     *
     * Draft, bukan langsung terkonfirmasi: pesanan yang lahir dari percakapan
     * hampir selalu masih berubah satu-dua kali sebelum disepakati, dan SO yang
     * terlanjur di-post harus dibatalkan lewat void — jejaknya menempel di buku
     * selamanya hanya karena pelanggan berubah pikiran soal warna.
     *
     * Perhitungannya dititipkan ke SalesOrderService, bukan dihitung ulang di
     * sini: aturan diskon nominal-per-unit, pembulatan rupiah, dan ongkir
     * net-vs-gross harus sama persis dengan SO yang dibuat lewat form biasa.
     */
    /**
     * Aturan isian keranjang dari layar chat.
     *
     * Dipakai DUA jalur — "Buat Pesanan" dan "Buat Penawaran" — karena
     * keranjangnya memang satu dan sama. Disalin dua kali, yang satu pasti
     * ketinggalan saat ada medan baru, dan bedanya cuma terlihat sebagai
     * "penawaran kehilangan ongkir" jauh di kemudian hari.
     */
    /**
     * Penawaran DRAFT dari keranjang chat — kembaran buatSo().
     *
     * Bedanya dengan pesanan bukan teknis melainkan urutan dagang: penawaran
     * dikirim untuk disetujui dulu, dan baru jadi SO setelah pelanggan
     * mengiyakan. Karena itu ia TIDAK menyentuh stok, tidak punya DP, dan tidak
     * membawa kesepakatan (batas DP, keep stok, tempo) — semuanya lahir nanti
     * bersama SO hasil konversi.
     */
    public function buatPenawaran(Request $request, CrmConversation $conversation, QuotationDraftService $penawaran)
    {
        $data = $request->validate($this->aturanKeranjang());

        if ($galat = $this->alamatKirimKurang($data)) {
            return response()->json(['success' => false, 'error' => $galat], 422);
        }

        try {
            $customerId = $this->pelangganUntukSo($conversation, $data);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage()], 422);
        }

        if (($data['delivery_method'] ?? 'kurir') !== 'ambil_toko') {
            $this->simpanAlamatPelanggan($customerId, $conversation, $data);
        }

        try {
            $quotation = $penawaran->createDraftFromData($data + ['customer_id' => $customerId]);
        } catch (\Throwable $e) {
            Log::warning('[CRM] gagal membuat penawaran dari chat', [
                'conversation' => $conversation->id,
                'error'        => $e->getMessage(),
            ]);

            return response()->json(['success' => false, 'error' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'nomor'   => $quotation->quotation_number,
            'total'   => (float) $quotation->grand_total,
            'url'     => route('sales.quotations.edit', $quotation->id),
        ]);
    }

    private function aturanKeranjang(): array
    {
        return [
            // Salah satu wajib: pelanggan lama, atau nama untuk pelanggan baru.
            'customer_id'   => 'nullable|integer|exists:customers,id',
            'customer_name' => 'nullable|string|max:255',
            'warehouse_id'  => 'required|integer|exists:warehouses,id',

            'items'                   => 'required|array|min:1',
            'items.*.product_id'      => 'required|integer|exists:products,id',
            // Nama boleh ditimpa: pesanan custom disepakati lewat kalimat di
            // chat ("box mahar 30×30 tutup emas"), dan nama master produknya
            // terlalu umum untuk dikenali pembeli di nota.
            'items.*.description'     => 'nullable|string|max:255',
            'items.*.qty'             => 'required|numeric|min:0.0001',
            'items.*.unit_price'      => 'required|numeric|min:0',
            'items.*.discount_type'   => 'nullable|in:percent,nominal',
            'items.*.discount_value'  => 'nullable|numeric|min:0',

            'global_discount_type'  => 'nullable|in:percent,nominal',
            'global_discount_value' => 'nullable|numeric|min:0',

            'min_dp_percent'  => 'nullable|numeric|min:0|max:100',
            'allow_backorder' => 'nullable|boolean',
            'is_tempo'        => 'nullable|boolean',
            'tempo_days'      => 'nullable|integer|min:0|max:365',
            'desain_gambar'   => 'nullable|boolean',
            'desain_brief'    => 'nullable|string|max:5000',
            'delivery_method' => 'nullable|string|max:30',
            'notes'           => 'nullable|string|max:2000',

            // Ongkir dititipkan dari tab Ongkir — kode kurir & layanan ikut supaya
            // resinya masih bisa dipesan ke provider yang benar nanti.
            'shipping_gross'          => 'nullable|numeric|min:0',
            'shipping_discount_type'  => 'nullable|in:percent,nominal',
            'shipping_discount_value' => 'nullable|numeric|min:0',
            'courier_name'            => 'nullable|string|max:150',
            'shipping_provider'       => 'nullable|string|max:30',
            'shipping_courier_code'   => 'nullable|string|max:50',
            'shipping_service_code'   => 'nullable|string|max:80',

            // Alamat pengiriman: jalan diketik di tab Pesanan, wilayah & id area
            // kurir datang dari tab Ongkir. Disimpan ke PELANGGAN — SO tidak
            // punya kolom alamat, dan pemesanan resi membacanya dari pelanggan.
            'shipping_address'                 => 'nullable|string|max:2000',
            'shipping_area'                    => 'nullable|array',
            'shipping_area.district'           => 'nullable|string|max:100',
            'shipping_area.city'               => 'nullable|string|max:100',
            'shipping_area.province'           => 'nullable|string|max:100',
            'shipping_area.postal_code'        => 'nullable|string|max:10',
            'shipping_area.jubelio_area_id'    => 'nullable|string|max:100',
            'shipping_area.biteship_area_id'   => 'nullable|string|max:100',
            'shipping_area.kiriminaja_area_id' => 'nullable|string|max:100',
            'shipping_area.latitude'           => 'nullable|numeric|between:-90,90',
            'shipping_area.longitude'          => 'nullable|numeric|between:-180,180',
        ];
    }

    public function buatSo(Request $request, CrmConversation $conversation, \App\Modules\CRM\Services\PesananChatService $pesanan)
    {
        $data = $request->validate($this->aturanKeranjang());

        try {
            $so = $pesanan->buat($conversation, $data, $request->user()?->id);
        } catch (\Throwable $e) {
            Log::warning('[CRM] gagal membuat SO dari chat', [
                'conversation' => $conversation->id,
                'error'        => $e->getMessage(),
            ]);

            return response()->json(['success' => false, 'error' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'nomor'   => $so->order_number,
            'total'   => (float) $so->grand_total,
            'url'     => url('/erp/sales/orders/' . $so->id),
        ]);
    }

    /**
     * Chat dibuka dari tombol kartu Meja Kerja (?meja=<task>) oleh pemegang kartu itu → chat
     * otomatis jadi miliknya, tanpa oper manual: yang mengerjakan pesanannya-lah yang menjawab
     * pelanggan, jadi kepemilikan chat jelas. Pemilik/owner yang sekadar melihat kartu orang
     * lain TIDAK mengambil (kartu bukan miliknya). Di luar Meja Kerja tetap lewat "Ambil chat ini".
     *
     * @return string|null pesan sukses bila chat berpindah
     */
    private function ambilDariMeja(Request $request, CrmConversation $conversation): ?string
    {
        $taskId = (int) $request->query('meja');
        $u = $request->user();
        if (! $taskId || ! $u || (int) $conversation->owner_user_id === (int) $u->id) {
            return null;
        }

        $kartu = \App\Modules\Tasks\Models\Task::whereKey($taskId)
            ->where('assignee_user_id', $u->id)
            ->whereIn('status', ['open', 'in_progress', 'pending'])
            ->exists();
        if (! $kartu || $conversation->status !== CrmConversation::STATUS_AKTIF
            || ! User::bisaChatCrm()->whereKey($u->id)->exists()) {
            return null;
        }

        $lama = $conversation->owner?->name;
        $conversation->forceFill([
            'owner_user_id'       => $u->id,
            'queue_state'         => $conversation->labelSaatDioperKe((int) $u->id),
            // Diambil sendiri = bukan titipan pengganti admin; jangan dikembalikan otomatis.
            'dioper_dari_user_id' => null,
        ])->save();

        return 'Chat ini sekarang milik Anda' . ($lama ? " (sebelumnya $lama)" : '') . ' — dibuka dari Meja Kerja.';
    }

    /**
     * Pelanggan WA yang lupa PIN toko online (noudakrilik.com). PIN tersimpan teracak, jadi tak
     * bisa dibacakan — dikosongkan saja; checkout berikutnya otomatis menyimpan PIN baru yang ia
     * ketik (CheckoutController::resolveCustomer). Hanya akun yang nomornya SAMA dengan nomor WA
     * chat ini: pemilik nomor sudah terbukti lewat WhatsApp-nya, orang lain tak bisa mereset akun
     * orang.
     */
    public function resetPinToko(Request $request, CrmConversation $conversation)
    {
        $akun = $this->akunPinToko($conversation);
        if ($akun->isEmpty()) {
            return back()->with('error', 'Nomor WhatsApp ini tidak punya akun ber-PIN di toko online.');
        }

        foreach ($akun as $c) {
            $c->forceFill(['web_order_pin' => null])->save();
        }
        \Illuminate\Support\Facades\Log::info('CRM reset PIN toko', [
            'conversation' => $conversation->id, 'customer' => $akun->pluck('id')->all(), 'oleh' => $request->user()?->id,
        ]);

        return back()->with('success', 'PIN toko online nomor ini dikosongkan. Minta pelanggan checkout lagi dan membuat PIN baru di kolom PIN.');
    }

    /** Akun toko online ber-PIN dengan nomor yang sama dengan chat WhatsApp ini. */
    public static function akunPinToko(CrmConversation $conversation): \Illuminate\Support\Collection
    {
        if (! str_starts_with((string) $conversation->channel, 'whatsapp')) {
            return collect();
        }

        return \App\Models\Customer::denganNomor($conversation->contact_key)
            ->filter(fn (\App\Models\Customer $c) => filled($c->web_order_pin))->values();
    }

    /** Oper percakapan ke admin lain — pengganti rotator otomatis yang ditunda. */
    /**
     * Oper percakapan ke agen lain — dan tandai BELUM DIBACA untuk yang menerima.
     *
     * Tanpa tanda itu, chat yang dioper mendarat di daftar orang lain tanpa
     * gejala apa pun: ia sudah "terbaca" karena yang mengoper baru saja
     * membukanya, jadi ia tidak muncul di penyaring "Belum dibaca" dan
     * tenggelam di antara chat lama. Penerimanya baru tahu ada yang dioper
     * kepadanya kalau kebetulan menggulir sampai bawah — atau saat pelanggan
     * menagih.
     *
     * Dua pengecualian, keduanya karena tandanya akan berbohong:
     *  - mengoper ke DIRI SENDIRI (mengambil alih) — orangnya sedang membaca
     *    chat itu sekarang juga;
     *  - pemiliknya tidak berubah — tak ada siapa pun yang perlu disadarkan.
     */
    public function oper(Request $request, CrmConversation $conversation)
    {
        $data = $request->validate([
            'owner_user_id' => ['nullable', 'integer', function ($attr, $nilai, $gagal) {
                if (! User::bisaChatCrm()->whereKey($nilai)->exists()) {
                    $gagal('Penerima tidak memiliki akses CRM.');
                }
            }],
        ]);

        $pemilikBaru = $data['owner_user_id'] ? (int) $data['owner_user_id'] : null;
        $pemilikLama = $conversation->owner_user_id ? (int) $conversation->owner_user_id : null;

        $berpindah = $pemilikBaru !== $pemilikLama;
        $keOrangLain = $berpindah && $pemilikBaru !== (int) $request->user()?->id;

        $ubah = ['owner_user_id' => $pemilikBaru];

        // Oper ke AI = diserahkan (keputusan owner 3 Des 2026): AI yang membalas, jam berapa pun.
        if (! $pemilikBaru) {
            $ubah['ai_diserahkan_at'] = now();
        }

        /*
         * Label ikut berpindah (CRM Tahap 2): label terakhir chat ini di
         * tangan penerima, atau label dasarnya. Hanya saat pemilik BERUBAH —
         * menyimpan pemilik yang sama bukan pengoperan, dan label yang sedang
         * dipakai tidak boleh tergeser karenanya.
         */
        if ($berpindah) {
            $ubah['queue_state'] = $conversation->labelSaatDioperKe($pemilikBaru);
        }

        if ($keOrangLain) {
            $ubah['unread_count'] = max(1, (int) $conversation->unread_count);
        }

        $conversation->forceFill($ubah)->save();

        if (! $pemilikBaru) {
            app(\App\Modules\CRM\Services\SaranAiService::class)->serahkan($conversation);
        }

        $pesan = $pemilikBaru ? 'Percakapan dioper.' : 'Chat diserahkan ke AI — pesan yang belum dibalas dijawab AI dalam ±1 menit.';

        if ($berpindah) {
            $pesan .= ' Label: ' . CrmLabel::nama($conversation->queue_state) . '.';
        }

        if ($keOrangLain) {
            $pesan .= ' Ditandai belum dibaca supaya terlihat sebagai pekerjaan baru.';

            /*
             * Dan penerimanya dikabari sungguhan. Tanda belum-dibaca saja hanya
             * terlihat kalau ia kebetulan membuka Inbox — sedangkan operan itu
             * pekerjaan yang baru saja berpindah ke tangannya, sering justru
             * karena yang mengoper tidak bisa melanjutkan.
             */
            app(NotifikasiChatService::class)->dioper(
                $conversation,
                User::find($pemilikBaru),
                $request->user()
            );

            /*
             * Kalau chat yang dioper adalah yang SEDANG terbuka — dan itu
             * hampir selalu — back() memuat ulang layarnya dan show() langsung
             * menghapus tanda yang baru saja dipasang. Jadi kita lempar ke
             * daftar, dengan penyaring yang sedang dipakai tetap utuh. Lagi
             * pula pekerjaannya memang sudah pindah tangan.
             */
            $kueri = (string) $request->getQueryString();

            // Dari PWA /cs: daftar chat PWA. Dulu selalu ke Inbox web, sehingga
            // agen di HP terlempar keluar dari aplikasi setelah mengoper (17 Okt 2026).
            $daftar = $request->input('aplikasi') === 'cs' ? route('cs.chat') : route('crm.inbox.index');

            return redirect()->to($daftar . ($kueri ? '?' . $kueri : ''))
                ->with('success', $pesan);
        }

        /*
         * Ambil sendiri: tetap di chat yang sama, tapi daftar kirinya pindah ke
         * "Milik Saya". Chat yang baru diambil keluar dari "Belum dioper", dan
         * kalau daftarnya tetap di sana, chat itu seolah lenyap — padahal di
         * barisnya justru terlihat label yang baru terpasang.
         */
        if ($berpindah && $pemilikBaru === (int) $request->user()?->id) {
            $asal  = url()->previous();
            $jalur = strtok($asal, '?');
            parse_str((string) parse_url($asal, PHP_URL_QUERY), $kueriAsal);

            return redirect()->to($jalur . '?' . http_build_query(['pemilik' => $pemilikBaru] + $kueriAsal))
                ->with('success', $pesan);
        }

        return back()->with('success', $pesan);
    }

    public function antrean(Request $request, CrmConversation $conversation)
    {
        $data = $request->validate([
            'queue_state' => ['required', Rule::in(array_keys(CrmLabel::peta()))],
        ]);

        $conversation->forceFill(['queue_state' => $data['queue_state']])->save();

        return back()->with('success', 'Label diperbarui: ' . CrmLabel::nama($data['queue_state']) . '.');
    }

    /**
     * Close / Open lagi (rute lama `arsip` dipertahankan — Arsip memang sudah
     * diganti Close). Menutup menghapus tanda belum dibaca: chat yang
     * ditutup sudah diputuskan, dan lencana yang tetap menyala untuk chat
     * yang tak terlihat di tab mana pun hanya membuat angka sidebar bohong.
     */
    public function arsip(Request $request, CrmConversation $conversation)
    {
        $tutup = $conversation->terbuka();

        $conversation->forceFill($tutup
            ? CrmConversation::nilaiTutup() + ['unread_count' => 0]
            : ['status' => CrmConversation::STATUS_AKTIF, 'closed_at' => null]
        )->save();

        // PWA: chat yang ditutup selesai dikerjakan — kembali ke daftar chat,
        // bukan tinggal di chat yang baru saja disingkirkan (22 Okt 2026).
        if ($tutup && $request->input('aplikasi') === 'cs') {
            return redirect()->route('cs.chat')->with('success', 'Chat ditutup (Close).');
        }

        return back()->with('success', $tutup ? 'Chat ditutup (Close).' : 'Chat dibuka lagi (Open).');
    }

    /**
     * Nomor promo/iklan: tutup sekarang DAN untuk seterusnya. Pesan berikutnya
     * dari nomor ini tetap tercatat, tapi chatnya tidak pernah dibuka lagi dan
     * tidak membunyikan notifikasi. Bisa dicabut dari menu yang sama.
     */
    public function selaluTutup(CrmConversation $conversation)
    {
        $nyala = ! $conversation->selalu_tutup;

        $conversation->forceFill(['selalu_tutup' => $nyala]
            + ($nyala ? CrmConversation::nilaiTutup() + ['unread_count' => 0] : [])
        )->save();

        return back()->with('success', $nyala
            ? 'Nomor ini selalu ditutup — pesan berikutnya tidak akan muncul di antrean.'
            : 'Tanda "selalu tutup" dicabut.');
    }

    /**
     * Tandai / cabut distributor. Sifat KONTAK, jadi labelnya ikut dipasang:
     * distributor selalu kembali ke pemilik terakhir dan TIDAK PERNAH ditutup
     * otomatis — "biar terbuka saja" (keputusan owner 7 Des 2026), jadi
     * menandainya ikut membuka chat yang sedang Close.
     */
    public function distributor(CrmConversation $conversation)
    {
        $nyala = ! $conversation->is_distributor;
        $ubah  = ['is_distributor' => $nyala];

        if ($nyala) {
            $ubah['queue_state'] = CrmConversation::LABEL_DISTRIBUTOR;
            if (! $conversation->terbuka()) {
                $ubah += ['status' => CrmConversation::STATUS_AKTIF, 'closed_at' => null];
            }
        } elseif ($conversation->queue_state === CrmConversation::LABEL_DISTRIBUTOR) {
            $ubah['queue_state'] = $conversation->labelAwal();
        }

        $conversation->forceFill($ubah)->save();

        return back()->with('success', $nyala ? 'Ditandai sebagai distributor.' : 'Tanda distributor dicabut.');
    }

    /** Tombol manual penjadwal crm:tutup-otomatis. */
    public function tutupOtomatis(\App\Modules\CRM\Services\TutupOtomatisService $tutup)
    {
        $n = $tutup->jalankan();

        return back()->with('success', $n
            ? "{$n} chat Selesai/Tanya Harga yang sepi " . CrmConversation::HARI_TUTUP_OTOMATIS . ' hari ditutup.'
            : 'Tidak ada chat yang perlu ditutup.');
    }

    /**
     * Penjaga hak balas — dipanggil setiap jalur yang MENGIRIM sesuatu ke
     * pelanggan. Null = boleh; selain itu galat yang siap dikembalikan.
     */
    private function tolakBalas(Request $request, CrmConversation $conversation)
    {
        $pesan = $conversation->alasanTakBolehDibalas($request->user());

        if ($pesan === null) {
            return null;
        }

        return $request->expectsJson()
            ? response()->json(['ok' => false, 'error' => $pesan, 'message' => $pesan], 403)
            : back()->with('error', $pesan);
    }

    /**
     * Kembalikan tanda "belum dibaca".
     *
     * Membuka chat menandainya terbaca seketika, padahal admin sering cuma
     * mengintip lalu menundanya. Tanpa jalan pulang, pekerjaan itu lenyap dari
     * penyaring "Belum dibaca" dan baru teringat saat pelanggan menagih.
     */
    public function belumDibaca(Request $request, CrmConversation $conversation)
    {
        $conversation->forceFill([
            'unread_count' => max(1, (int) $conversation->unread_count),
        ])->save();

        /*
         * Kalau yang ditandai justru chat yang SEDANG terbuka, back() akan
         * memuat ulang layarnya dan show() langsung menghapus tandanya lagi.
         * Jadi khusus kasus itu kita lempar ke daftar — dengan penyaring yang
         * sedang dipakai tetap utuh.
         */
        if ((int) $request->input('terbuka') === $conversation->id) {
            $kueri = (string) $request->getQueryString();

            // Dari PWA /cs: daftar chat PWA, bukan Inbox web.
            $daftar = $request->input('aplikasi') === 'cs' ? route('cs.chat') : route('crm.inbox.index');

            return redirect()->to($daftar . ($kueri ? '?' . $kueri : ''))
                ->with('success', 'Ditandai belum dibaca.');
        }

        return back()->with('success', 'Ditandai belum dibaca.');
    }

    public function catatan(Request $request, CrmConversation $conversation)
    {
        $data = $request->validate(['notes' => 'nullable|string|max:5000']);

        $conversation->forceFill(['notes' => $data['notes']])->save();

        return back()->with('success', 'Catatan disimpan.');
    }

    /**
     * Simpan nama kontak — supaya lead yang belum beli tidak cuma dikenali
     * dari nomornya. Tidak menyentuh master pelanggan: pelanggan baru lahir
     * saat ada dokumen, bukan saat seseorang bertanya-tanya.
     *
     * `ambil_wa` = tombol "Ambil dari WhatsApp": ganti dengan nama profil,
     * termasuk menimpa nama ketikan sebelumnya — CS sendiri yang memintanya.
     */
    public function nama(Request $request, CrmConversation $conversation, NamaKontakService $namaKontak)
    {
        if ($request->boolean('ambil_wa')) {
            $hasil = $namaKontak->ambilDariWhatsapp($conversation, timpaManual: true);

            if (! $hasil['success']) {
                return back()->with('error', 'Gagal mengambil nama dari WhatsApp: ' . $hasil['error']);
            }

            return $hasil['name'] !== null
                ? back()->with('success', 'Nama WhatsApp dipakai: ' . $hasil['name'] . '.')
                : back()->with('warning', 'Kontak ini belum punya nama profil WhatsApp. Ketik namanya sendiri.');
        }

        $data = $request->validate(['display_name' => 'nullable|string|max:100']);

        $namaKontak->simpanManual($conversation, $data['display_name'] ?? null);

        return back()->with('success', filled($data['display_name'] ?? null)
            ? 'Nama kontak disimpan.'
            : 'Nama kontak dikosongkan — kembali ke nama profil WhatsApp.');
    }

    /**
     * Sajikan lampiran. Berkasnya di disk privat, jadi HARUS lewat sini —
     * isinya milik pelanggan dan tidak boleh terbaca siapa pun yang menebak URL.
     */
    public function lampiran(CrmAttachment $attachment)
    {
        abort_if($attachment->sudahDisapu(), 410, 'Lampiran sudah dihapus otomatis karena lewat masa simpan.');
        abort_unless($attachment->tersimpanAman(), 404, 'Lampiran belum tersimpan di penyimpanan kita.');

        $disk = Storage::disk($attachment->disk);

        abort_unless($disk->exists($attachment->path), 404);

        return $disk->response(
            $attachment->path,
            $attachment->original_name ?: basename($attachment->path),
            [
                'Content-Type'  => $attachment->mime ?: 'application/octet-stream',
                // Isi lampiran tak pernah berubah setelah tersimpan: peramban boleh
                // memakai salinannya sendiri, tidak mengunduh ulang tiap dibuka.
                'Cache-Control' => 'private, max-age=31536000, immutable',
            ]
        );
    }

    /**
     * PWA CRM — penampil PDF di dalam aplikasi.
     *
     * Tautan lampiran biasa (/erp/crm/lampiran/…) berada di luar cakupan PWA,
     * jadi Android melemparnya ke Chrome yang langsung MENGUNDUH PDF — dan
     * mengunduhnya lagi tiap kali dibuka. Di sini PDF digambar oleh pdf.js, dan
     * berkasnya diambil dari pwaLampiranBerkas() yang disimpan service worker
     * di HP: pembukaan kedua tidak menyentuh jaringan sama sekali.
     */
    public function pwaLampiran(CrmAttachment $attachment)
    {
        abort_if($attachment->sudahDisapu(), 410, 'Lampiran sudah dihapus otomatis karena lewat masa simpan.');
        abort_unless($attachment->tersimpanAman(), 404, 'Lampiran belum tersimpan di penyimpanan kita.');

        return view('cs.lampiran', ['lampiran' => $attachment]);
    }

    /** Isi berkas untuk penampil PWA — sama dengan lampiran(), tapi di dalam cakupan /cs/. */
    public function pwaLampiranBerkas(CrmAttachment $attachment)
    {
        return $this->lampiran($attachment);
    }

    /**
     * Jumlah percakapan per label, MENGIKUTI saringan pemilik & status yang
     * sedang aktif — angka di tombol harus sama dengan isi yang dibukanya.
     */
    private function jumlahPerLabel(\Closure $dasar): array
    {
        $jumlah = $dasar()
            ->selectRaw('queue_state, COUNT(*) as total')
            ->groupBy('queue_state')
            ->pluck('total', 'queue_state')
            ->all();

        return CrmLabel::terpakai()
            ->mapWithKeys(fn ($l) => [$l->kode => (int) ($jumlah[$l->kode] ?? 0)])
            ->all();
    }
}
