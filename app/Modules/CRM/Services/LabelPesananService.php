<?php

namespace App\Modules\CRM\Services;

use App\Modules\CRM\Models\CrmConversation;
use App\Modules\CRM\Models\CrmLabel;
use App\Modules\Marketplace\Jubelio\Models\JubelioOrderLink;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Services\OrderProgressService;
use Illuminate\Support\Facades\DB;

/**
 * CRM Tahap 3 — label chat mengikuti pesanan yang tertaut (disepakati 8 Okt 2026).
 *
 * Label DIHITUNG dari keadaan pesanan saat itu, bukan didorong per peristiwa.
 * Peristiwanya banyak dan tersebar (bayar, OP, finalisasi, surat jalan,
 * status marketplace), bisa datang terlambat atau dibatalkan lewat void —
 * menghitung ulang dari keadaan membuat hasilnya selalu sama, dari jalan mana
 * pun ia dipicu. Tahapannya memakai OrderProgressService, sumber yang sama
 * dengan halaman lacak pesanan pembeli.
 *
 * Label hanya digeser PERISTIWA PESANAN, bukan pesan masuk — sejalan dengan
 * keputusan lama "label manual jangan ditimpa alur pesan". Label yang diganti
 * tangan bertahan sampai peristiwa pesanan berikutnya.
 */
class LabelPesananService
{
    // Label kerja yang dibuat lewat layar di server (bukan migrasi).
    public const TANYA_HARGA = 'tanya_harga';
    public const DESAIN      = 'desain';
    public const PRODUKSI    = 'produksi';
    public const PRINT       = 'cetak';

    // Label sistem dari migrasi Tahap 1–2.
    public const MENUNGGU_PEMBAYARAN = 'menunggu_pembayaran';
    public const MENUNGGU_DIKIRIM    = 'menunggu_dikirim';
    public const MENUNGGU_PELUNASAN  = 'menunggu_pelunasan';
    public const SELESAI             = CrmConversation::LABEL_SELESAI;

    /** Status OP yang berarti produksi SEDANG dikerjakan (belum final). */
    private const OP_BERJALAN = ['in_progress', 'partial', 'completed'];

    public function __construct(private OrderProgressService $progress)
    {
    }

    public function tautkan(CrmConversation $chat, SalesOrder $so, ?int $userId = null): void
    {
        DB::table('crm_pesanan_chat')->upsert([[
            'conversation_id' => $chat->id,
            'sales_order_id'  => $so->id,
            'user_id'         => $userId,
            'created_at'      => now(),
            'updated_at'      => now(),
        ]], ['sales_order_id'], ['conversation_id', 'user_id', 'updated_at']);

        $this->perbaruiUntukSo($so->id);
    }

    /**
     * Tautkan SO ke chat pelanggannya tanpa campur tangan — untuk pesanan yang
     * dibuat di LUAR chat (modul Sales, kasir), mis. orang pesan lewat WA lalu
     * SO-nya diketik di Sales. Tanpa tautan, labelnya tak pernah bergerak.
     *
     * Hanya bila jawabannya pasti: pelanggan punya TEPAT SATU chat. Pelanggan
     * marketplace & "Umum" (walk-in kasir) tidak pernah — mereka bukan orang
     * yang sedang chat. Yang ragu dibiarkan, tetap bisa ditautkan dari panel
     * Pesanan.
     *
     * @return int|null id chat yang ditautkan
     */
    public function tautkanOtomatis(SalesOrder $so): ?int
    {
        $chatId = $this->chatUntukTautanOtomatis($so);

        if (! $chatId) {
            return null;
        }

        DB::table('crm_pesanan_chat')->insertOrIgnore([
            'conversation_id' => $chatId,
            'sales_order_id'  => $so->id,
            'user_id'         => null,
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        return $chatId;
    }

    /** Chat tujuan tautan otomatis, atau null bila tidak pasti / sudah tertaut. */
    public function chatUntukTautanOtomatis(SalesOrder $so): ?int
    {
        if (! $so->customer_id || in_array($so->status, ['void', 'cancelled'], true)
            || DB::table('crm_pesanan_chat')->where('sales_order_id', $so->id)->exists()) {
            return null;
        }

        $pelanggan = DB::table('customers')->where('id', $so->customer_id)->first(['is_marketplace', 'code']);

        if (! $pelanggan || $pelanggan->is_marketplace || $pelanggan->code === 'UMUM') {
            return null;
        }

        $chatIds = CrmConversation::where('customer_id', $so->customer_id)->limit(2)->pluck('id');

        return $chatIds->count() === 1 ? (int) $chatIds->first() : null;
    }

    /**
     * Pesanan pelanggan yang lahir SEBELUM chat-nya dikenali — pembeli web yang
     * checkout dulu, baru menyapa lewat WA. Saat SO dibuat, chat itu belum
     * tertaut ke pelanggan (atau belum ada sama sekali), jadi tautkanOtomatis()
     * pulang tangan kosong dan SO-nya tak pernah dicoba lagi.
     *
     * Dipanggil begitu chat mendapat customer_id. Hanya pesanan 30 hari terakhir:
     * pelanggan lama yang baru pertama chat tidak perlu menyeret riwayat
     * bertahun-tahun ke kolom Pesanan.
     *
     * @return int[] id SO yang baru ditautkan
     */
    public function tautkanPesananTerbuka(CrmConversation $chat): array
    {
        if (! $chat->customer_id) {
            return [];
        }

        $tertaut = [];

        SalesOrder::where('customer_id', $chat->customer_id)
            ->whereNotIn('status', ['void', 'cancelled'])
            ->where('created_at', '>=', now()->subDays(30))
            ->whereNotExists(fn ($q) => $q->from('crm_pesanan_chat')->whereColumn('crm_pesanan_chat.sales_order_id', 'sales_orders.id'))
            ->orderBy('id')
            ->get()
            ->each(function (SalesOrder $so) use ($chat, &$tertaut) {
                // Aturan "tepat satu chat" tetap berlaku — pelanggan dengan dua
                // nomor WA dibiarkan dipilih manusia.
                if ($this->chatUntukTautanOtomatis($so) === $chat->id) {
                    $this->tautkan($chat, $so);
                    $tertaut[] = $so->id;
                }
            });

        return $tertaut;
    }

    /**
     * Nomor pesanan web ('2610-1181750') di pesan masuk → tautkan SO itu ke chat.
     *
     * Menutup kasus yang tak bisa dipecahkan lewat nomor HP: pembeli mengetik
     * nomor lain di checkout (nomor kantor, nomor keluarga) lalu chat dari WA
     * pribadinya (16 Okt 2026, Damaris). Nomor pesanan yang ia kirim sendiri
     * adalah bukti paling kuat bahwa pesanan itu miliknya.
     *
     * Hanya SO yang belum tertaut ke chat MANA PUN — tautan yang sudah ada
     * (otomatis atau pilihan admin) tidak pernah dirampas oleh pesan yang
     * kebetulan menyebut nomor pesanan orang lain.
     *
     * @return int[] id SO yang baru ditautkan
     */
    public function tautkanDariTeks(CrmConversation $chat, ?string $teks): array
    {
        if (! $teks) {
            return [];
        }

        // Format NumberGeneratorService::webOrderNumber(): ym-7 digit.
        preg_match_all('/(?<!\d)(\d{4})\s*-\s*(\d{7})(?!\d)/', $teks, $m, PREG_SET_ORDER);
        $nomor = collect($m)->map(fn ($x) => $x[1] . '-' . $x[2])->unique()->take(5);

        // Nomor pesanan marketplace (21 Nov 2026: pembeli marketplace mengirim desain lewat WA).
        // Shopee: 6 angka tanggal + 8 huruf/angka (SO `SP-<sn>`); TikTok/Tokopedia/Lazada:
        // 15–18 angka (SO `TT-<no>-…`, `TP-<no>-…`, `LZ-<no>-…`). Nomor HP paling panjang 13 angka.
        preg_match_all('/(?<![A-Z0-9])(\d{6}[A-Z0-9]{8})(?![A-Z0-9])/i', $teks, $sp);
        $shopee = collect($sp[1])->map(fn ($x) => 'SP-' . strtoupper($x))
            ->filter(fn ($x) => preg_match('/[A-Z]/', substr($x, 3)))->unique()->take(5);
        preg_match_all('/(?<!\d)(\d{15,18})(?!\d)/', $teks, $mp);
        $lain = collect($mp[1])->unique()->take(5);

        if ($nomor->isEmpty() && $shopee->isEmpty() && $lain->isEmpty()) {
            return [];
        }

        $tertaut = [];

        SalesOrder::where(function ($q) use ($nomor, $shopee, $lain) {
            $q->whereIn('order_number', $nomor)->orWhereIn('customer_po_number', $shopee);
            foreach ($lain as $no) {
                foreach (['TT', 'TP', 'LZ'] as $awalan) {
                    $q->orWhere('customer_po_number', 'like', $awalan . '-' . $no . '-%');
                }
            }
        })
            ->whereNotIn('status', ['void', 'cancelled'])
            ->whereNotExists(fn ($q) => $q->from('crm_pesanan_chat')->whereColumn('crm_pesanan_chat.sales_order_id', 'sales_orders.id'))
            ->get()
            ->each(function (SalesOrder $so) use ($chat, &$tertaut) {
                $this->tautkan($chat, $so);
                $tertaut[] = $so->id;

                // Chat yang masih Lead sekalian dikenali sebagai pembeli ini —
                // riwayat & pesanan berikutnya ikut tampil tanpa ditautkan lagi.
                if (! $chat->customer_id && $so->customer_id) {
                    $pelanggan = DB::table('customers')->where('id', $so->customer_id)->first(['is_marketplace', 'code']);

                    if ($pelanggan && ! $pelanggan->is_marketplace && $pelanggan->code !== 'UMUM') {
                        // save(), bukan saveQuietly(): observer chat ikut menautkan
                        // pesanan terbuka lain milik pelanggan yang sama.
                        $chat->forceFill(['customer_id' => $so->customer_id])->save();
                    }
                }
            });

        return $tertaut;
    }

    /**
     * Chat Shopee tujuan tautan otomatis SO `SP-<sn>`, lewat ID pembeli di salinan pesanan.
     * Null bila tak ada chatnya, SO sudah tertaut, batal, atau sudah Selesai — pesanan selesai
     * yang jadi terbaru membuat chat melompat ke Selesai lalu tertutup (lihat crm:tautkan-pesanan-lama).
     */
    public function chatUntukTautanShopee(SalesOrder $so): ?CrmConversation
    {
        $no = (string) $so->customer_po_number;
        if (! str_starts_with($no, 'SP-')
            || DB::table('crm_pesanan_chat')->where('sales_order_id', $so->id)->exists()) {
            return null;
        }

        $o = DB::table('shopee_orders')->where('order_sn', substr($no, 3))->whereNotNull('buyer_user_id')
            ->first(['shop_id', 'buyer_user_id']);
        $chat = $o ? CrmConversation::where('channel', CrmConversation::KANAL_SHOPEE)
            ->where('contact_key', (string) $o->buyer_user_id)
            ->where('business_number_id', (string) $o->shop_id)
            ->first() : null;
        if (! $chat) {
            return null;
        }

        $kode = $this->labelUntuk($so);

        return $kode && $kode !== self::SELESAI ? $chat : null;
    }

    /**
     * Tautkan SO Shopee ke chat pembelinya. Dipanggil hanya saat SO-nya lahir atau chatnya baru
     * muncul, supaya 'lepas' dihormati. TIDAK PERNAH melempar: sinkron pesanan & chat lebih penting.
     */
    public function tautkanPesananShopee(SalesOrder $so): bool
    {
        try {
            $chat = $this->chatUntukTautanShopee($so);
            if (! $chat) {
                return false;
            }
            $this->tautkan($chat, $so);

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    /** Chat Shopee baru muncul: tautkan pesanan pembelinya yang masih berjalan. */
    public function tautkanPesananPembeliShopee(CrmConversation $chat): void
    {
        $ids = app(ChatPesananService::class)->idPesananPembeliShopee($chat);

        SalesOrder::whereIn('id', $ids)->whereNotIn('status', ['void', 'cancelled'])
            ->orderBy('id')->get()
            ->each(fn (SalesOrder $so) => $this->tautkanPesananShopee($so));
    }

    public function lepas(CrmConversation $chat, SalesOrder $so): void
    {
        DB::table('crm_pesanan_chat')
            ->where('conversation_id', $chat->id)
            ->where('sales_order_id', $so->id)
            ->delete();
    }

    /** @return int[] id SO yang tertaut ke chat ini, terbaru dulu */
    public function idTertaut(CrmConversation $chat): array
    {
        return DB::table('crm_pesanan_chat')
            ->where('conversation_id', $chat->id)
            ->orderByDesc('sales_order_id')
            ->pluck('sales_order_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** Pesanan yang dihitung untuk "masih berjalan": dibuat dalam sekian hari terakhir. */
    public const HARI_PESANAN_BERJALAN = 90;

    /**
     * Chat ini masih punya pesanan yang belum tuntas? Dipakai LepasKeAiService: chat dengan
     * pesanan berjalan tetap dipegang admin, tidak dilepas ke AI (keputusan owner 7 Des 2026).
     *
     * Berjalan = belum batal dan labelnya (labelUntuk — sumber yang sama dengan label chat)
     * bukan Selesai: menunggu bayar, desain, print, produksi, menunggu dikirim/pelunasan.
     * Pesanan = yang tertaut ke chat, plus milik pelanggan ERP-nya (chat WA). Chat Shopee
     * tak punya customer_id — cukup yang tertaut.
     */
    public function adaPesananBerjalan(CrmConversation $chat): bool
    {
        $tertaut = $this->idTertaut($chat);
        if (! $tertaut && ! $chat->customer_id) {
            return false;
        }

        return SalesOrder::query()
            ->where(fn ($q) => $q
                ->whereIn('id', $tertaut ?: [0])
                ->when($chat->customer_id, fn ($w) => $w->orWhere('customer_id', $chat->customer_id)))
            ->whereNotIn('status', ['void', 'cancelled'])
            ->where('order_date', '>=', now()->subDays(self::HARI_PESANAN_BERJALAN)->toDateString())
            ->get()
            ->contains(fn (SalesOrder $so) => ! in_array($this->labelUntuk($so), [null, self::SELESAI], true));
    }

    /**
     * Dipanggil observer setiap kali SO, pembayaran, OP, surat jalan, atau
     * status marketplace berubah. TIDAK PERNAH melempar: label chat adalah
     * pelengkap, dan kegagalannya tidak boleh menggagalkan posting pembayaran
     * atau sinkron marketplace yang memicunya.
     */
    public function perbaruiUntukSo(?int $soId): void
    {
        if (! $soId) {
            return;
        }

        try {
            $chatId = DB::table('crm_pesanan_chat')->where('sales_order_id', $soId)->value('conversation_id');

            if (! $chatId) {
                return;
            }

            // Hanya pesanan TERBARU di chat itu yang menggerakkan labelnya.
            $terbaru = (int) DB::table('crm_pesanan_chat')->where('conversation_id', $chatId)->max('sales_order_id');

            if ($terbaru !== (int) $soId) {
                return;
            }

            $so   = SalesOrder::find($soId);
            $chat = CrmConversation::find($chatId);
            $kode = $so ? $this->labelUntuk($so) : null;

            // Distributor tetap berlabel Distributor; kode yang belum dibuat di
            // layar Label dilewati daripada memasang tulisan mentah.
            if (! $chat || ! $kode || $chat->is_distributor || $chat->queue_state === $kode
                || ! CrmLabel::where('kode', $kode)->exists()) {
                return;
            }

            $chat->forceFill(['queue_state' => $kode])->save();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Label untuk satu pesanan, atau null bila label tidak perlu diubah
     * (pesanan batal/void).
     */
    public function labelUntuk(SalesOrder $so): ?string
    {
        if (in_array($so->status, ['void', 'cancelled'], true)) {
            return null;
        }

        $mp = JubelioOrderLink::where('sales_order_id', $so->id)->first();

        if ($mp) {
            return $this->labelMarketplace($so, $mp);
        }

        if ($so->status === 'draft') {
            return self::MENUNGGU_PEMBAYARAN;
        }

        $p = $this->progress->for($so);

        if (! empty($p['cancelled'])) {
            return null;
        }

        /*
         * "Diserahkan ke kurir / diserahkan ke pelanggan = Selesai" (disepakati):
         * tahap `kirim` (resi terbit / dalam perjalanan) sudah dihitung selesai,
         * bukan menunggu kabar sampai — sesudah itu tak ada lagi yang bisa kita
         * kerjakan, dan chatnya tutup sendiri 3 hari kemudian.
         */
        if (in_array($p['current'], ['kirim', 'selesai'], true)) {
            return self::SELESAI;
        }

        if ($p['current'] === 'bayar') {
            return self::MENUNGGU_PEMBAYARAN;
        }

        if (! $this->adaItemCustom($so)) {
            return self::MENUNGGU_DIKIRIM;
        }

        $tahap = $this->tahapProduksi($so);

        if ($tahap !== 'final') {
            return $tahap === 'berjalan' ? self::PRODUKSI : self::DESAIN;
        }

        return ($p['payment']['state'] ?? null) === 'dp' ? self::MENUNGGU_PELUNASAN : self::MENUNGGU_DIKIRIM;
    }

    /**
     * Pesanan marketplace — sudah lunas di marketplace, jadi tahap pembayaran &
     * pelunasan dilewati (disepakati 8 Okt 2026).
     *
     * Alur custom dikenali dari ADANYA OP, bukan hanya tanda produk custom: di
     * data server 154 OP terbit dari pesanan marketplace, padahal hanya 4
     * pesanan yang SKU-nya bertanda made-to-order — order custom via
     * marketplace umumnya tercatat dengan SKU biasa. Tanpa OP & tanpa produk
     * custom = pesanan yang butuh desain/print (Print).
     */
    private function labelMarketplace(SalesOrder $so, JubelioOrderLink $mp): string
    {
        if ($mp->shipped_at || $mp->mp_completed_at || $mp->wms_completed_at) {
            return self::SELESAI;
        }

        $tahap = $this->tahapProduksi($so);

        return match (true) {
            $tahap === 'final'        => self::MENUNGGU_DIKIRIM,
            $tahap === 'berjalan'     => self::PRODUKSI,
            $tahap === 'menunggu',
            $this->adaItemCustom($so) => self::DESAIN,
            default                   => self::PRINT,
        };
    }

    /**
     * Satu item custom saja sudah menjadikan seluruh pesanan alur custom.
     * Preorder umum (bukan made-to-order) ikut alur custom juga — barangnya
     * tetap harus diproduksi dulu, dan "Menunggu Dikirim" sesudah bayar akan
     * menyesatkan (disepakati 9 Okt 2026).
     */
    private function adaItemCustom(SalesOrder $so): bool
    {
        return $so->items()->whereHas('product', fn ($q) => $q->where('sale_type', 'preorder'))->exists();
    }

    /**
     * Keadaan order produksi pesanan ini: 'tidak_ada' | 'menunggu' |
     * 'berjalan' | 'final'.
     *
     * "Menunggu" (OP ada tapi belum dikerjakan) dihitung tahap Desain: OP
     * preorder lahir otomatis begitu DP diterima, jadi "OP sudah terbit" tidak
     * bisa jadi penanda produksi — tahap Desain akan selalu terlewati. Yang
     * dipakai: OP mulai dikerjakan (disepakati 8 Okt 2026).
     */
    private function tahapProduksi(SalesOrder $so): string
    {
        $op = $so->productionOrders()->where('status', '!=', 'cancelled')->pluck('status');

        return match (true) {
            $op->isEmpty() => 'tidak_ada',
            $op->every(fn ($s) => $s === 'finalized') => 'final',
            $op->contains(fn ($s) => in_array($s, [...self::OP_BERJALAN, 'finalized'], true)) => 'berjalan',
            default => 'menunggu',
        };
    }
}
