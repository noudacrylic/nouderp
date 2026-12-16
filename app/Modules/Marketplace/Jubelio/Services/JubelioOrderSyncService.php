<?php

namespace App\Modules\Marketplace\Jubelio\Services;

use App\Core\Inventory\Product;
use App\DTO\SalesInvoiceDTO;
use App\DTO\SalesInvoiceItemDTO;
use App\DTO\SalesReturnDTO;
use App\Enums\SalesOrderStatus;
use App\Models\Customer;
use App\Models\MarketplaceConfig;
use App\Modules\Marketplace\Jubelio\Models\JubelioChannelMap;
use App\Modules\Marketplace\Jubelio\Models\JubelioOrderLink;
use App\Modules\Marketplace\Jubelio\Models\JubelioSetting;
use App\Modules\Marketplace\Jubelio\Models\JubelioSyncLog;
use App\Modules\Notifications\Services\WebPushNotifier;
use App\Modules\Sales\Models\MitraDropship;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Models\SalesOrderItem;
use App\Modules\Sales\Models\SalesReturn;
use App\Modules\Sales\Services\CustomerPaymentService;
use App\Modules\Sales\Services\MitraDropshipService;
use App\Modules\Sales\Services\SalesDeliveryService;
use App\Modules\Sales\Services\SalesInvoiceService;
use App\Modules\Sales\Services\SalesOrderService;
use App\Modules\Sales\Services\SalesReturnService;
use App\Services\NumberGeneratorService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Sinkron pesanan Jubelio → dokumen penjualan ERP. Dipanggil oleh cron & webhook
 * (jalur kode tunggal). Idempotent per pesanan via tabel jubelio_order_links.
 *
 * Alur tahap (kumulatif, tiap tahap dijaga flag idempotensi):
 *   dibayar (is_paid)        → buat SO (posting) + Bayar DP
 *   terkirim (is_shipped)    → buat Surat Jalan (post)
 *   selesai (marked/received)→ buat Invoice (post) → MarketplaceEngine settle ke saldo MP
 *   retur                    → buat SalesReturn DRAFT dari SO (tidak di-post; tunggu cek barang)
 */
class JubelioOrderSyncService
{
    /**
     * Cutoff auto-faktur Jubelio. Order yang dikirim langsung oleh channel (tanpa lewat
     * tombol "Proses Pesanan"/WMS) tidak punya Faktur Jubelio → Jubelio menahan reservasi
     * sehingga "stok tersedia"-nya minus. Sejak tanggal ini, cron membuatkan Faktur Jubelio
     * otomatis saat order selesai. Order LAMA (backlog) yang masuk sebelum tanggal ini
     * SENGAJA dilewati — fakturnya dibuat manual oleh user.
     */
    private const JUBELIO_INVOICE_AUTOCREATE_SINCE = '2026-06-24 12:50:00';

    public function __construct(
        protected JubelioClient $client,
        protected SalesOrderService $orderService,
        protected CustomerPaymentService $paymentService,
        protected SalesDeliveryService $deliveryService,
        protected SalesInvoiceService $invoiceService,
        protected SalesReturnService $returnService,
    ) {}

    /**
     * Pesanan yang sudah ditarik detailnya dalam SATU run cron (id → true). Pass-pass
     * sync-orders saling tumpang-tindih (in-flight ⊂ rekonsiliasi, ready ∩ belum bayar) —
     * tanpa ini ratusan pesanan di-fetch 2x per run. Direset di awal syncOrders().
     */
    private array $syncedThisRun = [];

    /** Batas pesanan shipped/returned yang dicek-ulang per run (sisanya giliran run berikut). */
    private const RECONCILE_ROTATE_BATCH = 120;

    private function setting(): JubelioSetting
    {
        return JubelioSetting::singleton();
    }

    private function mitraSvc(): MitraDropshipService
    {
        return app(MitraDropshipService::class);
    }

    /** SO ini milik customer mitra dropship (aktif)? */
    private function soMilikMitra(int $salesOrderId): bool
    {
        $customerId = SalesOrder::whereKey($salesOrderId)->value('customer_id');

        return $this->mitraSvc()->untukCustomer($customerId ? (int) $customerId : null) !== null;
    }

    /**
     * Terbitkan faktur pesanan mitra dropship yang sudah SELESAI tapi belum berfaktur — mis.
     * harga belinya baru diisi setelah pesanan selesai. Daftar "completed" tak menarik ulang
     * pesanan yang sudah tercatat selesai, jadi coba ulangnya lewat sini, tanpa panggil API.
     *
     * @return int jumlah pesanan yang kini berfaktur
     */
    public function terbitkanFakturMitraTertunda(?int $customerId = null): int
    {
        $customerIds = MitraDropship::where('is_active', true)
            ->when($customerId, fn ($q) => $q->where('customer_id', $customerId))
            ->pluck('customer_id');
        if ($customerIds->isEmpty()) {
            return 0;
        }

        $links = JubelioOrderLink::query()
            ->where('last_status', 'completed')
            ->where('sj_created', true)
            ->where('invoice_posted', false)
            ->whereIn('sales_order_id', SalesOrder::whereIn('customer_id', $customerIds)
                ->where('status', '!=', SalesOrderStatus::VOID->value)->select('id'))
            ->get();

        $n = 0;
        foreach ($links as $link) {
            try {
                if ($this->tagihkanPesananMitra($link)) {
                    $n++;
                }
            } catch (\Throwable $e) {
                Log::error('Faktur mitra tertunda gagal', ['link' => $link->id, 'error' => $e->getMessage()]);
            }
        }

        return $n;
    }

    /** Sedang menerbitkan faktur Rp0 (barang hilang/rusak tanggungan Noud) — lewati pelengkap harga. */
    private bool $fakturMitraNol = false;

    public const PENYELESAIAN_MITRA = [
        'ditagih_partner' => 'Ditagih ke partner',
        'noud_kembali'    => 'Tanggungan Noud · barang kembali',
        'noud_hilang'     => 'Tanggungan Noud · barang tidak kembali',
    ];

    /**
     * Keputusan admin atas pesanan mitra yang barangnya sudah keluar tapi tak akan "selesai"
     * (retur / batal setelah diserahkan kurir), sesuai kesepakatan tanggungan:
     *  - ditagih_partner: bukan kesalahan Noud → tagih harga beli seperti biasa;
     *  - noud_kembali: salah produksi/kirim, barang kembali ke Noud → Surat Jalan & SO di-void,
     *    stok kembali, tak ada tagihan;
     *  - noud_hilang: salah Noud, barang tak kembali → faktur Rp0 supaya HPP & Persediaan
     *    tetap terbukukan (kerugian Noud), partner tak ditagih.
     */
    public function selesaikanPesananMitra(JubelioOrderLink $link, string $cara): bool
    {
        if (!array_key_exists($cara, self::PENYELESAIAN_MITRA)) {
            throw new \InvalidArgumentException('Cara penyelesaian tidak dikenal.');
        }
        if (!$link->sales_order_id || !$this->soMilikMitra((int) $link->sales_order_id)) {
            return false;
        }

        if ($cara === 'ditagih_partner') {
            $ok = $this->tagihkanPesananMitra($link);
        } elseif ($cara === 'noud_hilang') {
            $ok = DB::transaction(function () use ($link) {
                $so = SalesOrder::with('items')->lockForUpdate()->find($link->sales_order_id);
                if (!$so || $link->fresh()->invoice_posted) {
                    return false;
                }
                foreach ($so->items as $item) {
                    $item->forceFill(['unit_price' => 0, 'net_unit_price' => 0, 'line_subtotal' => 0, 'line_total' => 0])->save();
                }
                $so->forceFill(['subtotal' => 0, 'grand_total' => 0])->save();

                $this->fakturMitraNol = true;
                try {
                    return $this->tagihkanPesananMitra($link);
                } finally {
                    $this->fakturMitraNol = false;
                }
            });
        } else { // noud_kembali
            $ok = DB::transaction(function () use ($link) {
                $locked = JubelioOrderLink::where('id', $link->id)->lockForUpdate()->first();
                $so = SalesOrder::find($locked?->sales_order_id);
                if (!$locked || !$so || $locked->invoice_posted || $so->status === 'void') {
                    return false;
                }
                $sjAktif = \App\Modules\Sales\Models\SalesDelivery::where('sales_order_id', $so->id)->where('status', 'posted')->get();
                foreach ($sjAktif as $sj) {
                    app(\App\Modules\Sales\Services\SalesDeliveryService::class)->voidDelivery($sj);
                }
                \App\Core\Inventory\StockReservation::where('sales_order_id', $so->id)->update(['status' => 'cancelled']);
                $this->cancelAutoPreorderProductions($so);
                $so->status = 'void';
                $so->save();

                return true;
            });
        }

        if ($ok) {
            JubelioOrderLink::whereKey($link->id)->update(['mitra_penyelesaian' => $cara]);
            JubelioSyncLog::record(JubelioSyncLog::TYPE_ORDER, JubelioSyncLog::OK, 'Pesanan ' . ($link->jubelio_salesorder_no ?: $link->jubelio_salesorder_id), [
                'reference'             => $link->jubelio_salesorder_no,
                'jubelio_salesorder_id' => $link->jubelio_salesorder_id,
                'message'               => 'Pesanan mitra diselesaikan: ' . self::PENYELESAIAN_MITRA[$cara] . '.',
            ]);
        }

        return $ok;
    }

    /**
     * Tagihkan satu pesanan mitra yang barangnya sudah keluar — dipakai coba ulang otomatis
     * (pesanan selesai) dan tombol manual (pesanan yang tak akan pernah "selesai" tapi tetap
     * tanggungan partner, mis. retur karena pembeli berubah pikiran).
     *
     * @return bool true bila pesanan kini berfaktur
     */
    public function tagihkanPesananMitra(JubelioOrderLink $link): bool
    {
        return DB::transaction(function () use ($link) {
            $locked = JubelioOrderLink::where('id', $link->id)->lockForUpdate()->first();
            if (!$locked || !$locked->sales_order_id || !$locked->sj_created || $locked->invoice_posted) {
                return false;
            }
            if (!$this->soMilikMitra((int) $locked->sales_order_id)) {
                return false;
            }
            $this->ensureInvoice([], $locked);

            return (bool) $locked->invoice_posted;
        });
    }

    /** syncOrderById, tapi sekali saja per run; panggilan ulang membaca link dari DB. */
    private function syncOnce(int $jubelioSoId): ?JubelioOrderLink
    {
        if (isset($this->syncedThisRun[$jubelioSoId])) {
            return JubelioOrderLink::where('jubelio_salesorder_id', $jubelioSoId)->first();
        }
        $this->syncedThisRun[$jubelioSoId] = true;

        return $this->syncOrderById($jubelioSoId);
    }

    // ───────────────────────────── Entry points ─────────────────────────────

    /** Poll pesanan siap-proses (dibayar) + pesanan selesai, proses tiap pesanan. */
    public function syncOrders(): array
    {
        $stats = ['processed' => 0, 'errors' => 0];
        $this->syncedThisRun = [];
        if (!$this->client->isReady()) {
            return $stats;
        }

        foreach (['ready' => 'listReadyToProcess', 'completed' => 'listCompleted'] as $key => $list) {
            $page = 1;
            do {
                $resp = $this->client->{$list}($page, 50);
                if (!$resp['success']) {
                    break;
                }
                $rows = $this->rows($resp['data']);

                // Daftar completed = 8rb+ pesanan (urut terakhir berubah). Yang sudah tercatat
                // selesai di ERP tak perlu di-fetch lagi; dulu (tanpa urutan) tiap run menarik
                // ulang 2.000 pesanan TERLAMA satu per satu → run ±12 menit.
                $done = [];
                if ($key === 'completed') {
                    $done = JubelioOrderLink::whereIn('jubelio_salesorder_id', array_map(fn ($r) => (int) ($r['salesorder_id'] ?? 0), $rows))
                        ->whereIn('last_status', ['completed', 'canceled'])
                        // ...kecuali yang masih menunggu auto-faktur Jubelio (dicoba ulang tiap run).
                        ->whereNot(fn ($q) => $q->whereNotNull('sales_order_id')->where('sj_created', true)
                            ->where('j_invoice_done', false)->where('created_at', '>=', self::JUBELIO_INVOICE_AUTOCREATE_SINCE))
                        ->pluck('jubelio_salesorder_id')->flip()->all();
                }

                $fresh = 0;
                foreach ($rows as $row) {
                    $id = (int) ($row['salesorder_id'] ?? 0);
                    if ($id <= 0 || isset($done[$id])) {
                        continue;
                    }
                    $fresh++;
                    try {
                        $this->syncOnce($id);
                        $stats['processed']++;
                    } catch (\Throwable $e) {
                        $stats['errors']++;
                        Log::error('Jubelio syncOrder error', ['salesorder_id' => $id, 'error' => $e->getMessage()]);
                    }
                }
                $page++;
                // completed: satu halaman penuh tanpa pesanan baru → sisanya lebih lama, berhenti.
                if ($key === 'completed' && $fresh === 0) {
                    break;
                }
            } while (count($rows) >= 50 && $page <= ($key === 'completed' ? 10 : 40)); // batas aman
        }

        // Pass tambahan: order yang SUDAH kita proses (awb_requested) tapi belum diserahkan
        // ke kurir tidak selalu muncul di daftar ready-to-process maupun completed, sehingga
        // status Jubelio-nya tak ter-refresh. Tarik ulang detailnya agar last_status naik ke
        // 'shipped' begitu pesanan benar-benar diserahkan ke jasa kirim → pindah ke "Dikirim".
        $inFlight = JubelioOrderLink::query()
            ->whereNotNull('jubelio_salesorder_id')
            ->where('awb_requested', true)
            // Dulu disaring `invoice_posted = false` sebagai arti "belum tuntas". Sejak faktur
            // terbit saat PENGIRIMAN, flag itu menyala di semua order yang sudah diproses,
            // sehingga pass ini tak lagi menemukan apa pun dan status mereka tak pernah naik
            // ke 'shipped' — pesanan mandek di "Telah Diproses". Status terminal di bawah
            // sudah cukup jadi saringannya.
            // NULL-safe: `NULL NOT IN (...)` = NULL mengeksklusi baris ber-last_status kosong (lihat reconcileActiveOrders).
            ->where(fn ($q) => $q->whereNull('last_status')->orWhereNotIn('last_status', ['shipped', 'completed', 'canceled']))
            ->pluck('jubelio_salesorder_id');
        foreach ($inFlight as $jid) {
            try {
                $this->syncOnce((int) $jid);
                $stats['processed']++;
            } catch (\Throwable $e) {
                $stats['errors']++;
                Log::error('Jubelio refresh in-flight error', ['salesorder_id' => $jid, 'error' => $e->getMessage()]);
            }
        }

        // Pass tambahan: pesanan selesai yang auto-faktur Jubelio-nya masih gagal. Dulu ikut
        // tercoba ulang karena daftar completed ditarik dari yang terlama; kini daftar itu
        // terbaru dulu & berhenti di halaman tanpa pesanan baru, jadi coba ulang secara eksplisit.
        $pendingInvoice = JubelioOrderLink::query()
            ->whereNotNull('sales_order_id')
            ->where('last_status', 'completed')
            ->where('sj_created', true)
            ->where('j_invoice_done', false)
            ->where('created_at', '>=', self::JUBELIO_INVOICE_AUTOCREATE_SINCE)
            ->pluck('jubelio_salesorder_id');
        foreach ($pendingInvoice as $jid) {
            try {
                $this->syncOnce((int) $jid);
                $stats['processed']++;
            } catch (\Throwable $e) {
                $stats['errors']++;
                Log::error('Jubelio retry auto-faktur error', ['salesorder_id' => $jid, 'error' => $e->getMessage()]);
            }
        }

        // Pass tambahan: pesanan mitra dropship yang selesai tapi fakturnya tertunda (harga
        // beli baru diisi belakangan). Murni DB, tanpa API.
        $this->terbitkanFakturMitraTertunda();

        return $stats;
    }

    /**
     * Tarik CEPAT pesanan baru siap-proses — untuk tombol manual "Tarik Pesanan Baru".
     * HANYA memproses daftar ready-to-process (order dibayar & siap fulfill), TIDAK
     * re-sync completed/in-flight/pending (itu tugas sinkron terjadwal 5 menit), supaya
     * request cepat & tidak "muter" lama. Order yang baru dibayar pun ikut tertangkap
     * karena muncul di ready-to-process.
     *
     * @return array{created:int, processed:int, errors:int}
     */
    public function pullNewOrders(): array
    {
        $stats = ['created' => 0, 'processed' => 0, 'errors' => 0];
        if (!$this->client->isReady()) {
            return $stats;
        }

        // Snapshot order Jubelio yang SUDAH jadi SO sebelum tarik — untuk hitung yang benar-benar baru.
        $before = JubelioOrderLink::whereNotNull('sales_order_id')
            ->pluck('jubelio_salesorder_id')->flip();

        $page = 1;
        do {
            $resp = $this->client->listReadyToProcess($page, 50);
            if (!$resp['success']) {
                break;
            }
            $rows = $this->rows($resp['data']);
            foreach ($rows as $row) {
                $id = (int) ($row['salesorder_id'] ?? 0);
                if ($id <= 0) {
                    continue;
                }
                try {
                    $link = $this->syncOrderById($id);
                    $stats['processed']++;
                    if ($link && $link->sales_order_id && !$before->has($id)) {
                        $stats['created']++;
                    }
                } catch (\Throwable $e) {
                    $stats['errors']++;
                    Log::error('Jubelio pullNewOrders error', ['salesorder_id' => $id, 'error' => $e->getMessage()]);
                }
            }
            $page++;
        } while (count($rows) >= 50 && $page <= 40);

        return $stats;
    }

    /**
     * Backfill catatan pembeli untuk SO marketplace LAMA yang notes-nya masih berisi teks
     * identitas auto ("Pesanan Jubelio … — …"). Tarik ulang field "note" dari Jubelio lalu
     * timpa. Hanya menyentuh SO ber-pola lama agar catatan yang sudah diedit manual aman.
     *
     * @return array{scanned:int, updated:int, cleared:int, skipped:int, errors:int}
     */
    public function backfillBuyerNotes(): array
    {
        $stats = ['scanned' => 0, 'updated' => 0, 'cleared' => 0, 'skipped' => 0, 'errors' => 0];
        if (!$this->client->isReady()) {
            return $stats;
        }

        $links = JubelioOrderLink::whereNotNull('sales_order_id')
            ->whereNotNull('jubelio_salesorder_id')
            ->with('salesOrder')
            ->get();

        foreach ($links as $link) {
            $stats['scanned']++;
            $so = $link->salesOrder;

            // Lewati bila tak ada SO atau notes sudah bukan pola auto lama (jangan timpa
            // catatan pembeli yang sudah benar / yang diedit manual oleh CS).
            if (!$so || !str_starts_with((string) $so->notes, 'Pesanan Jubelio')) {
                $stats['skipped']++;
                continue;
            }

            $resp = $this->client->getOrder((int) $link->jubelio_salesorder_id);
            if (!$resp['success']) {
                $stats['errors']++;
                Log::warning('Backfill catatan pembeli: getOrder gagal', [
                    'so'  => $so->id,
                    'jbl' => $link->jubelio_salesorder_id,
                    'error' => $resp['error'] ?? null,
                ]);
                continue;
            }

            $note = trim((string) (data_get($resp, 'data.note') ?? '')) ?: null;
            $so->update(['notes' => $note]);
            $note === null ? $stats['cleared']++ : $stats['updated']++;
        }

        return $stats;
    }

    /**
     * Isi `mp_completed_at` untuk pesanan yang SUDAH tuntas sebelum kolomnya ada.
     *
     * Perlu perintah sendiri karena sinkron rutin SENGAJA melewati pesanan yang
     * statusnya sudah terminal ('completed'/'canceled') — kalau tidak, tiap
     * putaran menarik ulang seluruh riwayat. Akibatnya pesanan lama tidak akan
     * pernah kebagian tanggal selesainya, dan grafik Penjualan jatuh balik ke
     * cadangannya (tanggal barang keluar gudang) untuk selamanya.
     *
     * Aman diulang: hanya menyentuh baris yang kolomnya masih kosong. Yang
     * detailnya tak menyebut `received_date` diisi dari `wms_completed_at`
     * supaya tetap punya tanggal yang stabil, bukan dibiarkan menggantung.
     *
     * @return array{scanned:int,updated:int,fallback:int,skipped:int,errors:int}
     */
    public function backfillTanggalSelesai(): array
    {
        $stats = ['scanned' => 0, 'updated' => 0, 'fallback' => 0, 'skipped' => 0, 'errors' => 0];

        if (!$this->client->isReady()) {
            return $stats;
        }

        $links = JubelioOrderLink::query()
            ->where('last_status', 'completed')
            ->whereNull('mp_completed_at')
            ->whereNotNull('jubelio_salesorder_id')
            ->get();

        foreach ($links as $link) {
            $stats['scanned']++;

            $resp = $this->client->getOrder((int) $link->jubelio_salesorder_id);

            if (!$resp['success']) {
                $stats['errors']++;
                Log::warning('Backfill tanggal selesai: getOrder gagal', [
                    'link'  => $link->id,
                    'jbl'   => $link->jubelio_salesorder_id,
                    'error' => $resp['error'] ?? null,
                ]);
                continue;
            }

            $tanggal = $this->tanggalSelesaiMarketplace((array) ($resp['data'] ?? []));

            if ($tanggal) {
                $stats['updated']++;
            } elseif ($link->wms_completed_at) {
                $tanggal = $link->wms_completed_at;
                $stats['fallback']++;
            } else {
                $stats['skipped']++;
                continue;
            }

            $link->forceFill(['mp_completed_at' => $tanggal])->save();
        }

        return $stats;
    }

    /**
     * Proses 1 pesanan Jubelio berdasarkan ID: ambil detail lalu jalankan tahap
     * yang sesuai status. Idempotent.
     */
    public function syncOrderById(int $jubelioSoId): ?JubelioOrderLink
    {
        $resp = $this->client->getOrder($jubelioSoId);
        if (!$resp['success']) {
            Log::warning('Jubelio getOrder gagal', ['id' => $jubelioSoId, 'error' => $resp['error']]);
            return null;
        }
        $detail = $resp['data'];

        $link = JubelioOrderLink::firstOrNew(['jubelio_salesorder_id' => $jubelioSoId]);
        $link->jubelio_salesorder_no = $detail['salesorder_no'] ?? $link->jubelio_salesorder_no;
        $link->store = $this->storeName($detail) ?: $link->store;

        // Info kurir dari pesanan (nama layanan + flag instant) — ditarik lebih awal agar
        // operator bisa lihat kurir & tandai pesanan instant di "Pemrosesan Pesanan",
        // sebelum diproses. Nama kurir hanya diisi bila belum ada (resi/AWB lebih otoritatif).
        if (empty($link->shipper)) {
            $link->shipper = $this->extractShipper($detail) ?: $link->shipper;
        }
        $link->is_instant_courier = $this->isInstantCourier($detail, $link->shipper);

        // Resi/AWB sering terbit BELAKANGAN (kurir async): pesanan yang sudah kita proses
        // (awb_requested) bisa berakhir tanpa tracking_no bila saat request-awb resi belum
        // keluar. request-awb TIDAK pernah dipanggil ulang (flag), jadi tangkap nomornya
        // begitu tersedia di detail Jubelio agar order tak macet di "belum generate resi" —
        // dgn begini cron 5 menit menyelesaikannya sendiri tanpa klik manual.
        $tn = trim((string) ($detail['tracking_no'] ?? $detail['tracking_number'] ?? ''));
        if ($tn !== '' && empty($link->tracking_no)) {
            $link->tracking_no = $tn;
            if ($link->awb_requested && empty($link->wms_completed_at)) {
                $link->wms_completed_at = now();
            }
        }

        // Ringkasan pesanan untuk kartu info "Belum Siap" (pesanan belum jadi SO/belum dibayar).
        $link->snap_customer    = trim((string) ($detail['customer_name'] ?? $detail['contact_name'] ?? '')) ?: $link->snap_customer;
        $link->snap_grand_total = (float) ($detail['grand_total'] ?? $link->snap_grand_total);
        $link->snap_item_count  = is_array($detail['items'] ?? null) ? count($detail['items']) : $link->snap_item_count;
        $link->snap_order_date  = $this->orderDate($detail);
        // Batas kirim (ship-by) marketplace — jangan timpa dgn null bila detail tak menyertakannya.
        $link->mp_due_date      = $this->dueDate($detail) ?: $link->mp_due_date;

        /*
         * Catat SEKALI kapan paket pertama kali terlihat diserahkan ke kurir — SEBELUM cek
         * batal, karena begitu batal `last_status` tertimpa 'canceled' dan jejaknya hilang.
         * Pesanan yang sudah batal pun masih bisa membawa `shipped_date`; isShipped()
         * membacanya, jadi batal-setelah-kirim yang terlewat cron tetap tertangkap.
         */
        if (!$link->shipped_at && ($this->isShipped($detail) || $this->isCompleted($detail) || $this->isReturned($detail))) {
            $link->shipped_at = now();
        }

        // Pesanan dibatalkan di Jubelio → sebelum diserahkan ke kurir = void; sesudahnya =
        // retur. Lihat cancelOrderFromJubelio.
        if ($this->isCanceled($detail)) {
            $link->cancel_reason = $this->cancelReason($detail) ?: $link->cancel_reason;
            $this->cancelOrderFromJubelio($link);
            return $link;
        }

        // Persist link lebih dulu agar punya id — ensureSalesOrder/ensureDp mengunci baris link
        // (lockForUpdate) untuk anti-duplikasi; pesanan baru (firstOrNew) belum tersimpan.
        $link->save();

        // TAHAP A — buat Sales Order SEDINI MUNGKIN, bahkan untuk pesanan yang BELUM dibayar,
        // agar stok ERP ikut ter-reserve (Dipesan) sejajar dengan reservasi Jubelio. Tanpa ini,
        // pesanan belum-bayar memotong "stok tersedia" di Jubelio tapi tidak di ERP → selisih
        // stok sulit dilacak. SO dibuat status confirmed (reservasi stok) TANPA memicu produksi
        // preorder — pemicu produksi tetap di posting DP, sehingga order yang batal/tak jadi
        // bayar tidak meninggalkan OP. Idempotent: link di-lock + cek-ulang di dalam.
        if (!$link->sales_order_id) {
            $this->ensureSalesOrder($detail, $link);

            // Pesanan INSTANT baru (SPX Instant/GoSend/Grab/SameDay dll) → beri tahu tim
            // packing lewat notifikasi web agar segera diproses & dikirim, sesuai kebijakan
            // marketplace yang menuntut pesanan instant dikirim cepat. Hanya di titik ini
            // (SO baru saja dibuat) supaya pesanan lama tak memicu notifikasi saat re-sync.
            if ($link->sales_order_id && $link->is_instant_courier) {
                $this->notifyPackingNewInstant($link);
            }
        }

        // TAHAP A2 — dibayar → posting DP/uang muka (memicu settlement Hold→Wallet saat invoice
        // & produksi preorder via SalesAdvanceObserver). Dipisah agar SO bisa dibuat lebih dulu.
        if ($link->sales_order_id && $this->isPaid($detail) && !$link->dp_posted) {
            $this->ensureDp($link);
        }

        // TAHAP B & C — SJ & Invoice. Keduanya murni DB → bungkus dalam satu transaksi
        // dgn lockForUpdate pada baris link + re-cek flag, supaya webhook & cron tidak
        // memproses tahap yang sama bersamaan (SJ/Invoice dobel → stok keluar dobel).
        // SJ (stok keluar) dibuat saat barang sudah keluar di Jubelio. Pemicu (salah satu):
        //  - resi/AWB TERBIT di Jubelio (hasResi) — pada titik ini barang sudah dipick/dipack;
        //  - order benar-benar dikirim (isShipped);
        //  - Jubelio SUDAH menerbitkan Faktur-nya (j_invoice_done → stok dipotong di Jubelio).
        // Cakupan j_invoice_done WAJIB: order yang diproses lewat WMS Jubelio (bukan tombol
        // "Proses Pesanan" ERP) atau dikirim langsung channel sering TIDAK memunculkan resi di
        // detail order, sehingga hasResi tetap false selamanya → SJ ERP tak pernah dibuat →
        // stok ERP tak terpotong & reservasi menggantung (reservasi hantu, available minus,
        // ERP dorong stok basi ke Jubelio). j_invoice_done adalah sinyal andal "stok sudah keluar".
        $shipOut = fn($l, $d) => $this->hasResi($d) || $this->isShipped($d) || (bool) $l->j_invoice_done;
        $sjWasCreated = (bool) $link->sj_created; // deteksi SJ yang BARU terbentuk run ini (untuk push stok seketika)
        $needB = $link->sales_order_id && $shipOut($link, $detail)    && !$link->sj_created;
        // FAKTUR terbit segera setelah barang keluar gudang, BUKAN menunggu pesanan selesai.
        // Alasannya: pesanan marketplace yang berakhir retur / paket hilang tidak pernah
        // berstatus "selesai", sehingga fakturnya dulu tak pernah terbit — omzet tak diakui,
        // HPP & Persediaan tak pernah masuk buku besar, dan rekonsiliasi tak punya pasangan.
        // KECUALI pesanan mitra dropship: yang ditagih ke partner hanya pesanan SELESAI.
        $mitraSo = $link->sales_order_id && $this->soMilikMitra((int) $link->sales_order_id);
        $bolehFaktur = fn ($d) => !$mitraSo || $this->isCompleted($d);
        $needInv = $link->sales_order_id && $link->sj_created && !$link->invoice_posted && $bolehFaktur($detail);

        // SETTLEMENT (lepas saldo ditahan + bebankan biaya admin) menunggu pesanan SELESAI,
        // karena di situlah potongan marketplace baru diketahui.
        $needC = $link->sales_order_id && $this->isCompleted($detail);
        if ($needB || $needInv || $needC) {
            DB::transaction(function () use ($link, $detail, $shipOut, $bolehFaktur) {
                $locked = JubelioOrderLink::where('id', $link->id)->lockForUpdate()->first();
                if (!$locked) {
                    return;
                }

                if ($shipOut($locked, $detail) && !$locked->sj_created) {
                    $this->ensureDelivery($locked);
                }
                // Barang sudah keluar → terbitkan fakturnya sekarang juga (mitra: saat selesai).
                if ($locked->sales_order_id && $locked->sj_created && !$locked->invoice_posted && $bolehFaktur($detail)) {
                    $this->ensureInvoice($detail, $locked);
                }

                // Pesanan SELESAI → lepas Saldo Ditahan ke Wallet & bebankan biaya admin,
                // untuk faktur gaya baru yang terbit saat pengiriman tanpa fee.
                if ($locked->sales_order_id && $this->isCompleted($detail)) {
                    $this->ensureSettlement($detail, $locked);
                }

                // Sinkronkan flag hasil ke instance luar agar save() metadata di bawah
                // tidak me-revert flag. (Re-run idempotent: ensureInvoice cek exists,
                // ensureDelivery via alreadyDelivered, jadi clobber pun aman.)
                $link->sj_created         = $locked->sj_created;
                $link->invoice_posted     = $locked->invoice_posted;
                $link->jubelio_invoice_id = $locked->jubelio_invoice_id;
            });
        }

        // TAHAP D — Faktur Jubelio. Order yang dikirim langsung oleh channel tidak melewati
        // tombol "Proses Pesanan" (WMS), sehingga Faktur Jubelio tak pernah terbit & Jubelio
        // menahan reservasi-hantu (stok tersedia minus). Begitu order selesai & Faktur ERP
        // diposting, buat juga Faktur Jubelio. IDEMPOTEN: SO yang sudah difaktur balas id yang
        // sama (tak dobel). DIBATASI cutoff: hanya order yang masuk sejak tanggal cutoff —
        // backlog lama dibuat manual oleh user (lihat JUBELIO_INVOICE_AUTOCREATE_SINCE).
        // Digantungkan pada BARANG SUDAH KELUAR (sj_created), bukan pada faktur ERP.
        // Dulu keduanya seiring karena faktur ERP juga terbit saat pesanan selesai; kini
        // faktur ERP terbit saat pengiriman, jadi menggantungkannya pada faktur ERP hanya
        // menyamarkan maksud aslinya: begitu stok keluar, Jubelio wajib punya faktur agar
        // stok di sana ikut terpotong & reservasi-hantu tak menumpuk.
        if ($link->sales_order_id
            && $link->sj_created
            && !$link->j_invoice_done
            && $link->created_at
            && $link->created_at->gte(self::JUBELIO_INVOICE_AUTOCREATE_SINCE)
        ) {
            $resp = $this->client->postCreateInvoice((int) $link->jubelio_salesorder_id);
            if ($resp['success']) {
                $invId = (int) (data_get($resp, 'data.id') ?: 0);
                $link->forceFill([
                    'j_invoice_done' => true,
                    'j_invoice_id'   => $invId ?: $link->j_invoice_id,
                ])->save();
                JubelioSyncLog::record(JubelioSyncLog::TYPE_ORDER, JubelioSyncLog::OK, 'Pesanan ' . ($link->jubelio_salesorder_no ?: $link->jubelio_salesorder_id), [
                    'reference'             => $link->jubelio_salesorder_no,
                    'jubelio_salesorder_id' => $link->jubelio_salesorder_id,
                    'message'               => 'Faktur Jubelio dibuat otomatis (id ' . ($invId ?: '?') . ').',
                    'meta'                  => ['j_invoice_id' => $invId],
                ]);
            } else {
                Log::warning('Jubelio auto-faktur gagal', ['link' => $link->id, 'so' => $link->jubelio_salesorder_id, 'error' => $resp['error'] ?? null]);
                JubelioSyncLog::record(JubelioSyncLog::TYPE_ORDER, JubelioSyncLog::FAIL, 'Pesanan ' . ($link->jubelio_salesorder_no ?: $link->jubelio_salesorder_id), [
                    'reference'             => $link->jubelio_salesorder_no,
                    'jubelio_salesorder_id' => $link->jubelio_salesorder_id,
                    'message'               => 'Gagal membuat Faktur Jubelio otomatis: ' . ($resp['error'] ?? 'unknown') . '. Akan dicoba lagi run berikutnya.',
                ]);
            }
        }

        $link->last_status = $this->statusLabel($detail);

        /*
         * Tanggal marketplace menyatakan pesanan SELESAI — dicatat sekali,
         * saat pertama kali terlihat, lalu tidak pernah digeser lagi.
         *
         * BUKAN `wms_completed_at`: kolom itu menyala saat KITA selesai
         * memproses pesanan (picking → faktur → resi), alias kira-kira barang
         * keluar gudang. Pesanan yang baru diterima pembeli sepuluh hari
         * kemudian sudah punya `wms_completed_at` yang lama menyala, dan
         * grafik penjualan yang memakainya menaruh omzet di minggu yang salah.
         */
        if ($link->last_status === 'completed' && empty($link->mp_completed_at)) {
            $link->mp_completed_at = $this->tanggalSelesaiMarketplace($detail) ?? now();
        }

        $link->save();

        // Rincian potongan marketplace (admin/affiliate/pajak/saldo masuk) untuk kartu di SO.
        $this->simpanRincianBiaya($detail, $link);

        // Push stok SEKETIKA bila SJ BARU terbentuk run ini (stok komponen sudah keluar):
        // bundle terjual → komponen + bundle terkait langsung berkurang di marketplace tanpa
        // menunggu cron 5 menit (menutup celah oversell komponen). Di LUAR transaksi stok inti,
        // sinkron; pushProductsNow menangkap errornya sendiri sehingga tak mengganggu sync order.
        if (!$sjWasCreated && $link->sj_created && $link->sales_order_id) {
            try {
                $productIds = SalesOrderItem::where('sales_order_id', $link->sales_order_id)->pluck('product_id')->all();
                app(JubelioStockSyncService::class)->pushProductsNow($productIds);
            } catch (\Throwable $e) {
                Log::warning('Jubelio push stok seketika pasca-SJ gagal', ['link' => $link->id, 'error' => $e->getMessage()]);
            }
        }

        return $link;
    }

    /** Poll retur belum diproses → buat draft SalesReturn dari SO. */
    public function syncReturns(): array
    {
        $stats = ['created' => 0, 'skipped' => 0];

        // Sapuan berbasis status pesanan tidak memanggil API sama sekali — datanya
        // sudah ada di ERP — jadi dijalankan lebih dulu, bahkan saat Jubelio mati.
        $dariStatus = $this->syncReturnsDariStatus();

        if (!$this->client->isReady()) {
            return $dariStatus;
        }

        // WAJIB telusuri SEMUA halaman. Daftar ini terurut dari yang PALING LAMA dan
        // baris hanya hilang bila retur di-accept/reject di Jubelio — yang tak pernah
        // dilakukan. Jadi baris lama menyumbat halaman 1 permanen dan retur baru selalu
        // mendarat di halaman berikutnya. Dulu hanya halaman 1 yang dibaca → ERP buta
        // terhadap seluruh retur sejak daftar menembus 100 baris (5 Agu 2026, 53 pesanan).
        $byOrder = [];
        $page = 1;
        do {
            $resp = $this->client->listUnprocessedReturns($page, 100);
            if (!$resp['success']) {
                break;
            }

            $rows = $this->rows($resp['data']);
            foreach ($rows as $row) {
                $soId = (int) ($row['salesorder_id'] ?? 0);
                if ($soId > 0) {
                    $byOrder[$soId][] = $row;
                }
            }

            $page++;
        } while (count($rows) >= 100 && $page <= 50);

        foreach ($byOrder as $soId => $rows) {
            $link = JubelioOrderLink::where('jubelio_salesorder_id', $soId)->first();
            // Retur dibuat dari SO; butuh SO ERP yang sudah terbentuk & belum punya draft retur.
            if (!$link || !$link->sales_order_id || $link->return_created) {
                $stats['skipped']++;
                continue;
            }
            // Pesanan mitra diselesaikan di halaman Mitra Dropship, bukan lewat retur marketplace.
            if ($this->soMilikMitra((int) $link->sales_order_id)) {
                $stats['skipped']++;
                continue;
            }

            // Klaim atomik return_created agar webhook & cron tak membuat draft retur
            // dobel (createReturnDraft punya API call, jadi tak dibungkus lock penuh).
            $claimed = JubelioOrderLink::where('id', $link->id)
                ->where('return_created', false)
                ->update(['return_created' => true]);
            if (!$claimed) {
                $stats['skipped']++;
                continue;
            }

            try {
                $created = $this->createReturnDraft($link, $rows);
                if ($created) {
                    $stats['created']++;
                    JubelioSyncLog::record(JubelioSyncLog::TYPE_ORDER, JubelioSyncLog::OK, 'Retur pesanan ' . ($link->jubelio_salesorder_no ?: $soId), [
                        'reference'             => $link->jubelio_salesorder_no,
                        'jubelio_salesorder_id' => $soId,
                        'message'               => 'Draft Retur Penjualan dibuat (menunggu cek barang).',
                    ]);
                } else {
                    // Tak ada draft dibuat (SO hilang / item tak terpetakan) → lepas klaim
                    // agar bisa dicoba lagi nanti.
                    JubelioOrderLink::where('id', $link->id)->update(['return_created' => false]);
                    $stats['skipped']++;
                }
            } catch (\Throwable $e) {
                JubelioOrderLink::where('id', $link->id)->update(['return_created' => false]);
                $stats['skipped']++;
                Log::error('Jubelio createReturnDraft error', ['salesorder_id' => $soId, 'error' => $e->getMessage()]);
            }
        }

        return [
            'created' => $stats['created'] + $dariStatus['created'],
            'skipped' => $stats['skipped'] + $dariStatus['skipped'],
        ];
    }

    /**
     * Tarik daftar pesanan yang PEMBELI minta batalkan dari Jubelio, lalu tandai
     * flag `cancel_requested` (+ alasan) pada link yang cocok. Permintaan yang sudah
     * ditarik kembali (tak lagi di daftar) dibersihkan flag-nya. SO TIDAK auto-void —
     * keputusan batal tetap manual lewat tab "Pembatalan".
     */
    public function syncCancellationRequests(): array
    {
        $stats = ['flagged' => 0, 'cleared' => 0, 'voided' => 0];
        if (!$this->client->isReady()) {
            return $stats;
        }

        // Kumpulkan semua permintaan batal (id → alasan).
        $reasons = [];
        $page = 1;
        do {
            $resp = $this->client->listRequestCancel($page, 100);
            if (!$resp['success']) {
                break;
            }
            $rows = $this->rows($resp['data']);
            foreach ($rows as $row) {
                $id = (int) ($row['salesorder_id'] ?? 0);
                if ($id > 0) {
                    $reasons[$id] = trim((string) ($row['cancel_reason'] ?? $row['cancel_reason_detail'] ?? $row['note'] ?? '')) ?: null;
                }
            }
            $page++;
        } while (count($rows) >= 100 && $page <= 40);

        // Set flag pada link yang diminta batal.
        foreach ($reasons as $jubelioSoId => $reason) {
            $link = JubelioOrderLink::where('jubelio_salesorder_id', $jubelioSoId)->first();
            if (!$link) {
                continue;
            }
            if (!$link->cancel_requested) {
                $link->cancel_requested_at = now();
            }
            $link->cancel_requested = true;
            $link->cancel_reason = $reason;
            $link->save();
            $stats['flagged']++;
        }

        // Bersihkan flag pada link yang TAK lagi di daftar (permintaan ditarik / sudah ditangani).
        $stillRequested = array_keys($reasons);
        $stale = JubelioOrderLink::where('cancel_requested', true)
            ->when($stillRequested, fn ($q) => $q->whereNotIn('jubelio_salesorder_id', $stillRequested))
            ->get();
        foreach ($stale as $link) {
            $link->forceFill(['cancel_requested' => false, 'cancel_reason' => null, 'cancel_requested_at' => null])->save();
            $stats['cleared']++;

            /*
             * Permintaan hilang dari daftar = seller baru saja MENERIMA (pesanan batal) atau
             * MENOLAKNYA (pesanan jalan terus). Cek statusnya SEKARANG, jangan menunggu
             * rekonsiliasi: bila diterima, jalur batal langsung mem-void SO + faktur + SJ
             * (selama paket belum diserahkan ke kurir). Dengan begini admin cukup menyetujui
             * di Seller Center lalu menekan "Tarik Permintaan Batal" — ERP menyusul seketika.
             */
            if ($link->sales_order_id) {
                try {
                    $fresh = $this->syncOnce((int) $link->jubelio_salesorder_id);
                    if ($fresh && $fresh->last_status === 'canceled'
                        && SalesOrder::where('id', $fresh->sales_order_id)->value('status') === 'void') {
                        $stats['voided']++;
                    }
                } catch (\Throwable $e) {
                    Log::warning('Jubelio cek pembatalan diterima gagal', ['id' => $link->jubelio_salesorder_id, 'error' => $e->getMessage()]);
                }
            }
        }

        $stats['voided'] += $this->ulangiVoidYangGagal();

        return $stats;
    }

    /**
     * Coba lagi pesanan batal yang void otomatisnya pernah GAGAL (mis. masih ada tagihan
     * atau pembayaran yang menghalangi, yang lalu dibereskan admin). Dulu tak pernah dicoba
     * ulang — rekonsiliasi melewati pesanan berstatus 'canceled' — sehingga ia menggantung di
     * tab Pembatalan sampai di-void manual.
     *
     * Hanya yang ditandai 'Gagal auto-void' dan belum diserahkan ke kurir: pesanan batal lama
     * yang ditangani jalur lain (retur) tak pernah tersentuh. Dibatasi sejam sekali per pesanan
     * supaya kegagalan yang menetap tidak membanjiri log sync tiap 5 menit.
     */
    private function ulangiVoidYangGagal(): int
    {
        $links = JubelioOrderLink::query()
            ->where('last_status', 'canceled')
            ->where('last_error', 'like', 'Gagal auto-void%')
            ->where('return_created', false)
            ->whereNull('shipped_at')
            ->where('updated_at', '<', now()->subHour())
            ->whereHas('salesOrder', fn ($s) => $s->whereNotIn('status', ['void', 'cancelled']))
            ->get();

        $n = 0;
        foreach ($links as $link) {
            $this->cancelOrderFromJubelio($link);
            if (SalesOrder::where('id', $link->sales_order_id)->value('status') === 'void') {
                $n++;
            } else {
                $link->touch();   // mulai hitungan sejam berikutnya
            }
        }

        return $n;
    }

    /**
     * Segarkan status pesanan yang BELUM jadi SO (belum dibayar / gagal resolve item).
     * Yang sudah dibayar akan otomatis dibuat SO-nya; yang dibatalkan ditandai. Dipakai
     * tombol manual "Tarik Pesanan Baru" sebagai cadangan webhook.
     *
     * @return array{refreshed:int, promoted:int}
     */
    public function refreshPendingLinks(): array
    {
        $stats = ['refreshed' => 0, 'promoted' => 0];
        if (!$this->client->isReady()) {
            return $stats;
        }

        // NULL-safe: `last_status != 'canceled'` juga = NULL untuk baris NULL → ter-eksklusi. Link
        // pending baru sering ber-last_status NULL; harus tetap disegarkan agar bisa promote ke SO.
        $links = JubelioOrderLink::whereNull('sales_order_id')
            ->where(fn ($q) => $q->whereNull('last_status')->orWhere('last_status', '!=', 'canceled'))
            ->get();

        foreach ($links as $link) {
            try {
                $fresh = $this->syncOrderById((int) $link->jubelio_salesorder_id);
                $stats['refreshed']++;
                if ($fresh && $fresh->sales_order_id) {
                    $stats['promoted']++; // sudah dibayar → jadi SO
                }
            } catch (\Throwable $e) {
                Log::warning('Jubelio refreshPending error', ['id' => $link->jubelio_salesorder_id, 'error' => $e->getMessage()]);
            }
        }

        return $stats;
    }

    /**
     * Tarik pesanan marketplace yang BELUM DIBAYAR (is_paid=false & belum batal) → buat/refresh
     * link pending (sales_order_id NULL) lewat jalur kanonik syncOrderById, agar tampil sebagai
     * kartu info di tab "Belum Siap". Endpoint ready-to-process hanya memuat yang sudah dibayar,
     * jadi tanpa pass ini pesanan menunggu-bayar tak pernah terlihat di ERP. Begitu dibayar,
     * tahap A (ready-to-process) otomatis mempromosikannya jadi SO.
     *
     * @return array{seen:int, pending:int, errors:int}
     */
    public function syncUnpaidOrders(): array
    {
        $stats = ['seen' => 0, 'pending' => 0, 'errors' => 0];
        if (!$this->client->isReady()) {
            return $stats;
        }

        $page = 1;
        do {
            $resp = $this->client->listAllOrders($page, 50);
            if (!$resp['success']) {
                break;
            }
            $rows = $this->rows($resp['data']);
            foreach ($rows as $row) {
                $stats['seen']++;
                // Hanya proses yang BELUM dibayar & belum batal — sisanya ditangani jalur lain.
                if (!empty($row['is_paid']) || $this->isCanceled($row)) {
                    continue;
                }
                $id = (int) ($row['salesorder_id'] ?? 0);
                if ($id <= 0) {
                    continue;
                }
                try {
                    $link = $this->syncOnce($id);
                    if ($link && !$link->sales_order_id) {
                        $stats['pending']++;
                    }
                } catch (\Throwable $e) {
                    $stats['errors']++;
                    Log::warning('Jubelio syncUnpaid error', ['id' => $id, 'error' => $e->getMessage()]);
                }
            }
            $page++;
            // Urut terbaru dulu (listAllOrders): pesanan > 7 hari tak mungkin masih menunggu bayar.
            $oldest = end($rows)['transaction_date'] ?? null;
            if ($oldest && strtotime($oldest) < now()->subDays(7)->getTimestamp()) {
                break;
            }
        } while (count($rows) >= 50 && $page <= 40); // batas aman

        return $stats;
    }

    /**
     * Cek-ulang pesanan marketplace yang masih "in-flight" (sudah jadi SO, belum di-invoice
     * & SO belum void) terhadap detail terkini Jubelio. Menutup celah penting: pesanan yang
     * DIBATALKAN di channel hilang dari daftar ready-to-process & completed, sehingga
     * syncOrders() tak pernah melihatnya lagi → pembatalan pasca-bayar tak terdeteksi dan
     * SO/DP menggantung. Idempotent (lewat syncOrderById; auto-void bila aman, atau tandai
     * manual bila sudah ada Faktur/SJ).
     *
     * @return array{checked:int, canceled:int, errors:int}
     */
    public function reconcileActiveOrders(): array
    {
        $stats = ['checked' => 0, 'canceled' => 0, 'errors' => 0];
        if (!$this->client->isReady()) {
            return $stats;
        }

        // CATATAN NULL: `last_status` bisa NULL (link tersimpan dgn SO sebelum sync penuh
        // menetapkan statusnya). Di SQL `NULL NOT IN (...)` = NULL → baris ter-eksklusi diam-diam,
        // sehingga pesanan yang dibatalkan channel SEBELUM last_status terisi lolos selamanya dari
        // rekonsiliasi (SO/reservasi menggantung di "Dipesan"). NULL bukan status terminal → ikut sertakan.
        // Saringan cukup pada status terminal. `invoice_posted = false` tidak lagi berarti
        // "belum tuntas" sejak faktur terbit saat pengiriman — memakainya membuat pesanan
        // yang sudah dikirim tapi belum selesai lolos dari rekonsiliasi pembatalan.
        $base = JubelioOrderLink::whereNotNull('sales_order_id')
            ->where(fn ($q) => $q->whereNull('last_status')->orWhereNotIn('last_status', ['canceled', 'completed']))
            ->whereHas('salesOrder', fn ($s) => $s->whereNotIn('status', ['void', 'cancelled']));

        // Belum dikirim (±40) → dicek TIAP run: pembatalan di sini harus cepat (auto-void).
        // Sudah shipped/returned (±650, tiap fetch ±0,25 dtk) → bergiliran per id, satu putaran
        // penuh ±6 run; selesainya sudah tertangkap daftar completed, di sini cuma jaring pengaman.
        $rotating = ['shipped', 'returned'];
        $links = (clone $base)
            ->where(fn ($q) => $q->whereNull('last_status')->orWhereNotIn('last_status', $rotating))
            ->get();

        $cursorKey = 'jubelio:reconcile-cursor';
        $cursor = (int) \Illuminate\Support\Facades\Cache::get($cursorKey, 0);
        $batch = (clone $base)->whereIn('last_status', $rotating)
            ->where('id', '>', $cursor)->orderBy('id')->limit(self::RECONCILE_ROTATE_BATCH)->get();
        if ($batch->count() < self::RECONCILE_ROTATE_BATCH) {
            // Sampai ujung → putar balik dari awal.
            $batch = $batch->concat((clone $base)->whereIn('last_status', $rotating)
                ->where('id', '<=', $cursor)->orderBy('id')
                ->limit(self::RECONCILE_ROTATE_BATCH - $batch->count())->get());
        }
        if ($batch->isNotEmpty()) {
            \Illuminate\Support\Facades\Cache::forever($cursorKey, (int) $batch->last()->id);
        }
        $links = $links->concat($batch);

        foreach ($links as $link) {
            try {
                $fresh = $this->syncOnce((int) $link->jubelio_salesorder_id);
                $stats['checked']++;
                if ($fresh && $fresh->last_status === 'canceled') {
                    $stats['canceled']++;
                }
            } catch (\Throwable $e) {
                $stats['errors']++;
                Log::warning('Jubelio reconcileActive error', ['id' => $link->jubelio_salesorder_id, 'error' => $e->getMessage()]);
            }
        }

        return $stats;
    }

    /**
     * Telusuri pesanan batal yang TERLANJUR dibuka sebagai retur sebelum garis serah-kurir
     * ada: tarik ulang detailnya dari Jubelio dan lihat apakah paketnya pernah diserahkan
     * ke kurir (aturan yang sama dengan sync — isShipped/isReturned).
     *
     * Hanya MENGELOMPOKKAN, tidak pernah mem-void: void tetap keputusan admin lewat tombol
     * "Bukan retur — batal sebelum dikirim". Dengan $simpan, yang terbukti sudah dikirim
     * dicatatkan `shipped_at`-nya, sehingga chip & tombol koreksi di kartunya hilang dan
     * yang tersisa di layar hanya kasus yang memang perlu diputuskan.
     *
     * @return array<int, array{link:JubelioOrderLink, so:?string, hasil:string, bukti:array}>
     *         hasil: 'sudah_dikirim' | 'belum_dikirim' | 'gagal'
     */
    public function telusuriBatalTerlanjurRetur(bool $simpan = false): array
    {
        $links = JubelioOrderLink::query()
            ->with('salesOrder:id,order_number,status')
            ->where('last_status', 'canceled')
            ->where('return_created', true)
            ->whereNull('shipped_at')
            ->whereHas('salesOrder', fn ($s) => $s->whereNotIn('status', ['void', 'cancelled']))
            ->orderBy('id')
            ->get();

        $hasil = [];

        foreach ($links as $link) {
            $resp = $this->client->getOrder((int) $link->jubelio_salesorder_id);

            if (!$resp['success']) {
                $hasil[] = ['link' => $link, 'so' => $link->salesOrder?->order_number, 'hasil' => 'gagal',
                    'bukti' => ['error' => (string) ($resp['error'] ?? 'tidak diketahui')]];
                continue;
            }

            $d = (array) ($resp['data'] ?? []);
            $dikirim = $this->isShipped($d) || $this->isReturned($d) || $this->isCompleted($d);

            // Semua isian yang berbau pengiriman ikut ditampilkan: belum pasti Jubelio
            // menyimpan tanggal kirim untuk pesanan batal, dan admin perlu melihat buktinya.
            $bukti = collect($d)
                ->filter(fn ($v, $k) => filled($v) && !is_array($v)
                    && preg_match('/ship|status|tracking|awb|pickup|received|deliver/i', (string) $k))
                ->map(fn ($v) => is_bool($v) ? ($v ? 'true' : 'false') : (string) $v)
                ->all();

            if ($dikirim && $simpan) {
                $tgl = $d['shipped_date'] ?? null;
                try {
                    $tgl = $tgl ? \Carbon\Carbon::parse($tgl)->timezone(config('app.timezone')) : now();
                } catch (\Throwable) {
                    $tgl = now();
                }
                $link->forceFill(['shipped_at' => $tgl])->save();
            }

            $hasil[] = ['link' => $link, 'so' => $link->salesOrder?->order_number,
                'hasil' => $dikirim ? 'sudah_dikirim' : 'belum_dikirim', 'bukti' => $bukti];
        }

        return $hasil;
    }

    /**
     * Koreksi admin: pesanan batal yang TERLANJUR dibuka sebagai retur padahal paketnya
     * belum pernah diserahkan ke kurir (kasus sebelum garis serah-kurir ada, atau yang
     * status kirimnya tak pernah tertangkap sync).
     *
     * Draft retur dihapus — draft belum membukukan jurnal maupun stok, jadi tak ada yang
     * perlu dibalik — lalu pesanan dijalankan lewat jalur void yang sama dengan pembatalan
     * otomatis: faktur & Surat Jalan di-void, stok kembali ke gudang, SO jadi void.
     *
     * @return array{success:bool, message:string}
     */
    public function koreksiReturJadiBatal(JubelioOrderLink $link): array
    {
        $so = $link->sales_order_id ? SalesOrder::find($link->sales_order_id) : null;

        if ($link->last_status !== 'canceled') {
            return ['success' => false, 'message' => 'Pesanan ini tidak dibatalkan di marketplace — tetap retur.'];
        }
        if (!$so || in_array($so->status, ['void', 'cancelled'], true)) {
            return ['success' => false, 'message' => 'SO-nya sudah tidak aktif.'];
        }

        $invoiceIds = \App\Models\SalesInvoice::where('sales_order_id', $so->id)->pluck('id');
        $returs = SalesReturn::where('sales_order_id', $so->id)
            ->orWhereIn('invoice_id', $invoiceIds)->get();

        if ($returs->contains(fn (SalesReturn $r) => $r->status !== 'draft')) {
            return ['success' => false, 'message' => 'Returnya sudah diposting — tak bisa dijadikan batal. Void retur itu dulu.'];
        }

        DB::transaction(function () use ($returs, $link) {
            foreach ($returs as $r) {
                $r->items()->delete();
                $r->delete();
            }
            $link->forceFill(['return_created' => false, 'shipped_at' => null])->save();
        });

        $this->cancelOrderFromJubelio($link->fresh());

        $so->refresh();
        $berhasil = $so->status === 'void';

        return [
            'success' => $berhasil,
            'message' => $berhasil
                ? "{$so->order_number} dibatalkan (void): faktur & Surat Jalan di-void, stok kembali ke gudang."
                : 'Draft retur dihapus, tapi void otomatis gagal: ' . ($link->fresh()->last_error ?: 'tak diketahui') . ' — selesaikan di tab Pembatalan.',
        ];
    }

    /**
     * Tombol "Setujui batal & Void" di tab Pembatalan: admin sudah memastikan pesanan batal
     * di marketplace (Shopee lewat API, lainnya di Seller Center), jadi ERP tidak menunggu
     * Jubelio menyusul — jalannya SAMA dengan pembatalan dari Jubelio: DP, faktur, SJ, dan SO
     * di-void dalam satu transaksi; paket yang sudah diserahkan kurir jadi kasus retur.
     *
     * @return array{success:bool, message:string}
     */
    public function batalkanDariErp(JubelioOrderLink $link): array
    {
        $so = $link->sales_order_id ? SalesOrder::find($link->sales_order_id) : null;
        if (!$so || in_array($so->status, ['void', 'cancelled'], true)) {
            return ['success' => false, 'message' => 'SO-nya sudah tidak aktif.'];
        }

        $link->forceFill(['cancel_requested' => false])->save();
        $this->cancelOrderFromJubelio($link);

        $so->refresh();
        $link->refresh();

        if ($so->status === 'void') {
            return ['success' => true, 'message' => "{$so->order_number} dibatalkan (void): DP, faktur & Surat Jalan ikut di-void, stok kembali ke gudang."];
        }
        if ($link->return_created) {
            return ['success' => true, 'message' => "{$so->order_number} sudah diserahkan ke kurir — dibuka sebagai kasus Retur, bukan void."];
        }

        return ['success' => false, 'message' => 'Void gagal: ' . ($link->last_error ?: 'tak diketahui') . ' — tangani dari halaman SO.'];
    }

    /**
     * Pesanan dibatalkan di Jubelio → batalkan di ERP.
     *  - Belum ada SO / SO sudah void → cukup catat.
     *  - BARANG SUDAH KELUAR (ada Surat Jalan posted) → JANGAN void; buka kasus RETUR.
     *  - Barang belum keluar → void DP + Faktur + SO otomatis.
     *
     * Void hanya sah selama barang belum keluar gudang: batal bayar (jendela bayar habis)
     * atau sudah bayar lalu dibatalkan sebelum dikirim. Begitu barang dikirim, pembatalan di
     * marketplace berarti paket hilang / dikembalikan pembeli — itu kasus retur, bukan void.
     * Mem-void-nya akan membalik omzet & memasukkan kembali stok yang sebenarnya tak pernah
     * kembali (stok hantu), lalu membunuh faktur yang justru dibutuhkan agar dana kompensasi
     * marketplace bisa dicocokkan saat rekonsiliasi.
     *
     * Logika void mengikuti SalesOrderController::void & PaymentController::void (sumber kebenaran).
     */
    private function cancelOrderFromJubelio(JubelioOrderLink $link): void
    {
        $ref = $link->jubelio_salesorder_no ?: (string) $link->jubelio_salesorder_id;
        $link->last_status = 'canceled';

        // SO yang belum sempat dapat DP = belum pernah dibayar → alasan eksplisit "Belum dibayar"
        // (marketplace umumnya membatalkan order belum-bayar saat jendela bayar habis).
        $wasUnpaid = !$link->dp_posted;

        $so = $link->sales_order_id ? SalesOrder::find($link->sales_order_id) : null;

        if (!$so || in_array($so->status, ['void', 'cancelled'], true)) {
            $link->save();
            JubelioSyncLog::record(JubelioSyncLog::TYPE_ORDER, JubelioSyncLog::OK, 'Pesanan ' . $ref, [
                'reference' => $link->jubelio_salesorder_no, 'jubelio_salesorder_id' => $link->jubelio_salesorder_id,
                'message'   => 'Dibatalkan di Jubelio (tidak ada SO aktif untuk di-void).',
            ]);
            return;
        }

        /*
         * GARIS BATAL vs RETUR = paket sudah DISERAHKAN KE KURIR, bukan "sudah ada Surat Jalan".
         *
         * Surat Jalan marketplace terbit saat pesanan DIPROSES (faktur Jubelio), jadi paket
         * yang masih di meja packing pun sudah ber-SJ. Dulu itu dianggap "barang keluar",
         * sehingga pesanan yang dibatalkan saat masih di tab "Telah Diproses" berubah jadi
         * retur. Sekarang: belum diserahkan → void penuh (faktur di-void, SJ ikut di-void,
         * stok kembali ke gudang — barangnya memang masih di sini); sudah diserahkan → retur.
         * Garis yang sama memisahkan "Telah Diproses" dari "Dikirim".
         */
        if ($link->sudahDiserahkanKurir()) {
            $this->openReturnCaseInsteadOfVoid($so, $link, $ref);
            return;
        }

        // Auto-void PENUH saat Jubelio sinyal batal (operator cukup terima/tolak di Seller
        // Center). Faktur yang sudah terbit ikut di-void otomatis: jurnal Faktur dibalik via
        // service void yang sama dgn jalur manual (sumber kebenaran).
        // Bila ada dependency yang menghalangi (Payment/Retur/Garansi/Billing aktif) atau error
        // lain → catch di bawah menandai 'perlu tangani manual' (tak ada perubahan separuh
        // jalan karena seluruhnya dalam satu transaksi).
        try {
            DB::transaction(function () use ($so, $link, $wasUnpaid) {
                // Catat alasan batal agar tampil di tab Pembatalan. Order belum-bayar → "Belum
                // dibayar"; bila Jubelio sudah memberi alasan spesifik, hormati alasan itu.
                if ($wasUnpaid && empty($link->cancel_reason)) {
                    $link->cancel_reason = 'Belum dibayar';
                }

                // 1. Void DP/uang muka (bila ada) — mirror PaymentController::void.
                if ($link->customer_payment_id) {
                    $payment = \App\Models\CustomerPayment::with('allocations.salesOrder')->find($link->customer_payment_id);
                    if ($payment && $payment->status === 'posted') {
                        $this->voidAdvancePaymentInternal($payment);
                    }
                }

                // 1b. Void Faktur ERP aktif (bila ada) — membalik jurnal Faktur + jurnal
                //     marketplace, mengembalikan qty_invoiced/uang muka, DAN ikut void Surat
                //     Jalan terkait + balik stoknya (lihat SalesInvoiceService::voidPosted).
                $activeInvoices = \App\Models\SalesInvoice::where('sales_order_id', $so->id)
                    ->whereNotIn('status', ['void', 'cancelled'])->get();
                foreach ($activeInvoices as $inv) {
                    $this->invoiceService->voidPosted($inv);
                }

                // 1c. Surat Jalan yang masih posted (tak tertaut faktur yang di-void di atas) —
                //     paket belum diserahkan ke kurir, jadi barangnya kembali ke gudang.
                $sjAktif = \App\Modules\Sales\Models\SalesDelivery::where('sales_order_id', $so->id)
                    ->where('status', 'posted')->get();
                foreach ($sjAktif as $sj) {
                    app(\App\Modules\Sales\Services\SalesDeliveryService::class)->voidDelivery($sj);
                }

                // 2. Void SO — mirror SalesOrderController::void.
                \App\Core\Inventory\StockReservation::where('sales_order_id', $so->id)->update(['status' => 'cancelled']);
                $this->cancelAutoPreorderProductions($so);
                $so->status = 'void';
                $so->save();

                if ($so->quotation_id) {
                    $stillRef = SalesOrder::where('quotation_id', $so->quotation_id)
                        ->whereNotIn('status', ['void', 'cancelled'])->where('id', '!=', $so->id)->exists();
                    if (!$stillRef) {
                        \App\Models\SalesQuotation::where('id', $so->quotation_id)
                            ->where('status', 'converted')->update(['status' => 'draft']);
                    }
                }

                $link->last_error = null; // bersihkan flag "perlu void manual" bila sebelumnya ada
                $link->save();
            });

            JubelioSyncLog::record(JubelioSyncLog::TYPE_ORDER, JubelioSyncLog::OK, 'Pesanan ' . $ref, [
                'reference' => $link->jubelio_salesorder_no, 'jubelio_salesorder_id' => $link->jubelio_salesorder_id,
                'message'   => $wasUnpaid
                    ? "SO {$so->order_number} di-void otomatis (belum dibayar / dibatalkan di marketplace) — reservasi stok dilepas."
                    : "SO {$so->order_number} di-void otomatis (dibatalkan di Jubelio sebelum barang keluar) — Faktur ikut di-void.",
            ]);
        } catch (\Throwable $e) {
            $link->last_error = 'Gagal auto-void: ' . $e->getMessage();
            $link->save();
            JubelioSyncLog::record(JubelioSyncLog::TYPE_ORDER, JubelioSyncLog::FAIL, 'Pesanan ' . $ref, [
                'reference' => $link->jubelio_salesorder_no, 'jubelio_salesorder_id' => $link->jubelio_salesorder_id,
                'message'   => 'Gagal auto-void SO: ' . $e->getMessage() . ' — tangani manual.',
            ]);
            Log::error('Jubelio cancelOrder auto-void gagal', ['id' => $link->jubelio_salesorder_id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Pembatalan marketplace atas pesanan yang barangnya SUDAH keluar → buka kasus Retur
     * tahap `baru`, tanpa menyentuh SO/Faktur/Surat Jalan sama sekali.
     *
     * Tak ada jurnal & tak ada pergerakan stok di sini: retur lahir sebagai draft di tahap
     * `baru`, jadi omzet tetap diakui dan barang tetap tercatat keluar sampai admin
     * mendefinisikan kasusnya.
     *
     * Kondisi item default `damaged` = anggapan paling hati-hati: barang hilang DAN dananya
     * tidak diganti. Saat admin memilih Jenis Retur "Paket Hilang", form mengubahnya jadi
     * `tidak_kembali` (dana diganti marketplace, penjualan tidak dibalik); kalau klaimnya
     * ternyata ditolak, kondisinya dikembalikan ke `damaged`. Bila barangnya justru benar-benar
     * dikembalikan pembeli, admin memilih `good`/`repair` setelah memeriksa paketnya.
     */
    private function openReturnCaseInsteadOfVoid(SalesOrder $so, JubelioOrderLink $link, string $ref): void
    {
        // Pesanan MITRA: tak ada retur marketplace otomatis — siapa yang menanggung (partner
        // ditagih / Noud) diputuskan admin di halaman Mitra Dropship (selesaikanPesananMitra).
        if ($this->soMilikMitra((int) $so->id)) {
            $link->save();
            JubelioSyncLog::record(JubelioSyncLog::TYPE_ORDER, JubelioSyncLog::OK, 'Pesanan ' . $ref, [
                'reference' => $link->jubelio_salesorder_no, 'jubelio_salesorder_id' => $link->jubelio_salesorder_id,
                'message'   => "Pesanan mitra {$so->order_number} dibatalkan setelah diserahkan ke kurir — menunggu keputusan di Mitra Dropship.",
            ]);
            return;
        }

        // Klaim atomik return_created — flag yang sama dipakai syncReturns, supaya kasus ini
        // tak berlipat bila Jubelio kemudian juga menampilkannya di daftar retur.
        $claimed = JubelioOrderLink::where('id', $link->id)
            ->where('return_created', false)
            ->update(['return_created' => true]);

        if (!$claimed) {
            $link->save();
            JubelioSyncLog::record(JubelioSyncLog::TYPE_ORDER, JubelioSyncLog::OK, 'Pesanan ' . $ref, [
                'reference' => $link->jubelio_salesorder_no, 'jubelio_salesorder_id' => $link->jubelio_salesorder_id,
                'message'   => "SO {$so->order_number} dibatalkan di Jubelio setelah barang keluar — kasus retur sudah ada, dilewati.",
            ]);
            return;
        }

        try {
            $return = $this->createShippedCancellationReturn($so);

            if (!$return) {
                // Tak ada item yang bisa dipetakan → lepas klaim agar bisa dicoba lagi.
                JubelioOrderLink::where('id', $link->id)->update(['return_created' => false]);
                $link->last_error = 'Batal setelah kirim, tapi kasus retur gagal dibuat (item tak terpetakan) — tangani manual.';
                $link->save();
                JubelioSyncLog::record(JubelioSyncLog::TYPE_ORDER, JubelioSyncLog::FAIL, 'Pesanan ' . $ref, [
                    'reference' => $link->jubelio_salesorder_no, 'jubelio_salesorder_id' => $link->jubelio_salesorder_id,
                    'message'   => "SO {$so->order_number} dibatalkan setelah barang keluar, tapi item tak terpetakan — buat retur manual.",
                ]);
                return;
            }

            $link->last_error = null;
            $link->save();

            JubelioSyncLog::record(JubelioSyncLog::TYPE_ORDER, JubelioSyncLog::OK, 'Pesanan ' . $ref, [
                'reference' => $link->jubelio_salesorder_no, 'jubelio_salesorder_id' => $link->jubelio_salesorder_id,
                'message'   => "SO {$so->order_number} dibatalkan di Jubelio SETELAH barang keluar — tidak di-void. "
                    . "Kasus retur {$return->return_number} dibuka (tahap Retur Baru); SO/Faktur/Surat Jalan dibiarkan utuh.",
            ]);
        } catch (\Throwable $e) {
            JubelioOrderLink::where('id', $link->id)->update(['return_created' => false]);
            $link->last_error = 'Gagal membuka kasus retur: ' . $e->getMessage();
            $link->save();
            JubelioSyncLog::record(JubelioSyncLog::TYPE_ORDER, JubelioSyncLog::FAIL, 'Pesanan ' . $ref, [
                'reference' => $link->jubelio_salesorder_no, 'jubelio_salesorder_id' => $link->jubelio_salesorder_id,
                'message'   => 'Gagal membuka kasus retur: ' . $e->getMessage() . ' — tangani manual.',
            ]);
            Log::error('Jubelio openReturnCase gagal', ['id' => $link->jubelio_salesorder_id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Draft retur dari barang yang BENAR-BENAR terkirim (baris Surat Jalan posted), bukan dari
     * qty pesanan — pengiriman sebagian hanya boleh melahirkan retur sebesar yang terkirim.
     *
     * Retur ditautkan ke Faktur bila ada yang aktif (agar pembalikan omzet mengenai akun
     * Penjualan), selain itu ke SO (mengenai Uang Muka Penjualan).
     */
    private function createShippedCancellationReturn(SalesOrder $so): ?SalesReturn
    {
        /*
         * Dicocokkan lewat BARIS PESANAN (sales_order_item_id), bukan lewat product_id.
         * Surat Jalan tidak selalu memuat produk yang sama dengan fakturnya: paket
         * dikirim sebagai komponennya (faktur "Frame 3R", SJ "Body + Kaki") dan varian
         * bisa diganti saat packing. Dulu dicocokkan per produk, sehingga kedua kasus
         * itu gagal jadi retur ("item tak terpetakan") dan pesanannya menggantung di
         * tab Pembatalan dengan anjuran void manual.
         */
        $deliveries = \App\Modules\Sales\Models\SalesDelivery::with('items')
            ->where('sales_order_id', $so->id)
            ->where('status', 'posted')
            ->get();

        $perBaris = [];   // sales_order_item_id => ['sama' => qty produk sama, 'ada' => bool]
        $perProduk = [];  // cadangan untuk baris SJ lama tanpa sales_order_item_id
        foreach ($deliveries as $delivery) {
            foreach ($delivery->items as $di) {
                $qty = (float) $di->qty;
                if ($qty <= 0) {
                    continue;
                }
                if ($di->sales_order_item_id) {
                    $perBaris[$di->sales_order_item_id][] = $di;
                } elseif ($di->product_id) {
                    $perProduk[$di->product_id] = ($perProduk[$di->product_id] ?? 0) + $qty;
                }
            }
        }

        if (empty($perBaris) && empty($perProduk)) {
            return null;
        }

        $invoice = \App\Models\SalesInvoice::with('items')
            ->where('sales_order_id', $so->id)
            ->whereNotIn('status', ['void', 'cancelled'])
            ->latest('id')
            ->first();

        $doc = $invoice ?: $so->loadMissing('items');

        $items = [];
        foreach ($doc->items as $docItem) {
            if (!$docItem->product_id || (float) $docItem->qty <= 0) {
                continue;
            }

            // Baris faktur menunjuk baris SO-nya; baris SO ya dirinya sendiri.
            $soItemId = $invoice ? $docItem->sales_order_item_id : $docItem->id;
            $baris    = $soItemId ? ($perBaris[$soItemId] ?? []) : [];

            if ($baris) {
                $sama = collect($baris)->where('product_id', $docItem->product_id)->sum(fn ($di) => (float) $di->qty);
                // Produk sama → qty terkirim apa adanya. Beda produk (komponen paket /
                // varian pengganti) → qty-nya bukan satuan faktur; baris ini dianggap
                // terkirim penuh, dan admin mengoreksinya saat cek barang.
                $qty = $sama > 0 ? $sama : (float) $docItem->qty;
            } elseif (isset($perProduk[$docItem->product_id])) {
                $qty = $perProduk[$docItem->product_id];
            } else {
                continue;
            }

            $items[] = [
                'invoice_item_id' => $docItem->id,
                'qty'             => min($qty, (float) $docItem->qty),
                // Anggapan paling hati-hati sampai admin memeriksa kasusnya: barang hilang
                // DAN dananya tidak diganti. Lihat docblock openReturnCaseInsteadOfVoid.
                'condition'       => 'damaged',
            ];
        }

        if (empty($items)) {
            return null;
        }

        $dto = new SalesReturnDTO(
            customer_id: $so->customer_id,
            items: $items,
            date: now()->toDateString(),
            invoice_id: $invoice?->id,
            sales_order_id: $invoice ? null : $so->id,
        );

        // DRAFT tahap `baru` — belum ada jurnal & stok sampai diputuskan manual.
        return $this->returnService->saveDraft($dto, 'baru');
    }

    /** Void DP/uang muka (mirror PaymentController::void). Dipanggil di dalam transaksi. */
    private function voidAdvancePaymentInternal(\App\Models\CustomerPayment $payment): void
    {
        foreach ($payment->allocations as $alloc) {
            if ($alloc->salesOrder) {
                $alloc->salesOrder->paid_amount = max(0, (float) $alloc->salesOrder->paid_amount - (float) $alloc->amount);
                $alloc->salesOrder->save();
            }
            if ($alloc->invoice) {
                $alloc->invoice->paid_amount = max(0, (float) $alloc->invoice->paid_amount - (float) $alloc->amount);
                $alloc->invoice->save();
            }
        }

        // Saldo lebih bayar yang dibuat payment ini tak boleh sudah terpakai transaksi lain.
        $customerId = $payment->customer_id;
        $balance = (float) \App\Models\CustomerOverpayment::where('customer_id', $customerId)->sum('amount');
        $thisNet = (float) \App\Models\CustomerOverpayment::where('customer_id', $customerId)
            ->where('reference', $payment->payment_number)->sum('amount');
        if (($balance - $thisNet) < -0.01) {
            throw new \Exception('Saldo lebih bayar dari DP ini sudah terpakai transaksi lain — batalkan transaksi itu dulu.');
        }
        \App\Models\CustomerOverpayment::where('reference', $payment->payment_number)->delete();
        \App\Modules\Sales\Models\SalesAdvance::where('advance_number', 'ADV-' . $payment->payment_number)->delete();
        \App\Core\Journal\Journal::where('reference_type', 'customer_payment')
            ->where('reference_id', $payment->id)->update(['status' => 'void', 'voided_at' => now()]);

        $payment->status = 'void';
        $payment->save();
    }

    /**
     * OP auto-preorder milik SO yang di-void → batalkan (mirror SalesOrderController).
     *
     * Dulu hanya status 'draft' yang dibatalkan, padahal OP preorder LAHIR 'confirmed' —
     * akibatnya pesanan yang dibatalkan pembeli (sering hanya 1 menit setelah masuk) tetap
     * diproduksi dan barangnya jadi kelebihan stok. ProductionOrderService::cancel() menolak
     * OP yang sudah mulai dikerjakan / terlibat penggabungan; yang gagal cukup dicatat —
     * void SO tidak boleh batal karena produksinya sudah jalan.
     */
    private function cancelAutoPreorderProductions(SalesOrder $so): void
    {
        $pos = \App\Modules\Production\Models\ProductionOrder::where('sales_order_id', $so->id)
            ->where('created_via', 'auto_preorder')
            ->whereNotIn('status', ['cancelled', 'finalized'])
            ->get();

        foreach ($pos as $po) {
            try {
                app(\App\Modules\Production\Services\ProductionOrderService::class)->cancel($po->id);
                $po->refresh()->forceFill([
                    'notes' => trim(($po->notes ?? '') . "\n[Auto-cancel: SO {$so->order_number} dibatalkan di Jubelio]"),
                ])->save();
            } catch (\Throwable $e) {
                Log::warning('OP auto_preorder tidak bisa dibatalkan saat SO Jubelio di-void', [
                    'production_order_id' => $po->id,
                    'order_number'        => $po->order_number,
                    'status'              => $po->status,
                    'sales_order_id'      => $so->id,
                    'message'             => $e->getMessage(),
                ]);
            }
        }
    }

    // ───────────────────────────── Tahap A: Sales Order (reservasi stok) ─────────────────────────────

    /**
     * Buat Sales Order ERP dari pesanan Jubelio + posting (confirm) agar stok ter-reserve.
     * Dijalankan bahkan untuk pesanan BELUM dibayar — tujuannya menyamakan reservasi stok ERP
     * dengan Jubelio supaya selisih stok mudah dideteksi. TIDAK memposting DP (lihat ensureDp),
     * jadi produksi preorder belum terpicu untuk order yang mungkin batal/tidak jadi bayar.
     *
     * Idempotent: resolusi item & fee di luar lock (ada API call); pembuatan SO di dalam
     * transaksi dgn lock baris link + cek-ulang sales_order_id agar webhook+cron tak membuat
     * SO (dan reservasi stok) dobel.
     */
    private function ensureSalesOrder(array $detail, JubelioOrderLink $link): void
    {
        $setting = $this->setting();

        $store      = $this->storeName($detail);
        $storeId    = (int) ($detail['store_id'] ?? 0) ?: null;
        $channelId  = (int) ($detail['channel_id'] ?? 0) ?: null;
        $customerId = JubelioChannelMap::resolveCustomerId($store, $storeId, $channelId) ?: $setting->default_customer_id;
        $warehouseId = $setting->default_warehouse_id;

        if (!$customerId || !$warehouseId) {
            $this->fail($link, 'Customer/gudang default Jubelio belum diatur (Settings → Jubelio).');
            return;
        }

        // Resolusi semua item dulu — jangan buat SO sebagian bila ada item tak dikenal.
        $resolved = $this->resolveItems($detail['items'] ?? []);
        if ($resolved === null) {
            $this->fail($link, 'Sebagian item pesanan tidak cocok dengan produk ERP (SKU belum sinkron).');
            return;
        }
        if (empty($resolved)) {
            $this->fail($link, 'Pesanan tanpa item yang dapat diproses.');
            return;
        }

        // Toko MITRA DROPSHIP → pesanan ini penjualan Noud ke partner: harga baris = harga beli
        // partner, bukan harga jual pembeli. Harga beli yang belum diisi dibiarkan 0 supaya
        // produksi & pengiriman tak tertahan; fakturnya menunggu sampai harganya lengkap
        // (MitraDropshipService::lengkapiHargaSo).
        $mitra = $this->mitraSvc()->untukCustomer((int) $customerId);
        $nilaiJualMitra = null;
        if ($mitra) {
            // Harga jual barang di toko partner disimpan terpisah (laporan omzet & untung partner).
            $nilaiJualMitra = round(array_sum(array_column($resolved, 'line_total')), 2);
            $tanggal = $this->orderDate($detail);
            $kosong = [];
            foreach ($resolved as $i => $r) {
                $harga = $this->mitraSvc()->hargaBeli($mitra, (int) $r['product']->id, $tanggal) ?? 0.0;
                if ($harga <= 0) {
                    $kosong[] = $r['product']->sku;
                }
                $resolved[$i]['unit_price'] = $harga;
                $resolved[$i]['line_total'] = round($harga * $r['qty'], 2);
            }
            if ($kosong) {
                JubelioSyncLog::record(JubelioSyncLog::TYPE_ORDER, JubelioSyncLog::FAIL, 'Pesanan ' . ($detail['salesorder_no'] ?? $link->jubelio_salesorder_id), [
                    'reference'             => $detail['salesorder_no'] ?? null,
                    'jubelio_salesorder_id' => $link->jubelio_salesorder_id,
                    'message'               => 'Harga beli mitra ' . $mitra->nama_toko . ' belum diisi: ' . implode(', ', $kosong)
                        . '. Pesanan tetap diproses; faktur menunggu harga diisi.',
                ]);
            }
        }

        DB::transaction(function () use ($detail, $link, $customerId, $warehouseId, $resolved, $store, $mitra, $nilaiJualMitra) {
            // Lock baris link + cek-ulang: webhook & cron bisa konkuren membuat SO untuk pesanan
            // yang sama → reservasi stok dobel. Lock memastikan hanya satu proses yang membuat.
            $locked = JubelioOrderLink::where('id', $link->id)->lockForUpdate()->first();
            if (!$locked || $locked->sales_order_id) {
                if ($locked) {
                    $link->sales_order_id = $locked->sales_order_id; // sinkron utk dispatch DP di luar
                }
                return;
            }

            $poNumber = $detail['salesorder_no'] ?? ('JBL-' . $link->jubelio_salesorder_id);

            $subtotal = 0.0;
            foreach ($resolved as $r) {
                $subtotal += $r['line_total'];
            }
            $shipping   = (float) ($detail['shipping_cost'] ?? 0);
            $grandTotal = (float) ($detail['grand_total'] ?? ($subtotal + $shipping));

            // Rekonsiliasi potongan marketplace (lihat resolveMarketplaceFee): bila Jubelio
            // tidak melaporkan potongan (mis. TikTok Tokopedia), pakai estimasi dari setting.
            // Mitra: ongkir & potongan marketplace urusan partner dengan marketplace-nya, bukan
            // bagian tagihan Noud — SO cukup sebesar harga beli barangnya.
            $fees           = $mitra
                ? ['fee' => 0.0, 'expense' => 0.0]
                : $this->resolveMarketplaceFee($subtotal, $shipping, $grandTotal, $customerId);
            if ($mitra) {
                $shipping = 0.0;
            }
            $marketplaceFee = $fees['fee'];
            $expense        = $fees['expense'];

            // grand_total SO = nilai KOTOR (sebelum biaya admin marketplace), SENGAJA tidak
            // memakai $fees['grand_total'] yang sudah bersih. Aturan alur marketplace:
            // biaya admin di SO hanya ESTIMASI, pemotongan sesungguhnya terjadi di FAKTUR.
            //
            // Konsekuensinya DP = kotor, dan itulah yang membuat retur menutup rapi: retur atas
            // SO menjurnal Dr Uang Muka / Cr Saldo Ditahan sebesar nilai KOTOR (SalesReturnService
            // ::getRevenueReversalLines). Ketika DP masih bersih, selisih sebesar biaya admin
            // menggantung selamanya di 2105 & hold. Nilai kotor juga yang dibayarkan marketplace
            // saat klaim paket hilang menang, sehingga rekonsiliasi ikut cocok.
            //
            // Faktur TIDAK terpengaruh: ensureInvoice() menghitung fee-nya sendiri dari detail
            // Jubelio, tidak membaca grand_total SO — jadi faktur tetap bersih & beban admin
            // tetap dibebankan SEKALI di jurnal faktur. Selisih kotor↔bersih di akun hold
            // ditutup oleh baris reklas $gap di MarketplaceEngineService.
            //
            // Rumusnya sengaja identik dengan SO manual ERP (SalesOrderService::applyItemsAndTotals)
            // dan dengan resolveGross() di rekonsiliasi: kotor = faktur.grand_total + fee.
            $grandTotal = round($subtotal + $shipping + $expense, 2);

            $so = SalesOrder::create([
                'order_number'          => NumberGeneratorService::forCustomer('SO', $customerId, $poNumber),
                'customer_id'           => $customerId,
                'customer_po_number'    => $poNumber,
                'warehouse_id'          => $warehouseId,
                'delivery_method'       => 'kurir',
                'order_date'            => $this->orderDate($detail),
                // Catatan pembeli ASLI dari Jubelio (field "note", mis. "Tlg packingan aman ya").
                // Kosongkan bila pembeli tak menulis catatan — jangan isi teks identitas pesanan
                // (channel & nomor PO sudah tampil di kartu + tersimpan di customer_po_number).
                'notes'                 => trim((string) ($detail['note'] ?? '')) ?: null,
                'status'                => SalesOrderStatus::DRAFT->value,
                'subtotal'              => $subtotal,
                'discount_total'        => 0,
                'global_discount_type'  => 'nominal',
                'global_discount_value' => 0,
                'global_discount_amount'=> 0,
                'shipping_cost'         => $shipping,
                'additional_fee'        => $expense,
                'marketplace_fee'       => $marketplaceFee,
                'grand_total'           => $grandTotal,
            ]);

            foreach ($resolved as $r) {
                SalesOrderItem::create([
                    'sales_order_id'     => $so->id,
                    'product_id'         => $r['product']->id,
                    'description'        => $r['description'],
                    'unit_name'          => $r['product']->base_unit,
                    'conversion_to_base' => 1,
                    'qty'                => $r['qty'],
                    'unit_price'         => $r['unit_price'],
                    'discount_type'      => 'nominal',
                    'discount_value'     => 0,
                    'discount_per_unit'  => 0,
                    'net_unit_price'     => $r['unit_price'],
                    'line_subtotal'      => $r['line_total'],
                    'line_discount'      => 0,
                    'line_total'         => $r['line_total'],
                ]);
            }

            // Posting SO → reservasi stok. Produksi preorder TIDAK terpicu di sini (pemicunya
            // posting DP — lihat ensureDp), agar order belum-bayar tak meninggalkan OP.
            $this->orderService->confirm($so->id);

            $locked->sales_order_id = $so->id;
            $locked->store = $store ?: $locked->store;
            if ($mitra) {
                $locked->mitra_nilai_jual = $nilaiJualMitra;
            }
            $locked->last_error = null;
            $locked->save();

            // Sinkron ke instance luar agar save() metadata di syncOrderById tak me-revert,
            // dan agar dispatch DP (ensureDp) di luar transaksi melihat sales_order_id.
            $link->sales_order_id = $locked->sales_order_id;
            $link->store = $locked->store;
            $link->last_error = null;

            JubelioSyncLog::record(JubelioSyncLog::TYPE_ORDER, JubelioSyncLog::OK, 'Pesanan ' . ($locked->jubelio_salesorder_no ?: $locked->jubelio_salesorder_id), [
                'reference'             => $locked->jubelio_salesorder_no,
                'jubelio_salesorder_id' => $locked->jubelio_salesorder_id,
                'message'               => 'Sales Order ' . $so->order_number . ' dibuat — stok ter-reserve, menunggu pembayaran' . ($store ? " ({$store})" : ''),
                'meta'                  => ['sales_order_id' => $so->id, 'grand_total' => (float) $so->grand_total],
            ]);
        });
    }

    /**
     * Notifikasi web ke tim packing untuk pesanan marketplace INSTANT yang baru masuk.
     *
     * Klaim atomik pada packing_notified_at memastikan hanya SATU proses yang mengirim,
     * walau webhook & cron memproses pesanan baru yang sama nyaris bersamaan. Kegagalan
     * kirim (VAPID belum diatur / push error) tidak boleh mengganggu alur sinkron.
     */
    private function notifyPackingNewInstant(JubelioOrderLink $link): void
    {
        $claimed = JubelioOrderLink::where('id', $link->id)
            ->whereNull('packing_notified_at')
            ->update(['packing_notified_at' => now()]);
        if (!$claimed) {
            return; // sudah diberitahu oleh proses lain
        }
        $link->packing_notified_at = now();

        $store = $link->store ?: 'Marketplace';
        $parts = [];
        if ($link->snap_customer)   { $parts[] = $link->snap_customer; }
        if ($link->snap_item_count) { $parts[] = $link->snap_item_count . ' item'; }
        if ($link->shipper)         { $parts[] = $link->shipper; }
        $detail = $parts ? ' — ' . implode(' • ', $parts) : '';

        try {
            app(WebPushNotifier::class)->notifyErpUsers(
                "⚡ Pesanan Instant Baru — {$store}",
                "Segera proses & kirim{$detail}",
                [
                    'url' => route('pos.fulfillment.perlu-diproses'),
                    'tag' => 'jubelio-instant-' . $link->id,
                ]
            );
        } catch (\Throwable $e) {
            Log::warning('Notifikasi packing (pesanan instant) gagal: ' . $e->getMessage());
        }
    }

    /**
     * Posting DP/uang muka untuk SO marketplace yang SUDAH dibayar di channel. Dipisah dari
     * pembuatan SO supaya SO bisa dibuat lebih dulu (reservasi stok) sejak order belum dibayar.
     * Memicu settlement Hold→Wallet (saat invoice) & produksi preorder (SalesAdvanceObserver).
     * Idempotent: lock baris link + cek-ulang dp_posted agar webhook+cron tak posting DP dobel.
     */
    private function ensureDp(JubelioOrderLink $link): void
    {
        DB::transaction(function () use ($link) {
            $locked = JubelioOrderLink::where('id', $link->id)->lockForUpdate()->first();
            if (!$locked || !$locked->sales_order_id || $locked->dp_posted) {
                if ($locked) {
                    $link->dp_posted = $locked->dp_posted;
                    $link->customer_payment_id = $locked->customer_payment_id;
                }
                return;
            }

            $so = SalesOrder::find($locked->sales_order_id);
            if (!$so) {
                return;
            }

            // Bayar DP = grand_total SO. Untuk marketplace, kas = akun Titipan/Hold marketplace
            // sehingga settlement (Hold→Wallet) saat invoice menutup dengan rapi.
            $this->postAdvance($so, (int) $so->customer_id, $locked);
            $locked->save();

            // Sinkron ke instance luar agar save() metadata di syncOrderById tak me-revert flag.
            $link->dp_posted = $locked->dp_posted;
            $link->customer_payment_id = $locked->customer_payment_id;

            JubelioSyncLog::record(JubelioSyncLog::TYPE_ORDER, JubelioSyncLog::OK, 'Pesanan ' . ($locked->jubelio_salesorder_no ?: $locked->jubelio_salesorder_id), [
                'reference'             => $locked->jubelio_salesorder_no,
                'jubelio_salesorder_id' => $locked->jubelio_salesorder_id,
                'message'               => 'DP/uang muka diposting untuk SO ' . $so->order_number . ' (pesanan dibayar).',
                'meta'                  => ['sales_order_id' => $so->id, 'grand_total' => (float) $so->grand_total],
            ]);
        });
    }

    /**
     * Posting uang muka (DP) sebesar grand_total ke akun hold marketplace.
     * Bila customer bukan marketplace / tak ada akun hold, DP dilewati (alur AR biasa).
     */
    private function postAdvance(SalesOrder $so, int $customerId, JubelioOrderLink $link): void
    {
        $config = MarketplaceConfig::where('customer_id', $customerId)->where('is_active', true)->first();
        $cashAccountId = $config?->account_receivable_hold_id;

        if (!$cashAccountId) {
            Log::info('Jubelio DP dilewati (tanpa akun hold marketplace)', ['so' => $so->id, 'customer' => $customerId]);
            $link->dp_posted = true; // tandai agar tidak dicoba ulang; invoice nanti pakai AR biasa
            // Pesanan mitra dropship memang tanpa DP; produksi preorder yang biasanya dipicu
            // posting DP (SalesAdvanceObserver) dipicu langsung di sini.
            if ($this->mitraSvc()->untukCustomer($customerId)) {
                $this->mitraSvc()->picuProduksi($so);
            }
            return;
        }

        $payment = $this->paymentService->create([
            'customer_id'     => $customerId,
            'date'            => $so->order_date,
            'cash_account_id' => $cashAccountId,
            'amount'          => (float) $so->grand_total,
            'payment_type'    => 'advance',
            'sales_order_id'  => $so->id,
            'notes'           => 'DP Jubelio ' . $so->customer_po_number,
        ]);

        $this->paymentService->post($payment->id, null, [], [$so->id], false);

        $link->dp_posted = true;
        $link->customer_payment_id = $payment->id;
    }

    // ───────────────────────────── Tahap B: Surat Jalan ─────────────────────────────

    /**
     * Buat Surat Jalan ERP SEGERA saat "Proses Pesanan" marketplace berhasil (Faktur
     * Jubelio terbit → stok dipotong di Jubelio), supaya stok ERP keluar di waktu yang
     * sama, bukan menunggu cron. Idempoten via flag sj_created + lock baris link; cron
     * Tahap B (cek !sj_created) otomatis melewatinya & hanya memindah tab saat shipped.
     * Return true bila SJ baru dibuat.
     */
    public function createDeliveryOnProcess(JubelioOrderLink $link): bool
    {
        return DB::transaction(function () use ($link) {
            $locked = JubelioOrderLink::where('id', $link->id)->lockForUpdate()->first();
            if (!$locked || !$locked->sales_order_id || $locked->sj_created) {
                return false;
            }
            $this->ensureDelivery($locked);

            // Faktur menyusul barang keluar, dalam transaksi & kunci yang sama. Tanpa ini,
            // menekan "Proses Pesanan" hanya menghasilkan Surat Jalan dan fakturnya baru
            // muncul saat cron menyinkron pesanan itu lagi — omzet & HPP tertunda tanpa
            // alasan, dan operator melihat pesanan terproses tapi tak berfaktur.
            // Pesanan mitra dropship baru ditagih saat selesai — bukan saat diproses.
            if ($locked->sj_created && !$locked->invoice_posted && !$this->soMilikMitra((int) $locked->sales_order_id)) {
                $this->ensureInvoice([], $locked);
            }

            return true;
        });
    }

    private function ensureDelivery(JubelioOrderLink $link): void
    {
        $so = SalesOrder::find($link->sales_order_id);
        if (!$so) {
            return;
        }
        $delivery = $this->deliveryService->createFromOrder($so, 'kurir');
        if ($delivery) {
            $this->deliveryService->post($delivery->id);
        }
        $link->sj_created = true;
        $link->save();
        JubelioSyncLog::record(JubelioSyncLog::TYPE_ORDER, JubelioSyncLog::OK, 'Pesanan ' . ($link->jubelio_salesorder_no ?: $link->jubelio_salesorder_id), [
            'reference'             => $link->jubelio_salesorder_no,
            'jubelio_salesorder_id' => $link->jubelio_salesorder_id,
            'message'               => 'Surat Jalan dibuat untuk SO ' . $so->order_number . ' (stok keluar).',
        ]);
    }

    // ──────────────────── Faktur (terbit saat barang keluar gudang) ────────────────────

    /**
     * Terbitkan faktur sebesar barang yang BENAR-BENAR sudah dikirim, mengikuti Sales Order
     * persis: nilai KOTOR, tanpa biaya admin marketplace.
     *
     * KENAPA saat pengiriman, bukan saat pesanan selesai. Pesanan marketplace yang berakhir
     * retur atau paket hilang tidak pernah berstatus "selesai" di Jubelio, jadi dulu fakturnya
     * tak pernah terbit. Akibatnya permanen: omzetnya tak pernah diakui, HPP & Persediaan tak
     * pernah masuk buku besar (Surat Jalan tidak menjurnal apa pun), saldo ditahan mengendap,
     * dan baris settlement-nya tak punya faktur untuk dicocokkan saat rekonsiliasi.
     *
     * KENAPA tanpa biaya admin. Saat barang keluar, marketplace belum memotong apa pun —
     * angkanya masih taksiran. Fee dibebankan nanti oleh MarketplaceEngineService saat pesanan
     * selesai (lihat ensureSettlement), dan selisihnya terhadap potongan sebenarnya dikoreksi
     * lagi saat rekonsiliasi settlement. Faktur ditandai `fee_at_settlement` supaya rekonsiliasi
     * tahu grand_total-nya sudah kotor.
     *
     * QTY diambil dari Surat Jalan yang sudah posted, bukan dari sisa qty SO — supaya
     * pengiriman bertahap menghasilkan faktur bertahap yang sepadan.
     */
    private function ensureInvoice(array $detail, JubelioOrderLink $link): void
    {
        $so = SalesOrder::with('items')->find($link->sales_order_id);
        if (!$so) {
            return;
        }

        // Idempotensi tambahan: bila SO sudah punya invoice, cukup tandai.
        if (\App\Models\SalesInvoice::where('sales_order_id', $so->id)->exists()) {
            $link->invoice_posted = true;
            $link->save();
            return;
        }

        // Mitra: baris yang harga belinya belum ada saat pesanan masuk dilengkapi dulu. Masih
        // ada yang kosong → faktur ditunda (link tetap belum berfaktur, dicoba lagi oleh
        // terbitkanFakturMitraTertunda) — faktur bernilai 0 akan menagih partner terlalu kecil.
        $mitra = $this->mitraSvc()->untukCustomer((int) $so->customer_id);
        if ($mitra && !$this->fakturMitraNol) {
            $kosong = $this->mitraSvc()->lengkapiHargaSo($so, $mitra);
            if ($kosong) {
                JubelioSyncLog::record(JubelioSyncLog::TYPE_ORDER, JubelioSyncLog::FAIL, 'Pesanan ' . ($link->jubelio_salesorder_no ?: $link->jubelio_salesorder_id), [
                    'reference'             => $link->jubelio_salesorder_no,
                    'jubelio_salesorder_id' => $link->jubelio_salesorder_id,
                    'message'               => 'Faktur mitra ' . $mitra->nama_toko . ' ditunda — harga beli belum diisi: ' . implode(', ', $kosong) . '.',
                ]);
                return;
            }
            $so = $so->fresh('items');
        }

        $invoice = $this->terbitkanFakturPengiriman(
            $so,
            $mitra ? 0.0 : (float) ($detail['shipping_cost'] ?? $so->shipping_cost ?? 0)
        );

        $link->invoice_posted = true;
        // Jangan timpa dgn null bila dipanggil tanpa payload Jubelio (jalur tombol Proses).
        $link->jubelio_invoice_id = $detail['invoice_id'] ?? $link->jubelio_invoice_id;
        // Mitra: rupiah yang disisihkan partner (Lampiran C) dibekukan saat ditagih — ditagih
        // bersama faktur tapi di luar faktur (melunasi pinjaman iklan / tabungan modal).
        if ($mitra && $invoice && !$this->fakturMitraNol) {
            $link->mitra_disisihkan = $this->mitraSvc()->hitungDisisihkan($invoice);
        }
        $link->save();

        if (!$invoice) {
            return; // tak ada baris terkirim yang belum difakturkan
        }

        JubelioSyncLog::record(JubelioSyncLog::TYPE_ORDER, JubelioSyncLog::OK, 'Pesanan ' . ($link->jubelio_salesorder_no ?: $link->jubelio_salesorder_id), [
            'reference'             => $link->jubelio_salesorder_no,
            'jubelio_salesorder_id' => $link->jubelio_salesorder_id,
            'message'               => 'Invoice ' . ($invoice->invoice_number ?? '') . ' dibuat & diposting untuk SO ' . $so->order_number . '.',
            'meta'                  => ['invoice_id' => $invoice->id ?? null],
        ]);
    }

    /**
     * Terbitkan & posting faktur pengiriman untuk sebuah SO marketplace.
     *
     * Dipakai dua tempat dengan aturan yang sama persis: sinkron Jubelio (saat Surat Jalan
     * terbit) dan command faktur susulan untuk pesanan lama. Sengaja satu implementasi supaya
     * keduanya tak pernah menyimpang.
     *
     * @return SalesInvoice|null null bila tak ada baris terkirim yang belum difakturkan.
     */
    public function terbitkanFakturPengiriman(SalesOrder $so, ?float $shippingOverride = null): ?\App\Models\SalesInvoice
    {
        $so->loadMissing('items.product');
        $shipping = $shippingOverride !== null ? (float) $shippingOverride : (float) ($so->shipping_cost ?? 0);

        // Qty yang sudah KELUAR lewat Surat Jalan posted, per PRODUK untuk seluruh SO — bukan
        // per baris SO. `sales_order_item_id` di baris SJ tak bisa dipercaya untuk menghitung:
        //  - bundle dikirim sebagai KOMPONEN: satu baris SO = beberapa baris SJ;
        //  - SJ menggabung per produk (SalesDeliveryService::addNeeded), jadi pesanan Jubelio
        //    yang memecah "qty 5" jadi 5 baris SO @1 keluar sebagai SATU baris SJ qty 5 yang
        //    menunjuk baris SO pertama saja.
        // Maka qty terkirim dikumpulkan per produk lalu dibagikan ulang ke baris-baris SO.
        $sjPosted = \App\Modules\Sales\Models\SalesDelivery::query()
            ->where('sales_order_id', $so->id)->where('status', 'posted')->pluck('id');
        $stokKeluar = \App\Modules\Sales\Models\SalesDeliveryItem::query()
            ->whereIn('sales_delivery_id', $sjPosted)
            ->selectRaw('product_id, SUM(qty) q')
            ->groupBy('product_id')
            ->pluck('q', 'product_id')
            ->map(fn ($q) => (float) $q)
            ->all();

        $items = [];
        $subtotal = 0.0;
        foreach ($so->items as $soItem) {
            // Sebesar yang sudah dikirim & belum difakturkan — bukan sisa qty pesanan. Jasa /
            // non-stok tak pernah lewat SJ: ikut penuh begitu ada pengiriman.
            $dikirim = in_array($soItem->product?->sale_type, ['service', 'non_stock'], true)
                ? ($sjPosted->isNotEmpty() ? (float) $soItem->qty : 0.0)
                : $this->ambilDariStokKeluar($soItem, $stokKeluar);
            $remaining = $dikirim - (float) $soItem->qty_invoiced;
            if ($remaining <= 0) {
                continue;
            }
            $unit = (float) $soItem->net_unit_price ?: (float) $soItem->unit_price;
            $subtotal += $unit * $remaining;
            $items[] = new SalesInvoiceItemDTO(
                sales_order_item_id: $soItem->id,
                product_id: $soItem->product_id,
                description: (string) ($soItem->description ?? ''),
                item_type: 'product',
                qty: $remaining,
                unit_price: $unit,
                discount_type: 'nominal',
                discount_value: 0,
                discount_amount: 0,
                ppn_percent: 0,
                pph_percent: 0,
            );
        }

        if (empty($items)) {
            return null;
        }

        // Biaya admin marketplace SENGAJA 0 di sini — lihat docblock. Yang ikut hanyalah biaya
        // tambahan yang sudah melekat di SO (mis. biaya layanan yang menambah nilai pesanan),
        // supaya nilai faktur sama persis dengan nilai kotor SO.
        $marketplaceFee = 0.0;
        $additionalFee  = (float) ($so->additional_fee ?? 0);

        // Mitra dropship: faktur = harga beli partner saja, tanpa konvensi marketplace.
        $mitra = $this->mitraSvc()->untukCustomer((int) $so->customer_id);
        if ($mitra) {
            $additionalFee = 0.0;
        }

        $dto = new SalesInvoiceDTO(
            sales_order_id: $so->id,
            customer_id: $so->customer_id,
            warehouse_id: $so->warehouse_id,
            invoice_date: now()->toDateString(),
            global_discount_type: 'nominal',
            global_discount_value: 0,
            ppn_percent: 0,
            pph_percent: 0,
            shipping_cost: $shipping,
            additional_fee: $additionalFee,
            advance_applied: 0, // dihitung otomatis oleh createDraft dari SalesAdvance
            notes: $mitra
                ? ($this->fakturMitraNol
                    ? 'Tanpa tagihan (tanggungan Noud) ' . $mitra->nama_toko . ' — pesanan ' . $so->customer_po_number
                    : 'Faktur dropship ' . $mitra->nama_toko . ' — pesanan ' . $so->customer_po_number)
                : 'Invoice otomatis Jubelio ' . $so->customer_po_number,
            items: $items,
            marketplace_fee: $marketplaceFee,
        );

        $invoice = $this->invoiceService->createDraft($dto);

        // Tandai KONVENSI BARU sebelum posting: grand_total kotor & fee menyusul saat
        // settlement. InvoicePostingService membaca penanda ini untuk melewatkan pemanggilan
        // marketplace engine, dan rekonsiliasi membacanya untuk menghitung nilai jual.
        // Faktur mitra bukan faktur marketplace: piutang biasa ke partner, tanpa settlement.
        if (!$mitra) {
            $invoice->forceFill(['fee_at_settlement' => true])->save();
        }

        app(\App\Services\InvoicePostingService::class)->post($invoice);

        // Retur draft yang lahir saat SO belum berfaktur ikut pindah ke faktur ini — kalau
        // tertinggal di SO, saat diposting ia membalik Uang Muka yang baru saja dipakai faktur.
        $invoice = $invoice->fresh();
        $this->returnService->pindahkanDraftSOKeFaktur($so->id, $invoice);

        return $invoice;
    }

    /**
     * Ambil jatah baris SO dari kumpulan stok keluar SO (per produk) dan kurangi kumpulannya,
     * supaya baris berikutnya dengan produk yang sama hanya mendapat sisanya. Hasil tak pernah
     * melebihi qty baris SO — faktur tak boleh lebih dari yang dipesan.
     *
     * Bundle: jatahnya = komponen yang paling sedikit tersedia dibagi takarannya per bundle —
     * bundle baru dianggap terkirim kalau semua komponennya ikut. Komponen yang sama sekali tak
     * muncul di SJ SO ini diabaikan (resep bundle diubah setelah SJ dibuat); bila tak satu pun
     * muncul, bundle dianggap terkirim penuh daripada fakturnya tak pernah terbit.
     *
     * @param array<int,float> $stokKeluar product_id => qty keluar yang belum dibagikan
     */
    private function ambilDariStokKeluar(SalesOrderItem $soItem, array &$stokKeluar): float
    {
        $qty = (float) $soItem->qty;

        if ($soItem->product?->sale_type !== 'bundle') {
            $ambil = min($qty, max(0.0, $stokKeluar[$soItem->product_id] ?? 0.0));
            if ($ambil > 0) {
                $stokKeluar[$soItem->product_id] -= $ambil;
            }
            return $ambil;
        }

        $komponen = \App\Core\Inventory\BundleComponent::where('bundle_product_id', $soItem->product_id)
            ->pluck('qty', 'component_product_id');
        if ($komponen->isEmpty()) {
            $komponen = \App\Core\Inventory\ProductBundle::where('bundle_product_id', $soItem->product_id)
                ->pluck('qty_required', 'component_product_id');
        }
        $komponen = $komponen->filter(fn ($t, $pid) => (float) $t > 0 && isset($stokKeluar[$pid]));

        if ($komponen->isEmpty()) {
            return $qty;
        }

        $unit = $qty;
        foreach ($komponen as $pid => $takaran) {
            $unit = min($unit, floor(round(max(0.0, $stokKeluar[$pid]) / (float) $takaran, 4)));
        }
        foreach ($komponen as $pid => $takaran) {
            $stokKeluar[$pid] -= $unit * (float) $takaran;
        }

        return $unit;
    }

    /**
     * Lepas Saldo Ditahan ke Wallet & bebankan biaya admin — untuk faktur GAYA BARU.
     *
     * Faktur gaya baru terbit saat PENGIRIMAN mengikuti Sales Order persis: nilainya kotor dan
     * biaya adminnya belum dibebankan, karena saat itu marketplace belum memotong apa pun.
     * Begitu pesanan dinyatakan SELESAI, barulah potongannya diketahui dan settlement dijalankan:
     *
     *     Dr Wallet (sisa hold − fee) + Dr Beban Admin (fee) / Cr Saldo Ditahan (sisa hold)
     *
     * Fee di sini masih TAKSIRAN dari data Jubelio; selisihnya terhadap potongan sebenarnya
     * dikoreksi saat rekonsiliasi settlement lewat `feeDiff`.
     *
     * Faktur gaya LAMA dilewati: fee-nya sudah dibebankan di jurnal faktur dan settlement-nya
     * sudah jalan saat faktur diposting.
     */
    private function ensureSettlement(array $detail, JubelioOrderLink $link): void
    {
        $invoice = \App\Models\SalesInvoice::where('sales_order_id', $link->sales_order_id)
            ->where('status', '!=', 'void')
            ->latest('id')->first();

        if (!$invoice || !$invoice->fee_at_settlement || $invoice->marketplace_processed) {
            return;
        }

        // Masih ada draft retur → status "selesai" Jubelio belum bisa dipercaya (pesanan bisa
        // berbalik jadi "returned"). Penyelesaiannya diserahkan ke retur itu: diposting
        // (blok Penyelesaian) atau dinyatakan Retur Tidak Jadi (cairkanDenganTaksiran).
        $returTerbuka = SalesReturn::where('status', 'draft')
            ->where(fn ($q) => $q->where('invoice_id', $invoice->id)->orWhere('sales_order_id', $link->sales_order_id))
            ->exists();
        if ($returTerbuka) {
            return;
        }

        $so = SalesOrder::find($link->sales_order_id);
        if (!$so) {
            return;
        }

        // Rincian potongan dari Jubelio (escrow Shopee: admin, affiliate, pajak, saldo masuk)
        // dipakai apa adanya: biaya non-pajak ke Beban Admin, pajak ke akun pajak.
        $rincian = $this->rincianBiaya($detail, $so, true);
        if ($rincian) {
            app(\App\Modules\Sales\Services\MarketplaceEngineService::class)->handle($invoice,
                \App\Modules\Sales\Services\MarketplaceFeeBreakdownService::potonganNonPajak($rincian), null, $rincian['pajak']);
            $fee = $rincian['admin'] + $rincian['affiliate'] + $rincian['lain'] + $rincian['pajak'];
        } else {
            $subtotal   = (float) $so->subtotal;
            $shipping   = (float) ($detail['shipping_cost'] ?? $so->shipping_cost ?? 0);
            $grandTotal = (float) ($detail['grand_total'] ?? ($subtotal + $shipping));
            $fee        = $this->resolveMarketplaceFee($subtotal, $shipping, $grandTotal, (int) $so->customer_id)['fee'];

            // Potongan yang DILAPORKAN Jubelio (kotor − grand_total) adalah total potongan
            // marketplace, pajak termasuk di dalamnya → pajaknya dipisah dari situ. Taksiran dari
            // config (% admin) hanya biaya admin → pajaknya ditambahkan di atasnya.
            $dariJubelio = round($subtotal + $shipping - $grandTotal, 2) > 0;

            app(\App\Modules\Sales\Services\MarketplaceEngineService::class)->handle($invoice, $fee, null, null, $dariJubelio);
        }

        JubelioSyncLog::record(JubelioSyncLog::TYPE_ORDER, JubelioSyncLog::OK, 'Pesanan ' . ($link->jubelio_salesorder_no ?: $link->jubelio_salesorder_id), [
            'reference'             => $link->jubelio_salesorder_no,
            'jubelio_salesorder_id' => $link->jubelio_salesorder_id,
            'message'               => 'Pesanan selesai → saldo ditahan dilepas ke wallet, potongan marketplace ' . number_format((float) $invoice->fresh()->marketplace_fee, 0, ',', '.') . ' dibebankan (admin + pajak).',
            'meta'                  => ['invoice_id' => $invoice->id, 'fee' => $fee],
        ]);
    }

    // ───────────────────────────── Rincian potongan ─────────────────────────────

    /** Rincian potongan marketplace dari detail Jubelio, atau null bila Jubelio tak membawanya. */
    private function rincianBiaya(array $detail, SalesOrder $so, bool $selesai): ?array
    {
        $cfg = MarketplaceConfig::where('customer_id', $so->customer_id)->where('is_active', true)->first();
        $svc = app(\App\Modules\Sales\Services\MarketplaceFeeBreakdownService::class);

        return $svc->dariJubelio($detail, (float) $so->grand_total, $selesai, $cfg, $svc->tanggalPesanan($so));
    }

    /** Simpan rincian potongan untuk kartu di SO. Gagal di sini tak boleh menggagalkan sync. */
    private function simpanRincianBiaya(array $detail, JubelioOrderLink $link): void
    {
        if (!$link->sales_order_id) {
            return;
        }
        try {
            $so = SalesOrder::find($link->sales_order_id);
            $rincian = $so ? $this->rincianBiaya($detail, $so, $this->isCompleted($detail)) : null;
            if ($rincian) {
                app(\App\Modules\Sales\Services\MarketplaceFeeBreakdownService::class)->simpan($so, $rincian);
            }
        } catch (\Throwable $e) {
            Log::warning('Jubelio rincian biaya gagal disimpan', ['link' => $link->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Ambil ulang rincian potongan satu pesanan dari Jubelio (tombol di SO). Hanya membaca
     * Jubelio dan memperbarui rincian — status pesanan & jurnal tidak disentuh.
     */
    public function ambilRincianBiaya(JubelioOrderLink $link): bool
    {
        $resp = $this->client->getOrder((int) $link->jubelio_salesorder_id);
        if (!$resp['success']) {
            return false;
        }
        $this->simpanRincianBiaya($resp['data'], $link);

        return true;
    }

    /**
     * Pesanan yang sudah selesai (≤30 hari) tapi rinciannya belum final — escrow TikTok baru
     * muncul ±7–10 hari setelah selesai; Shopee kadang sesaat setelah status selesai tersinkron.
     * Pesanan selesai tak lagi ikut rekonsiliasi pesanan aktif, jadi disapu terpisah di sini.
     *
     * @return array{checked:int}
     */
    public function segarkanRincianBiaya(int $batas = 30): array
    {
        $stats = ['checked' => 0];
        if (!$this->client->isReady()) {
            return $stats;
        }

        $links = JubelioOrderLink::whereNotNull('sales_order_id')
            ->where('last_status', 'completed')
            // Shopee: escrow ada begitu selesai. TikTok: baru terisi ±7–10 hari setelah selesai
            // → sapuan 30 hari, tiap pesanan paling sering 6 jam sekali.
            ->where('mp_completed_at', '>=', now()->subDays(30))
            ->where('updated_at', '<', now()->subHours(6))
            ->whereNotExists(fn ($q) => $q->from('marketplace_order_fees as f')
                ->whereColumn('f.sales_order_id', 'jubelio_order_links.sales_order_id')->where('f.final', true))
            ->orderBy('updated_at')->limit($batas)->get();

        foreach ($links as $link) {
            $this->ambilRincianBiaya($link);
            $link->touch();
            $stats['checked']++;
        }

        return $stats;
    }

    // ───────────────────────────── Retur draft ─────────────────────────────

    /**
     * Dokumen induk retur: FAKTUR bila ada — dan sejak faktur terbit saat pengiriman,
     * pesanan yang barangnya sudah keluar pasti punya faktur.
     *
     * Penting untuk jurnalnya: retur atas FAKTUR membalik Penjualan & memindahkan HPP yang
     * memang sudah dibukukan faktur. Retur atas SO membalik Uang Muka dan mengkredit HPP
     * yang belum tentu pernah ada — itulah yang dulu membuat HPP jadi minus. Jalur SO tetap
     * dipertahankan sebagai cadangan (pesanan lama / non-marketplace).
     *
     * @return array{0: \App\Models\SalesInvoice|SalesOrder, 1: \App\Models\SalesInvoice|null}
     */
    private function dokumenIndukRetur(SalesOrder $so): array
    {
        $invoice = \App\Models\SalesInvoice::with('items')
            ->where('sales_order_id', $so->id)
            ->whereNotIn('status', ['void', 'cancelled'])
            ->latest('id')
            ->first();

        return [$invoice ?: $so, $invoice];
    }

    /** @return bool true bila draft retur benar-benar dibuat. */
    private function createReturnDraft(JubelioOrderLink $link, array $rows): bool
    {
        $so = SalesOrder::with('items')->find($link->sales_order_id);
        if (!$so) {
            return false;
        }

        [$doc, $invoice] = $this->dokumenIndukRetur($so);

        // Map tiap baris retur Jubelio (item_id, qty) ke baris dokumen ERP.
        $items = [];
        foreach ($rows as $row) {
            $itemId = (int) ($row['item_id'] ?? 0);
            $qty    = (float) ($row['qty'] ?? $row['qty_in_base'] ?? 0);
            if ($itemId <= 0 || $qty <= 0) {
                continue;
            }
            $product = $this->resolveProduct($itemId);
            if (!$product) {
                continue;
            }
            $docItem = $doc->items->firstWhere('product_id', $product->id);
            if (!$docItem) {
                continue;
            }
            $items[] = [
                'invoice_item_id' => $docItem->id, // getDoc() mencari by id baris dokumen induk
                'qty'             => min($qty, (float) $docItem->qty),
                'condition'       => 'good', // default; dikoreksi manual saat cek barang
            ];
        }

        if (empty($items)) {
            return false;
        }

        $dto = new SalesReturnDTO(
            customer_id: $so->customer_id,
            items: $items,
            date: now()->toDateString(),
            invoice_id: $invoice?->id,
            sales_order_id: $invoice ? null : $so->id,
        );

        $this->returnService->saveDraft($dto); // DRAFT — tidak di-post
        // Flag return_created di-set oleh pemanggil (klaim atomik) — lihat syncReturns.
        return true;
    }

    /**
     * Jalur CADANGAN: buat draft retur untuk pesanan yang status Jubelio-nya sudah
     * 'returned' tapi barisnya tak pernah muncul di daftar retur WMS.
     *
     * Dua sumber menandai retur, dan keduanya tidak beririsan penuh:
     *   - status pesanan (internal/channel/wms = RETURNED) → melempar pesanan ke tab Retur
     *   - daftar /sales/returns/items/unprocessed/wms      → satu-satunya pembuat draft dulu
     * Barang yang belum sampai gudang, atau retur yang sudah di-accept/reject di Jubelio,
     * tidak ada di daftar kedua. Akibatnya puluhan pesanan menggantung permanen di tab
     * Retur dengan cap "BELUM ADA DOKUMEN", dan berapa kali pun "Tarik Retur" diklik
     * tak ada yang terbentuk (28 pesanan per 27 Sep 2026).
     *
     * Draft dibuat sepenuh isi dokumen induk — qty penuh, kondisi 'good' — persis seperti
     * jalur WMS. Yang menentukan nasib barang tetap manusia saat cek barang; draft ini
     * cuma memastikan ADA yang bisa dibuka & dikoreksi.
     *
     * @return array{created:int, skipped:int}
     */
    private function syncReturnsDariStatus(): array
    {
        $stats = $this->bukaUlangReturBatalSetelahKirim();

        $links = JubelioOrderLink::query()
            ->whereNotNull('sales_order_id')
            ->where('last_status', 'returned')
            ->where('return_created', false)
            ->get();

        foreach ($links as $link) {
            // Dokumen bisa sudah dibuat manual oleh CS dari modul Retur — retur atas
            // faktur menyimpan invoice_id dengan sales_order_id NULL, jadi keduanya dicek.
            if ($this->sudahAdaRetur((int) $link->sales_order_id)) {
                $stats['skipped']++;
                continue;
            }

            /*
             * WAJIB berfaktur. Tanpa faktur, dokumen induknya jatuh ke SO — dan retur atas
             * SO membalik Uang Muka serta mengkredit HPP yang belum tentu pernah dibukukan
             * (itu yang dulu membuat HPP minus). Pesanan begini sisa era "faktur baru terbit
             * saat pesanan selesai": yang berakhir retur tak pernah sampai selesai, jadi tak
             * pernah difakturkan. Obatnya `marketplace:faktur-susulan`, BUKAN retur yang
             * dipaksakan lewat jalur jurnal yang salah.
             */
            if ($this->soMilikMitra((int) $link->sales_order_id)) {
                $stats['skipped']++;
                continue; // pesanan mitra: keputusan admin di Mitra Dropship
            }
            if (!\App\Models\SalesInvoice::where('sales_order_id', $link->sales_order_id)
                    ->whereNotIn('status', ['void', 'cancelled'])->exists()) {
                $stats['skipped']++;
                continue;
            }

            // Klaim atomik, sama seperti jalur WMS, agar cron & webhook tak dobel.
            $claimed = JubelioOrderLink::where('id', $link->id)
                ->where('return_created', false)
                ->update(['return_created' => true]);
            if (!$claimed) {
                $stats['skipped']++;
                continue;
            }

            try {
                $created = $this->createReturnDraftPenuh($link);
                if ($created) {
                    $stats['created']++;
                    JubelioSyncLog::record(JubelioSyncLog::TYPE_ORDER, JubelioSyncLog::OK, 'Retur pesanan ' . ($link->jubelio_salesorder_no ?: $link->jubelio_salesorder_id), [
                        'reference'             => $link->jubelio_salesorder_no,
                        'jubelio_salesorder_id' => $link->jubelio_salesorder_id,
                        'message'               => 'Draft Retur Penjualan dibuat dari status pesanan (tak ada di daftar retur WMS) — qty penuh, perlu dikoreksi saat cek barang.',
                    ]);
                } else {
                    JubelioOrderLink::where('id', $link->id)->update(['return_created' => false]);
                    $stats['skipped']++;
                }
            } catch (\Throwable $e) {
                JubelioOrderLink::where('id', $link->id)->update(['return_created' => false]);
                $stats['skipped']++;
                Log::error('Jubelio createReturnDraftPenuh error', ['sales_order_id' => $link->sales_order_id, 'error' => $e->getMessage()]);
            }
        }

        return $stats;
    }

    /**
     * Coba ulang kasus "batal setelah diserahkan ke kurir" yang dulu gagal dibuatkan retur.
     *
     * Jalur utamanya (openReturnCaseInsteadOfVoid) hanya berjalan sekali, saat status
     * batal pertama kali ditarik. Yang gagal di situ — mis. item tak terpetakan — tidak
     * pernah dicoba lagi, karena pesanan yang sudah batal tidak ditarik ulang. Sapuan ini
     * ikut cron & tombol "Tarik Retur" supaya tak ada kasus yang tertinggal.
     *
     * @return array{created:int, skipped:int}
     */
    private function bukaUlangReturBatalSetelahKirim(): array
    {
        $stats = ['created' => 0, 'skipped' => 0];

        $links = JubelioOrderLink::query()
            ->whereNotNull('sales_order_id')
            ->where('last_status', 'canceled')
            ->where('return_created', false)
            // Garis retur = sudah diserahkan ke kurir (lihat cancelOrderFromJubelio).
            ->whereNotNull('shipped_at')
            ->whereHas('salesOrder', fn ($s) => $s->whereNotIn('status', ['void', 'cancelled']))
            ->get();

        foreach ($links as $link) {
            if ($this->sudahAdaRetur((int) $link->sales_order_id)) {
                $stats['skipped']++;
                continue;
            }

            $this->openReturnCaseInsteadOfVoid(
                SalesOrder::find($link->sales_order_id),
                $link,
                $link->jubelio_salesorder_no ?: (string) $link->jubelio_salesorder_id,
            );

            $link->refresh()->return_created ? $stats['created']++ : $stats['skipped']++;
        }

        return $stats;
    }

    /** Sudah ada dokumen retur untuk SO ini — lewat SO langsung maupun lewat fakturnya. */
    private function sudahAdaRetur(int $salesOrderId): bool
    {
        return SalesReturn::where('sales_order_id', $salesOrderId)->exists()
            || SalesReturn::whereIn('invoice_id', \App\Models\SalesInvoice::where('sales_order_id', $salesOrderId)->pluck('id'))->exists();
    }

    /** Draft retur sepenuh isi dokumen induk (qty penuh). @return bool true bila dibuat. */
    private function createReturnDraftPenuh(JubelioOrderLink $link): bool
    {
        $so = SalesOrder::with('items')->find($link->sales_order_id);
        if (!$so) {
            return false;
        }

        [$doc, $invoice] = $this->dokumenIndukRetur($so);

        $items = [];
        foreach ($doc->items as $docItem) {
            $qty = (float) $docItem->qty;
            if (!$docItem->product_id || $qty <= 0) {
                continue; // baris non-produk (ongkir/biaya) tak diretur
            }
            $items[] = [
                'invoice_item_id' => $docItem->id, // getDoc() mencari by id baris dokumen induk
                'qty'             => $qty,
                'condition'       => 'good', // default; dikoreksi manual saat cek barang
            ];
        }

        if (empty($items)) {
            return false;
        }

        $dto = new SalesReturnDTO(
            customer_id: $so->customer_id,
            items: $items,
            date: now()->toDateString(),
            invoice_id: $invoice?->id,
            sales_order_id: $invoice ? null : $so->id,
        );

        $this->returnService->saveDraft($dto); // DRAFT — tidak di-post
        return true;
    }

    // ───────────────────────────── Helpers ─────────────────────────────

    /**
     * Resolusi item pesanan → produk ERP. Return null bila ADA item tak dikenal
     * (supaya SO tidak dibuat sebagian); array kosong bila semua item non-fisik.
     * @return array<int,array{product:Product,qty:float,unit_price:float,line_total:float,description:string}>|null
     */
    private function resolveItems(array $jubelioItems): ?array
    {
        $out = [];
        foreach ($jubelioItems as $it) {
            $itemId = (int) ($it['item_id'] ?? 0);
            // Jubelio kadang mengirim qty=0 (string "0.0000", BUKAN null) padahal qty_in_base
            // berisi jumlah sebenarnya (mis. order TikTok TT-...927646: qty 0, qty_in_base 1).
            // `??` tak menolong krn qty hadir & bernilai 0 → pakai qty_in_base sbg fallback bila
            // qty<=0, agar order tak terbuang sbg "tanpa item yang dapat diproses".
            $qty    = (float) ($it['qty'] ?? 0);
            if ($qty <= 0) {
                $qty = (float) ($it['qty_in_base'] ?? 0);
            }
            if ($itemId <= 0 || $qty <= 0) {
                continue;
            }
            // Baris pesanan Jubelio sudah membawa item_code (SKU varian) langsung.
            $skuHint = $it['item_code'] ?? $it['sku'] ?? null;
            $product = $this->resolveProduct($itemId, $skuHint);
            if (!$product) {
                return null; // ada item tak dikenal → batalkan
            }
            $amount = (float) ($it['amount'] ?? ((float) ($it['price'] ?? 0) * $qty));
            $netUnit = $qty > 0 ? round($amount / $qty, 2) : 0.0;
            // Nama line item: deskripsi marketplace lebih diutamakan (sering custom).
            $desc = trim((string) ($it['description'] ?? '')) ?: $product->name;

            $out[] = [
                'product'     => $product,
                'qty'         => $qty,
                'unit_price'  => $netUnit,
                'line_total'  => round($netUnit * $qty, 2),
                'description' => $desc,
            ];
        }
        return $out;
    }

    /** item_id Jubelio → Product ERP (cache di products.jubelio_item_id; fallback via SKU). */
    private function resolveProduct(int $itemId, ?string $skuHint = null): ?Product
    {
        $product = Product::where('jubelio_item_id', $itemId)->first();
        if ($product) {
            return $product;
        }

        // 1) SKU dari baris pesanan (Jubelio sudah mengirim item_code di item order).
        $sku = trim((string) ($skuHint ?? '')) ?: null;

        // 2) Fallback: ambil item-group; SKU varian ada di product_skus[], BUKAN di top-level.
        if (!$sku) {
            $resp = $this->client->getItem($itemId);
            if (!$resp['success']) {
                return null;
            }
            $sku = $this->extractSku($resp['data'], $itemId);
        }
        if (!$sku) {
            return null;
        }
        $product = Product::where('sku', $sku)->first();
        if ($product) {
            $product->forceFill(['jubelio_item_id' => $itemId])->save();
        }
        return $product;
    }

    /** SKU varian dari respons item-group Jubelio: utamakan baris product_skus[] yang item_id-nya cocok. */
    private function extractSku(array $data, int $itemId): ?string
    {
        if (!empty($data['product_skus']) && is_array($data['product_skus'])) {
            foreach ($data['product_skus'] as $row) {
                if ((int) ($row['item_id'] ?? 0) === $itemId) {
                    return $row['item_code'] ?? null;
                }
            }
            return $data['product_skus'][0]['item_code'] ?? null;
        }
        return $data['item_code'] ?? $data['sku'] ?? null;
    }

    private function rows($data): array
    {
        if (!is_array($data)) {
            return [];
        }
        if (isset($data['data']) && is_array($data['data'])) {
            return $data['data'];
        }
        // beberapa endpoint membungkus di 'list' / 'items'
        foreach (['list', 'items', 'orders'] as $k) {
            if (isset($data[$k]) && is_array($data[$k])) {
                return $data[$k];
            }
        }
        return array_is_list($data) ? $data : [];
    }

    /**
     * Tentukan potongan/biaya marketplace dari selisih nilai pesanan vs grand_total Jubelio.
     *
     *  diff = (subtotal + ongkir) − grand_total
     *   • diff > 0 → Jubelio MELAPORKAN potongan (biaya admin/layanan) → marketplace_fee.
     *   • diff < 0 → ada biaya tambahan dibebankan ke order → additional_fee/expense.
     *   • diff = 0 → Jubelio TIDAK melaporkan potongan (mis. TikTok Tokopedia). Pakai
     *               ESTIMASI dari setting integrasi (MarketplaceConfig: admin_fee_percent +
     *               admin_fee_fixed) sbg marketplace_fee, lalu turunkan grand_total agar
     *               nilai faktur = nilai bersih. Selisih estimasi vs aktual direkonsiliasi
     *               nanti saat settlement (akun fee_diff).
     *
     * CATATAN: `grand_total` yang dikembalikan (= nilai BERSIH) hanya dipakai FAKTUR.
     * Sales Order sengaja memakai nilai KOTOR (subtotal + ongkir + expense) supaya DP kotor
     * dan retur menutup rapi — lihat komentar panjang di titik pembuatan SO.
     *
     * @return array{fee: float, expense: float, grand_total: float}
     */
    private function resolveMarketplaceFee(float $subtotal, float $shipping, float $grandTotal, int $customerId): array
    {
        $diff    = round($subtotal + $shipping - $grandTotal, 2);
        $fee     = $diff > 0 ? $diff : 0.0;
        $expense = $diff < 0 ? -$diff : 0.0;

        if ($fee <= 0 && $expense <= 0) {
            $config = MarketplaceConfig::where('customer_id', $customerId)->where('is_active', true)->first();
            if ($config) {
                // Bulatkan estimasi ke rupiah penuh: grand_total disimpan sebagai bilangan
                // bulat (createDraft membulatkan), jadi fee dgn pecahan sen (mis. 5555.41)
                // membuat jurnal invoice tak balance sebesar pecahannya. Rupiah tak bersen.
                $est = round(($subtotal + $shipping) * (float) ($config->admin_fee_percent ?? 0) / 100
                           + (float) ($config->admin_fee_fixed ?? 0), 0);
                if ($est > 0) {
                    $fee        = $est;
                    $grandTotal = round($subtotal + $shipping - $est, 0);
                }
            }
        }

        return ['fee' => $fee, 'expense' => $expense, 'grand_total' => $grandTotal];
    }

    private function storeName(array $detail): ?string
    {
        $s = $detail['store_name'] ?? $detail['store'] ?? $detail['source_name'] ?? null;
        return $s ? trim((string) $s) : null;
    }

    /**
     * Nama kurir/layanan kirim dari pesanan Jubelio (mis. "J&T REG", "Grab Instant").
     * Cek beberapa kemungkinan key di level pesanan, lalu fallback ke baris item
     * (beberapa respons WMS menaruh shipper per-item).
     */
    private function extractShipper(array $detail): ?string
    {
        foreach (['shipper', 'courier', 'courier_name', 'shipping_provider', 'shipping_provider_type'] as $k) {
            $v = trim((string) ($detail[$k] ?? ''));
            if ($v !== '') {
                return $v;
            }
        }
        foreach ((array) ($detail['items'] ?? $detail['order_items'] ?? []) as $it) {
            $v = trim((string) ($it['shipper'] ?? ''));
            if ($v !== '') {
                return $v;
            }
        }
        return null;
    }

    /**
     * Apakah pesanan memakai instant courier: flag eksplisit Jubelio
     * (is_instant_courier, bisa berupa bool / "true" / 1) ATAU nama kurirnya
     * (gosend/grab/instant/sameday).
     *
     * Flag `false` TIDAK dipercaya. Jubelio mengirim false untuk SEMUA pesanan
     * Shopee — termasuk "SPX Instant" dan "Instant Prioritas" — jadi selama flag
     * itu diutamakan, tak satu pun pesanan marketplace pernah tertandai instant
     * (14 Okt 2026: 0 dari ±430). Akibatnya pesanan berbatas kirim 1 jam
     * mengendap tanpa notifikasi packing & tanpa penanda di Pemrosesan Pesanan.
     */
    private function isInstantCourier(array $detail, ?string $shipper = null): bool
    {
        $flag = $detail['is_instant_courier'] ?? null;
        if ($flag === null) {
            foreach ((array) ($detail['items'] ?? $detail['order_items'] ?? []) as $it) {
                if (array_key_exists('is_instant_courier', $it)) {
                    $flag = $it['is_instant_courier'];
                    break;
                }
            }
        }
        if ($flag !== null && filter_var($flag, FILTER_VALIDATE_BOOLEAN)) {
            return true;
        }

        $name = strtolower(trim((string) ($shipper ?? $this->extractShipper($detail) ?? '')));
        if ($name === '') {
            return false;
        }
        foreach (['instant', 'gosend', 'gojek', 'grab', 'sameday', 'same day'] as $kw) {
            if (str_contains($name, $kw)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Pesanan dibatalkan di Jubelio. Penting: pembatalan dari sisi MARKETPLACE/channel
     * (mis. SPX/Shopee batal otomatis) TIDAK menyalakan flag `is_canceled` — yang terisi
     * justru channel_status/wms_status/internal_status = "CANCELED" + internal_cancel_date.
     * Flag `is_canceled` hanya menyala saat dokumen di-void manual di Jubelio. Cek semua.
     */
    private function isCanceled(array $d): bool
    {
        if (!empty($d['is_canceled']) || !empty($d['internal_cancel_date'])) {
            return true;
        }
        foreach (['channel_status', 'wms_status', 'internal_status'] as $k) {
            $v = strtoupper(trim((string) ($d[$k] ?? '')));
            if ($v === 'CANCELED' || $v === 'CANCELLED') {
                return true;
            }
        }
        return false;
    }

    /** Alasan pembatalan dari berbagai field Jubelio (channel vs internal). */
    private function cancelReason(array $d): ?string
    {
        foreach (['cancel_reason_detail', 'cancel_reason', 'mp_cancel_reason'] as $k) {
            $v = trim((string) ($d[$k] ?? ''));
            if ($v !== '') {
                return $v;
            }
        }
        return null;
    }

    private function isPaid(array $d): bool
    {
        return !empty($d['is_paid']) || !empty($d['payment_date']);
    }

    /**
     * Resi/AWB sudah TERBIT di Jubelio (pesanan dipick/dipack — status "PROCESSED"/"Ready To
     * Ship"). Ini BUKAN tanda sudah dikirim: Jubelio membuat nomor resi (tn_created_date) saat
     * diproses, jauh sebelum diserahkan ke kurir. Dipakai untuk membuat Surat Jalan & menandai
     * "Telah Diproses".
     */
    private function hasResi(array $d): bool
    {
        return !empty($d['tn_created_date']) || !empty($d['tracking_number']) || !empty($d['tracking_no']);
    }

    /**
     * Pesanan BENAR-BENAR sudah diserahkan ke jasa kirim / dalam pengiriman. Patokan andal =
     * status Jubelio: internal_status SHIPPED/DELIVERED atau channel_status SHIPPED/IN_TRANSIT/
     * DELIVERED. CATATAN: `is_shipped` sering NULL & resi (tracking_no) terbit terlalu dini saat
     * diproses, jadi keduanya TIDAK dipakai sebagai pemicu utama (hanya shipped_date sbg cadangan).
     */
    private function isShipped(array $d): bool
    {
        $in = strtoupper(trim((string) ($d['internal_status'] ?? '')));
        if (in_array($in, ['SHIPPED', 'DELIVERED'], true)) {
            return true;
        }
        $ch = strtoupper(trim((string) ($d['channel_status'] ?? '')));
        if (in_array($ch, ['SHIPPED', 'IN_TRANSIT', 'IN TRANSIT', 'DELIVERED'], true)) {
            return true;
        }
        return !empty($d['shipped_date']) || filter_var($d['is_shipped'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    private function isCompleted(array $d): bool
    {
        return !empty($d['marked_as_complete']) || !empty($d['received_date'])
            || strtoupper((string) ($d['wms_status'] ?? '')) === 'COMPLETED';
    }

    /**
     * KAPAN pesanan itu selesai menurut marketplace.
     *
     * `received_date` = tanggal pesanan diterima pembeli menurut channel; itulah
     * yang dicari. Kalau detailnya tak menyebutkannya (pesanan yang ditandai
     * selesai manual, atau channel yang tidak mengirim tanggalnya), pemanggil
     * memakai `now()` — saat kita PERTAMA KALI melihatnya selesai. Meleset
     * paling jauh sebesar jeda cron, dan itu jauh lebih dekat daripada tanggal
     * faktur yang untuk marketplace terbit di muka.
     *
     * Jubelio mengirim waktu UTC (akhiran "Z"), jadi dikonversi ke zona app
     * dulu — tanpa itu pesanan yang selesai 17:00–23:59 WIB tercatat mundur
     * satu hari, dan di grafik harian satu hari itu terlihat.
     */
    private function tanggalSelesaiMarketplace(array $d): ?\Carbon\Carbon
    {
        $raw = $d['received_date'] ?? $d['completed_date'] ?? $d['complete_date'] ?? null;

        if (empty($raw)) {
            return null;
        }

        try {
            return \Carbon\Carbon::parse($raw)->timezone(config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Pesanan DIRETUR pembeli (RETURNED/TO_RETURN). Tanpa cek ini, order retur yang masih
     * punya resi jatuh ke 'processed' → nyangkut di "Telah Diproses". Diprioritaskan di atas
     * completed/shipped agar retur (termasuk yang terjadi setelah barang diterima) muncul di
     * tab "Retur", bukan tersembunyi di bucket lain.
     */
    private function isReturned(array $d): bool
    {
        $in = strtoupper(trim((string) ($d['internal_status'] ?? '')));
        if ($in === 'RETURNED') {
            return true;
        }
        $ch = strtoupper(trim((string) ($d['channel_status'] ?? '')));
        if (in_array($ch, ['TO_RETURN', 'TO RETURN', 'RETURNED'], true)) {
            return true;
        }
        return strtoupper(trim((string) ($d['wms_status'] ?? ''))) === 'RETURNED';
    }

    private function statusLabel(array $d): string
    {
        if ($this->isReturned($d))  return 'returned';  // diretur pembeli → tab "Retur"
        if ($this->isCompleted($d)) return 'completed';
        if ($this->isShipped($d))   return 'shipped';   // benar-benar diserahkan ke kurir
        if ($this->hasResi($d))     return 'processed';  // resi terbit, belum diserahkan → Telah Diproses
        if ($this->isPaid($d))      return 'paid';
        return 'pending';
    }

    private function orderDate(array $d): string
    {
        $raw = $d['transaction_date'] ?? $d['created_date'] ?? null;
        try {
            // Jubelio mengirim waktu dalam UTC (akhiran "Z"). Konversi ke zona app (WIB)
            // dulu sebelum ambil tanggal — tanpa ini, order yg masuk 17:00–23:59 WIB
            // (= hari sebelumnya dalam UTC) tercatat mundur 1 hari.
            return $raw
                ? \Carbon\Carbon::parse($raw)->timezone(config('app.timezone'))->toDateString()
                : now()->toDateString();
        } catch (\Throwable) {
            return now()->toDateString();
        }
    }

    /**
     * Batas kirim (ship-by) marketplace dari `due_date` order Jubelio. Jubelio mengirim UTC
     * (akhiran "Z") → konversi ke zona app (WIB). null bila tak ada.
     */
    private function dueDate(array $d): ?\Carbon\Carbon
    {
        $raw = $d['due_date'] ?? null;
        if (empty($raw)) {
            return null;
        }
        try {
            return \Carbon\Carbon::parse($raw)->timezone(config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }
    }

    private function fail(JubelioOrderLink $link, string $msg): void
    {
        $link->last_error = $msg;
        $link->save();
        JubelioSyncLog::record(JubelioSyncLog::TYPE_ORDER, JubelioSyncLog::FAIL, 'Pesanan ' . ($link->jubelio_salesorder_no ?: $link->jubelio_salesorder_id), [
            'reference'             => $link->jubelio_salesorder_no,
            'jubelio_salesorder_id' => $link->jubelio_salesorder_id,
            'message'               => $msg,
        ]);
        Log::warning('Jubelio order belum dapat diproses', ['id' => $link->jubelio_salesorder_id, 'reason' => $msg]);
    }
}
