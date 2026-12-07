<?php

namespace App\Modules\CRM\Services;

use App\Models\CrmSetting;
use App\Modules\CRM\Agents\AgenPrompt;
use App\Modules\CRM\Models\CrmConversation;
use App\Modules\CRM\Models\CrmMessage;
use App\Modules\CRM\Models\CrmSapaDesain;
use App\Modules\Marketplace\Shopee\Services\ShopeeSapaPembeliService;
use App\Modules\POS\Services\FulfillmentReadinessService;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Services\SalesOrderStockCheck;
use App\Modules\Tasks\MejaKerja\MejaKerjaService;
use App\Modules\Tasks\MejaKerja\Skills\DesainSkill;
use App\Modules\Tasks\Models\Task;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Sapaan request tulisan/nama instansi (keputusan owner 7 Des 2026).
 *
 * Pesanan Shopee Kotak Saran (KS-) / Box Charger (BC-) — semua variannya sudah gratis request
 * nama instansi — yang catatan pembelinya kosong dan pembelinya tidak pernah chat, disapa
 * otomatis lewat chat Shopee: ada request atau tidak? Tak dibalas sampai jam 12.00 → kartu
 * Desain maju ke Print & tempel dengan tanda STIKER STANDAR (tanpa nama instansi).
 *
 * Tidak disapa (admin yang menangani seperti biasa):
 *  - ada catatan pembeli apa pun ("polos saja", "tambah bubble wrap" pun dibaca manusia);
 *  - pembeli menulis chat dalam HARI_CHAT_SEBELUM hari sebelum order, atau toko sudah chat
 *    pembeli sejak order (admin sudah menyapa);
 *  - pesanan berisi produk desain lain (NM +print, FF foto — keputusan owner: manual);
 *  - Tokopedia/TikTok/Lazada: tak bisa menyapa lewat API.
 *
 * Box Charger PREORDER (keputusan owner 8 Des 2026) — dua pesan: saat order disapa TANPA tenggat
 * (status tunggu_stok); begitu barangnya siap (stok ada / produksi selesai — gerbang packing
 * SalesOrderStockCheck::shortagesForFulfillment) disapa lagi dengan tenggat jam 12.00 hari kerja
 * berikutnya. Pesanan campur KS+BC ikut alur BC (dikirim bersama). Batas di bawah hanya KS.
 *
 * Batas KS (keputusan owner 7 Des 2026): disapa sebelum 10.00 → 12.00 hari itu; 10.00–12.00 →
 * 14.00 hari itu; sesudah 12.00 (atau di hari libur) → 12.00 hari kerja berikutnya. Batas kirim Shopee yang lebih awal memajukannya (JAM_CADANGAN jam
 * sebelum batas kirim). Pembeli membalas → otomasi berhenti, chatnya ditangani Saran AI &
 * Admin Desain seperti biasa. Tidak ada pesan susulan setelah batas (sudah disebut di sapaan).
 *
 * Dijalankan penjadwal tiap 5 menit (crm:sapa-desain).
 */
class SapaDesainService
{
    public const JAM_BATAS       = 12;
    public const JAM_SAPA_AKHIR  = 10;
    /** Disapa JAM_SAPA_AKHIR–JAM_BATAS → batasnya jam ini, hari yang sama. */
    public const JAM_BATAS_SIANG = 14;
    public const JAM_CADANGAN    = 2;
    public const HARI_CHAT_SEBELUM = 14;
    /** Pesanan setua ini tak disapa lagi (mis. ID pembeli tak kunjung tertarik). */
    private const JAM_MAKS_UMUR  = 24;

    private const SKU = ['KS-', 'BC-'];

    public function __construct(private ShopeeSapaPembeliService $sapa, private MejaKerjaService $meja) {}

    public function aktif(): bool
    {
        return (bool) CrmSetting::for('sapa_desain')->is_enabled;
    }

    private function mulai(): ?Carbon
    {
        $m = CrmSetting::for('sapa_desain')->config['mulai'] ?? null;

        return $m ? Carbon::parse($m) : null;
    }

    /** @return array{disapa:int, dibalas:int, standar:int} */
    public function jalankan(): array
    {
        $hasil = ['disapa' => 0, 'dibalas' => 0, 'standar' => 0];
        if (!$this->aktif()) return $hasil;

        foreach ($this->calon() as $so) {
            if ($this->proses($so)) $hasil['disapa']++;
        }

        CrmSapaDesain::whereIn('status', [CrmSapaDesain::DISAPA, CrmSapaDesain::TUNGGU_STOK])->orderBy('id')->get()
            ->each(function (CrmSapaDesain $s) use (&$hasil) {
                $akhir = $this->periksa($s);
                if ($akhir === CrmSapaDesain::DIBALAS) $hasil['dibalas']++;
                if ($akhir === CrmSapaDesain::STANDAR) $hasil['standar']++;
            });

        return $hasil;
    }

    /* ------------------------------------------------------------------ menyapa */

    /** SO Shopee berisi KS/BC yang belum pernah ditimbang. */
    private function calon(): \Illuminate\Support\Collection
    {
        $sejak = now()->subHours(self::JAM_MAKS_UMUR);
        if (($m = $this->mulai()) && $m->gt($sejak)) $sejak = $m;

        return SalesOrder::query()
            ->where('status', 'confirmed')
            ->where('customer_po_number', 'like', 'SP-%')
            ->where('created_at', '>=', $sejak)
            ->whereHas('items.product', fn ($q) => $q->where(fn ($w) => collect(self::SKU)->each(fn ($p) => $w->orWhere('sku', 'like', $p . '%'))))
            ->whereNotExists(fn ($q) => $q->from('crm_sapa_desain as sd')->whereColumn('sd.sales_order_id', 'sales_orders.id'))
            ->with('items.product')
            ->orderBy('id')
            ->get();
    }

    /** true bila sapaan terkirim. Syarat sementara yang belum terpenuhi → dicoba lagi jalan berikutnya. */
    private function proses(SalesOrder $so): bool
    {
        if ($alasan = $this->alasanLewati($so)) {
            $this->catat($so, CrmSapaDesain::DILEWATI, $alasan);

            return false;
        }

        $sn = substr((string) $so->customer_po_number, 3);
        $order = DB::table('shopee_orders')->where('order_sn', $sn)->first(['buyer_user_id', 'dibuat_shopee_at']);
        if (!$order || !$order->buyer_user_id) return false;   // tunggu tarikan pesanan Shopee berikutnya

        $waktuOrder = Carbon::parse($order->dibuat_shopee_at ?? $so->created_at);
        $cid = $this->sapa->percakapanCrm($sn);
        $chat = $cid ? CrmConversation::find($cid) : null;
        if ($chat) {
            if ($chat->messages()->where('direction', CrmMessage::MASUK)->where('sent_at', '>=', $waktuOrder->copy()->subDays(self::HARI_CHAT_SEBELUM))->exists()) {
                $this->catat($so, CrmSapaDesain::DILEWATI, 'Pembeli sudah chat — ditangani admin.', $cid);

                return false;
            }
            if ($chat->messages()->where('direction', CrmMessage::KELUAR)->where('sent_at', '>=', $waktuOrder)->exists()) {
                $this->catat($so, CrmSapaDesain::DILEWATI, 'Toko sudah chat pembeli sejak order.', $cid);

                return false;
            }
        }

        $disapa = now();
        $bc = $this->adaBc($so);
        $batas = $bc ? null : $this->batas($disapa, $this->batasKirim($so));
        $teks = $bc ? $this->teksBcAwal() : $this->teks($so, $batas, $disapa);

        $kirim = $chat ? $this->kirimKeChatLama($chat, $teks) : $this->sapa->sapa($sn, $teks);
        if ($kirim['error']) {
            $this->catat($so, CrmSapaDesain::GAGAL, mb_substr('Sapaan gagal: ' . $kirim['error'], 0, 255), $cid, $teks);
            $this->catatKartu($so->id, 'Sapaan request nama instansi GAGAL terkirim — sapa pembeli manual. ' . $kirim['error']);

            return false;
        }

        CrmSapaDesain::create([
            'sales_order_id'  => $so->id,
            'conversation_id' => $kirim['conversation_id'] ?? $cid,
            'status'          => $bc ? CrmSapaDesain::TUNGGU_STOK : CrmSapaDesain::DISAPA,
            'teks'            => $teks,
            'disapa_at'       => $disapa,
            'batas_at'        => $batas,
        ]);
        $this->catatKartu($so->id, $bc
            ? 'Disapa otomatis (Box Charger preorder): ada request nama instansi? Tanpa tenggat — tenggat dikirim saat barang siap.'
            : 'Disapa otomatis: ada request nama instansi? Batas balasan ' . $batas->format('d/m H:i') . ', lewat itu stiker standar.');

        return true;
    }

    private function alasanLewati(SalesOrder $so): ?string
    {
        if (trim((string) $so->notes) !== '') return 'Ada catatan pembeli — dibaca admin.';
        if ($so->desain_gambar) return 'Diserahkan ke Desain gambar.';

        // Produk desain lain (NM +print, FF foto, …) ditangani manual — keputusan owner 7 Des 2026.
        $lain = collect(app(DesainSkill::class)->polaSku())
            ->reject(fn ($p) => collect(self::SKU)->contains(fn ($k) => str_starts_with($p, $k)));
        foreach ($so->items as $i) {
            $sku = (string) $i->product?->sku;
            if ($lain->contains(fn ($p) => $this->cocokLike($sku, $p))) return "Berisi produk desain lain ($sku) — manual.";
        }

        return null;
    }

    private function cocokLike(string $nilai, string $pola): bool
    {
        $re = '/^' . str_replace(['%', '_'], ['.*', '.'], preg_quote($pola, '/')) . '$/i';
        // preg_quote meloloskan % dan _ apa adanya, jadi penggantian di atas tetap berlaku.
        return (bool) preg_match($re, $nilai);
    }

    /**
     * Chat Shopee yang sudah ada (pembeli pernah chat lama sekali): kirim teks di percakapan itu.
     * Status chat dikembalikan seperti semula — chat terbuka lagi saat pembeli membalas.
     *
     * @return array{conversation_id:?int, error:?string}
     */
    private function kirimKeChatLama(CrmConversation $c, string $teks): array
    {
        [$status, $tutup] = [$c->status, $c->closed_at];
        $h = app(CrmReplyService::class)->balas($c, $teks);
        if (!($h['success'] ?? false)) return ['conversation_id' => $c->id, 'error' => (string) ($h['error'] ?? '?')];

        $c->refresh()->forceFill(['status' => $status, 'closed_at' => $tutup])->save();

        return ['conversation_id' => $c->id, 'error' => null];
    }

    /** Batas balasan pembeli. */
    public function batas(Carbon $disapa, ?Carbon $batasKirim): Carbon
    {
        $hari = $disapa->copy()->startOfDay();
        $jam = (int) $disapa->format('H');
        $libur = AgenPrompt::hariLibur($hari);

        if (!$libur && $jam < self::JAM_SAPA_AKHIR) {
            $batas = $hari->setTime(self::JAM_BATAS, 0);
        } elseif (!$libur && $jam < self::JAM_BATAS) {
            $batas = $hari->setTime(self::JAM_BATAS_SIANG, 0);
        } else {
            do {
                $hari->addDay();
            } while (AgenPrompt::hariLibur($hari) && $hari->lt($disapa->copy()->addDays(14)));
            $batas = $hari->setTime(self::JAM_BATAS, 0);
        }

        if ($batasKirim && $batas->gt($aman = $batasKirim->copy()->subHours(self::JAM_CADANGAN))) {
            $batas = $aman->max($disapa->copy()->addHour())->startOfMinute();
        }

        return $batas;
    }

    /** Batas BC: jam JAM_BATAS hari kerja berikutnya setelah barang siap, dimajukan oleh batas kirim. */
    public function batasBc(Carbon $siap, ?Carbon $batasKirim): Carbon
    {
        $hari = $siap->copy()->startOfDay();
        do {
            $hari->addDay();
        } while (AgenPrompt::hariLibur($hari) && $hari->lt($siap->copy()->addDays(14)));
        $batas = $hari->setTime(self::JAM_BATAS, 0);

        if ($batasKirim && $batas->gt($aman = $batasKirim->copy()->subHours(self::JAM_CADANGAN))) {
            $batas = $aman->max($siap->copy()->addHour())->startOfMinute();
        }

        return $batas;
    }

    private function adaBc(SalesOrder $so): bool
    {
        return $so->items->contains(fn ($i) => str_starts_with((string) $i->product?->sku, 'BC-'));
    }

    /** Barang BC sudah ada (gerbang packing): stok cukup atau produksi selesai. */
    private function barangSiap(SalesOrder $so): bool
    {
        $so->loadMissing('items.product');

        return empty(app(SalesOrderStockCheck::class)->shortagesForFulfillment([$so])[$so->id] ?? []);
    }

    /** Pesan kedua BC: barang siap → tanya lagi dengan tenggat. */
    private function sapaBcSiap(CrmSapaDesain $s, SalesOrder $so, ?int $cid): void
    {
        if (!$this->barangSiap($so)) return;
        $chat = $cid ? CrmConversation::find($cid) : null;
        if (!$chat) return;   // percakapan belum tersalin dari Shopee — coba lagi jalan berikutnya

        $siap = now();
        $batas = $this->batasBc($siap, $this->batasKirim($so));
        $teks = 'Halo kak, pesanan Box Charger kakak sudah siap kami proses. Apakah ada request tulisan atau nama instansi? '
            . 'Kalau ada, silakan kirim lewat chat ini ya. Bila sampai ' . $this->kapan($batas, $siap)
            . ' belum ada balasan, pesanan kami proses dengan stiker standar tanpa nama instansi. Terima kasih kak 🙏';

        $kirim = $this->kirimKeChatLama($chat, $teks);
        if ($kirim['error']) {
            $this->akhiri($s, CrmSapaDesain::GAGAL, 'Sapaan kedua (barang siap) gagal: ' . $kirim['error']);
            $this->catatKartu($so->id, 'Sapaan kedua Box Charger GAGAL terkirim — tanyakan request nama instansi manual. ' . $kirim['error']);

            return;
        }

        $s->update(['status' => CrmSapaDesain::DISAPA, 'batas_at' => $batas, 'teks' => trim($s->teks . "\n---\n" . $teks)]);
        $this->catatKartu($so->id, 'Barang siap — disapa lagi: batas balasan ' . $batas->format('d/m H:i') . ', lewat itu stiker standar.');
    }

    public function teksBcAwal(): string
    {
        return 'Halo kak, terima kasih sudah order Box Charger di Noud Acrylic. Pesanan ini sudah gratis request tulisan/nama instansi. '
            . 'Kalau ingin request tulisan atau nama instansi, silakan kirim lewat chat ini ya. Terima kasih kak 🙏';
    }

    private function batasKirim(SalesOrder $so): ?Carbon
    {
        $d = app(FulfillmentReadinessService::class)->batasKirim(collect([$so]))[$so->id]['deadline'] ?? null;

        return $d ? Carbon::parse($d) : null;
    }

    public function teks(SalesOrder $so, Carbon $batas, Carbon $disapa): string
    {
        $sku = $so->items->map(fn ($i) => (string) $i->product?->sku);
        $produk = collect([
            $sku->contains(fn ($s) => str_starts_with($s, 'KS-')) ? 'Kotak Saran' : null,
            $sku->contains(fn ($s) => str_starts_with($s, 'BC-')) ? 'Box Charger' : null,
        ])->filter()->implode(' dan ');

        $kapan = $this->kapan($batas, $disapa);

        return "Halo kak, terima kasih sudah order $produk di Noud Acrylic. Pesanan ini sudah gratis request tulisan/nama instansi. "
            . 'Apakah kakak ingin request tulisan atau nama instansi? Kalau ada, silakan kirim lewat chat ini ya. '
            . "Bila sampai $kapan belum ada balasan, pesanan kami proses dengan stiker standar tanpa nama instansi. Terima kasih kak 🙏";
    }

    private function kapan(Carbon $batas, Carbon $dari): string
    {
        $jam = 'jam ' . $batas->format('H.i');

        return match (true) {
            $batas->isSameDay($dari)                 => "$jam hari ini",
            $batas->isSameDay($dari->copy()->addDay()) => "besok $jam",
            default                                  => 'hari ' . $batas->locale('id')->translatedFormat('l') . " $jam",
        };
    }

    /* ------------------------------------------------------------ menunggu balasan */

    private function periksa(CrmSapaDesain $s): ?string
    {
        $so = SalesOrder::find($s->sales_order_id);
        $terkirim = $so && DB::table('sales_deliveries')->where('sales_order_id', $so->id)->where('status', 'posted')->exists();
        if (!$so || $so->status === 'void' || $terkirim) {
            return $this->akhiri($s, CrmSapaDesain::BATAL, $terkirim ? 'Pesanan sudah dikirim.' : 'Pesanan dibatalkan.');
        }

        $cid = $s->conversation_id ?: $this->sapa->percakapanCrm(substr((string) $so->customer_po_number, 3));
        if ($cid && !$s->conversation_id) $s->update(['conversation_id' => $cid]);

        if ($cid && CrmMessage::where('conversation_id', $cid)->where('direction', CrmMessage::MASUK)->where('sent_at', '>=', $s->disapa_at)->exists()) {
            $this->catatKartu($so->id, 'Pembeli membalas sapaan request nama instansi — cek chatnya.');

            return $this->akhiri($s, CrmSapaDesain::DIBALAS, 'Pembeli membalas.');
        }
        if (trim((string) $so->notes) !== '') {
            return $this->akhiri($s, CrmSapaDesain::DIBALAS, 'Catatan pembeli terisi setelah disapa.');
        }

        if ($s->status === CrmSapaDesain::TUNGGU_STOK) {
            $this->sapaBcSiap($s, $so, $cid);

            return null;
        }

        if ($s->batas_at->isFuture()) return null;

        return $this->akhiri($s, CrmSapaDesain::STANDAR, $this->standarkanKartu($so->id));
    }

    /**
     * Kartu Desain → tahap Print & tempel bertanda STIKER STANDAR. Kartu yang sudah lewat tahap
     * desain (admin menyetujui sesuatu) tidak disentuh.
     */
    private function standarkanKartu(int $soId): string
    {
        $t = $this->kartuDesain($soId);
        if (!$t) return 'Lewat batas — stiker standar (kartu Desain tidak ditemukan).';
        if (($t->meta['tahap'] ?? null) !== null) return 'Lewat batas — kartu Desain sudah lewat tahap desain, tidak diubah.';

        $catatan = 'STIKER STANDAR tanpa nama instansi: pembeli tidak membalas sapaan sampai batas.';
        $t->forceFill([
            'title'       => mb_substr('Stiker standar — ' . $t->title, 0, 255),
            'description' => trim($catatan . "\n" . $t->description),
            'meta'        => array_merge($t->meta ?? [], ['tahap' => 'cetak', 'stiker_standar' => true]),
        ])->save();
        $this->catatKartu($soId, $catatan . ' Lanjut print & tempel.', $t);

        return 'Lewat batas — kartu Desain maju ke Print & tempel (stiker standar).';
    }

    private function kartuDesain(int $soId): ?Task
    {
        return Task::where('skill', 'desain')->where('taskable_type', SalesOrder::class)->where('taskable_id', $soId)
            ->whereIn('status', ['open', 'in_progress', 'pending'])->latest('id')->first();
    }

    private function catatKartu(int $soId, string $teks, ?Task $t = null): void
    {
        if ($t ??= $this->kartuDesain($soId)) $this->meja->catatRiwayat($t, $teks);
    }

    private function akhiri(CrmSapaDesain $s, string $status, string $alasan): string
    {
        $s->update(['status' => $status, 'alasan' => mb_substr($alasan, 0, 255), 'selesai_at' => now()]);

        return $status;
    }

    private function catat(SalesOrder $so, string $status, string $alasan, ?int $cid = null, ?string $teks = null): void
    {
        CrmSapaDesain::create([
            'sales_order_id' => $so->id, 'conversation_id' => $cid, 'status' => $status,
            'alasan' => mb_substr($alasan, 0, 255), 'teks' => $teks, 'selesai_at' => now(),
        ]);
    }
}
