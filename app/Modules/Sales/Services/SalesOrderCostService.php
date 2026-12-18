<?php

namespace App\Modules\Sales\Services;

use App\Core\Accounting\Account;
use App\Core\Journal\Journal;
use App\Core\Journal\JournalLine;
use App\Core\Period\AccountingPeriod;
use App\Enums\AccountCodeEnum;
use App\Models\SalesInvoice;
use App\Modules\Finance\Models\CashDisbursement;
use App\Modules\Finance\Models\CashDisbursementLine;
use App\Modules\Production\Models\ProductionFinalization;
use App\Modules\Production\Models\ProductionOrder;
use App\Modules\Sales\Models\SalesOrder;
use Carbon\Carbon;
use DomainException;
use Illuminate\Support\Collection;

/**
 * Biaya Pesanan — pengeluaran yang melekat pada SATU pesanan (tukang pasang dari luar,
 * jasa antar, sewa alat) dan harus ikut jadi HPP pesanan itu.
 *
 * Sumbernya baris Pengeluaran Umum yang diberi `sales_order_id`. Siklusnya:
 *
 *   1. Pengeluaran di-post   → Dr 1204 Biaya Pesanan Ditangguhkan / Cr Kas.
 *                               Belum jadi beban: pendapatannya belum diakui, dan tukang
 *                               sering dibayar di bulan yang berbeda dari fakturnya.
 *   2. Faktur SO di-post     → Dr akun beban baris (bawaan 5008 HPP Jasa) / Cr 1204,
 *                               bertanggal faktur — biaya & pendapatan jatuh di bulan sama.
 *      Dibayar SETELAH faktur → dipindah saat itu juga, bertanggal pengeluaran.
 *   3. Faktur di-void        → pemindahan dibatalkan; biaya kembali menunggu faktur
 *                               (atau langsung pindah ke faktur posted lain milik SO itu).
 *   4. Pengeluaran di-void   → jurnal kas & pemindahannya sama-sama batal.
 *
 * Jalur OP (manual): belanja bahan custom yang dibeli sebelum OP dibuat dimasukkan ke OP
 * milik pesanannya — Dr 1140 WIP / Cr 1204 — sehingga ikut HPP hasil produksi dan TIDAK
 * diakui lagi saat faktur. OP dibatalkan / baris dikeluarkan → kembali ke 1204 (atau langsung
 * ke beban bila pesanannya sudah difakturkan).
 *
 * Satu jurnal pemindahan per baris, supaya void satu pengeluaran tidak menyentuh baris
 * pengeluaran lain yang kebetulan diakui di faktur yang sama.
 */
class SalesOrderCostService
{
    public const REFERENCE_TYPE = 'sales_order_cost';
    public const OP_REFERENCE_TYPE = 'production_order_deferred_cost';

    /** Status OP yang masih boleh menerima / melepas biaya tertahan. */
    public const OP_OPEN_STATUSES = ['confirmed', 'in_progress', 'partial', 'completed', 'pending'];

    public function deferredAccountId(): int
    {
        $id = Account::where('code', AccountCodeEnum::ORDER_COST_DEFERRED)->value('id');
        if (!$id) {
            throw new DomainException('Akun ' . AccountCodeEnum::ORDER_COST_DEFERRED
                . ' (Biaya Pesanan Ditangguhkan) belum ada di COA. Jalankan migrasi.');
        }

        return (int) $id;
    }

    public function defaultCostAccountId(): ?int
    {
        return Account::where('code', AccountCodeEnum::ORDER_COST_COGS)->value('id');
    }

    /** Pesanan yang boleh menerima biaya: hanya yang confirmed (draft belum pasti, void sudah batal). */
    public function assertOrderAcceptsCost(?int $salesOrderId, int $accountId, string $label): SalesOrder
    {
        $so = $salesOrderId ? SalesOrder::find($salesOrderId) : null;
        if (!$so) {
            throw new DomainException("{$label}: pesanan tidak ditemukan.");
        }
        if ($so->status !== 'confirmed') {
            throw new DomainException("{$label}: pesanan {$so->order_number} berstatus {$so->status} — biaya hanya bisa ditautkan ke SO confirmed.");
        }

        // Tujuan akhirnya beban: aset/hutang di sini berarti salah pilih akun, dan 1204
        // akan tertinggal saldo yang tak pernah dipindah ke mana pun.
        $type = Account::whereKey($accountId)->value('type');
        if ($type !== 'expense') {
            throw new DomainException("{$label}: biaya pesanan wajib memakai akun beban (mis. "
                . AccountCodeEnum::ORDER_COST_COGS . ' HPP Jasa Pihak Ketiga).');
        }

        return $so;
    }

    /**
     * Dipanggil setelah pengeluaran di-post: baris yang pesanannya SUDAH difakturkan
     * langsung dipindah ke beban, bertanggal pengeluaran.
     */
    public function afterDisbursementPosted(CashDisbursement $cd): void
    {
        foreach ($cd->lines()->whereNotNull('sales_order_id')->get() as $line) {
            $invoice = $this->latestPostedInvoice((int) $line->sales_order_id);
            if ($invoice) {
                $this->recognize($line, $invoice, Carbon::parse($cd->date));
            }
        }
    }

    /** Dipanggil di dalam transaksi posting faktur. Tanggal pemindahan = tanggal faktur. */
    public function recognizeForInvoice(SalesInvoice $invoice): void
    {
        if (!$invoice->sales_order_id) {
            return;
        }

        foreach ($this->pendingLines((int) $invoice->sales_order_id) as $line) {
            $this->recognize($line, $invoice, Carbon::parse($invoice->invoice_date));
        }
    }

    /**
     * Dipanggil di dalam transaksi void faktur. Biaya yang diakui di faktur ini
     * dikembalikan ke 1204; kalau SO masih punya faktur posted lain, biayanya langsung
     * pindah ke sana supaya tidak menggantung tanpa faktur.
     */
    public function reverseForInvoice(SalesInvoice $invoice): void
    {
        $lines = CashDisbursementLine::where('cost_invoice_id', $invoice->id)->get();
        if ($lines->isEmpty()) {
            return;
        }

        foreach ($lines as $line) {
            $this->unrecognize($line);
        }

        $pengganti = $invoice->sales_order_id
            ? $this->latestPostedInvoice((int) $invoice->sales_order_id, $invoice->id)
            : null;
        if ($pengganti) {
            foreach ($lines as $line) {
                $this->recognize($line->fresh(), $pengganti, Carbon::today());
            }
        }
    }

    /** Dipanggil di dalam transaksi void pengeluaran. */
    public function reverseForDisbursement(CashDisbursement $cd): void
    {
        foreach ($cd->lines()->whereNotNull('cost_recognition_journal_id')->get() as $line) {
            if ($line->production_order_id) {
                // Biaya di WIP OP: hanya bisa ditarik selama OP terbuka & belum ada hasil dilepas.
                $this->assertCanLeaveProductionOrder($line);
            }
            $this->unrecognize($line);
        }
    }

    /* ---------------------------- Jalur OP ---------------------------- */

    /**
     * Baris biaya pesanan OP ini: yang masih tertahan di 1204 (bisa dimasukkan) dan yang
     * sudah masuk WIP OP ini. Biaya yang sudah diakui di faktur atau masuk OP lain tidak ikut.
     * @return Collection<int, CashDisbursementLine>
     */
    public function linesForProductionOrder(ProductionOrder $op): Collection
    {
        if (!$op->sales_order_id) {
            return CashDisbursementLine::where('production_order_id', $op->id)
                ->with(['disbursement', 'account'])->orderBy('id')->get();
        }

        return CashDisbursementLine::with(['disbursement', 'account'])
            ->where(function ($q) use ($op) {
                $q->where('production_order_id', $op->id)
                  ->orWhere(fn ($q2) => $q2->where('sales_order_id', $op->sales_order_id)
                      ->whereNull('cost_recognition_journal_id')
                      ->whereHas('disbursement', fn ($d) => $d->where('status', 'posted')));
            })
            ->orderBy('id')
            ->get();
    }

    /**
     * Masukkan biaya tertahan (1204) ke WIP OP: Dr WIP / Cr 1204, satu jurnal per baris.
     * @param  array<int>  $lineIds
     * @return int  jumlah baris yang dimasukkan
     */
    public function moveToProductionOrder(ProductionOrder $op, array $lineIds, ?Carbon $date = null): int
    {
        if (!in_array($op->status, self::OP_OPEN_STATUSES, true)) {
            throw new DomainException("OP {$op->order_number} berstatus {$op->status_label} — biaya hanya bisa dimasukkan ke OP yang sedang berjalan.");
        }
        if (!$op->sales_order_id) {
            throw new DomainException("OP {$op->order_number} tidak tertaut pesanan.");
        }

        $date ??= Carbon::today();
        $period = $this->periodFor($date);
        $wipId  = (int) Account::where('code', AccountCodeEnum::WIP)->value('id');
        if (!$wipId) {
            throw new DomainException('Akun WIP ' . AccountCodeEnum::WIP . ' belum ada di COA.');
        }

        $lines = CashDisbursementLine::with('disbursement')->whereIn('id', $lineIds)->lockForUpdate()->get();
        $n = 0;
        foreach ($lines as $line) {
            $cdNumber = $line->disbursement->number ?? ('#' . $line->cash_disbursement_id);
            if ((int) $line->sales_order_id !== (int) $op->sales_order_id) {
                throw new DomainException("{$cdNumber}: biaya ini bukan milik pesanan OP {$op->order_number}.");
            }
            if (($line->disbursement->status ?? null) !== 'posted') {
                throw new DomainException("{$cdNumber}: pengeluaran belum diposting.");
            }
            if ($line->cost_recognition_journal_id) {
                continue; // sudah diakui di faktur / sudah masuk OP — lewati tanpa ribut
            }

            $ke = Journal::where('reference_type', self::OP_REFERENCE_TYPE)
                ->where('reference_id', $line->id)->count() + 1;

            $journal = Journal::create([
                'journal_number'   => 'SOP-' . $line->id . '-' . $ke,
                'date'             => $date->toDateString(),
                'period_id'        => $period->id,
                'reference_type'   => self::OP_REFERENCE_TYPE,
                'reference_id'     => $line->id,
                'reference_number' => $op->order_number,
                'description'      => "Biaya tertahan {$cdNumber} masuk WIP {$op->order_number}",
                'status'           => 'posted',
                'posted_at'        => now(),
            ]);

            $desc = trim(($line->description ?: 'Biaya pesanan') . ' — ' . $op->order_number);
            foreach ([
                [$wipId, (float) $line->amount, 0],
                [$this->deferredAccountId(), 0, (float) $line->amount],
            ] as [$accountId, $debit, $credit]) {
                JournalLine::create([
                    'journal_id'       => $journal->id,
                    'account_id'       => $accountId,
                    'debit'            => $debit,
                    'credit'           => $credit,
                    'description'      => $desc,
                    'reference_type'   => self::OP_REFERENCE_TYPE,
                    'reference_id'     => $line->id,
                    'reference_number' => $op->order_number,
                ]);
            }

            $line->forceFill([
                'production_order_id'         => $op->id,
                'cost_recognition_journal_id' => $journal->id,
            ])->save();
            $n++;
        }

        return $n;
    }

    /**
     * Keluarkan biaya dari WIP OP: jurnalnya di-void, biaya kembali ke 1204. Kalau pesanannya
     * sudah difakturkan, biaya langsung diakui ke beban (bertanggal hari ini).
     */
    public function returnFromProductionOrder(CashDisbursementLine $line): void
    {
        if (!$line->production_order_id) {
            return;
        }
        $this->assertCanLeaveProductionOrder($line);
        $this->unrecognize($line);

        $invoice = $line->sales_order_id ? $this->latestPostedInvoice((int) $line->sales_order_id) : null;
        if ($invoice) {
            $this->recognize($line->fresh(), $invoice, Carbon::today());
        }
    }

    /** Dipanggil saat OP dibatalkan: semua biaya tertahan di OP itu dikembalikan. */
    public function returnAllForProductionOrder(ProductionOrder $op): void
    {
        foreach (CashDisbursementLine::where('production_order_id', $op->id)->get() as $line) {
            $this->unrecognize($line);
            $invoice = $line->sales_order_id ? $this->latestPostedInvoice((int) $line->sales_order_id) : null;
            if ($invoice) {
                $this->recognize($line->fresh(), $invoice, Carbon::today());
            }
        }
    }

    /** Biaya di WIP baru boleh ditarik selama OP terbuka dan belum ada hasil yang dilepas. */
    private function assertCanLeaveProductionOrder(CashDisbursementLine $line): void
    {
        $op = ProductionOrder::find($line->production_order_id);
        if (!$op) {
            return;
        }
        $label = $line->disbursement->number ?? ('#' . $line->cash_disbursement_id);
        if (!in_array($op->status, self::OP_OPEN_STATUSES, true)) {
            throw new DomainException("{$label}: biayanya sudah jadi HPP hasil {$op->order_number} ({$op->status_label}) — tidak bisa ditarik lagi.");
        }
        $released = ProductionFinalization::where('production_order_id', $op->id)->whereNull('voided_at')->exists();
        if ($released) {
            throw new DomainException("{$label}: sebagian hasil {$op->order_number} sudah dilepas ke stok dengan biaya ini — batalkan pelepasan hasilnya dulu.");
        }
    }

    /**
     * Baris biaya pesanan yang masih hidup (draft/posted), untuk tampilan SO & penjaga void SO.
     * @return Collection<int, CashDisbursementLine>
     */
    public function linesForOrder(int $salesOrderId): Collection
    {
        return CashDisbursementLine::with(['disbursement', 'account', 'costInvoice', 'productionOrder'])
            ->where('sales_order_id', $salesOrderId)
            ->whereHas('disbursement', fn ($q) => $q->whereIn('status', ['draft', 'posted']))
            ->orderBy('id')
            ->get();
    }

    /* ------------------------------------------------------------------ */

    /** @return Collection<int, CashDisbursementLine> */
    private function pendingLines(int $salesOrderId): Collection
    {
        return CashDisbursementLine::where('sales_order_id', $salesOrderId)
            ->whereNull('cost_recognition_journal_id')
            ->whereHas('disbursement', fn ($q) => $q->where('status', 'posted'))
            ->get();
    }

    private function latestPostedInvoice(int $salesOrderId, ?int $exceptId = null): ?SalesInvoice
    {
        return SalesInvoice::where('sales_order_id', $salesOrderId)
            ->where('status', 'posted')
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->orderByDesc('invoice_date')
            ->orderByDesc('id')
            ->first();
    }

    private function periodFor(Carbon $date): AccountingPeriod
    {
        $period = AccountingPeriod::where('year', $date->year)->where('month', $date->month)->first();
        if (!$period) {
            throw new DomainException('Periode akuntansi ' . $date->format('m/Y') . ' tidak ditemukan.');
        }

        return $period;
    }

    private function recognize(CashDisbursementLine $line, SalesInvoice $invoice, Carbon $date): void
    {
        if ($line->cost_recognition_journal_id) {
            return;
        }

        $period = $this->periodFor($date);

        $line->loadMissing('disbursement', 'salesOrder');
        $cdNumber = $line->disbursement->number ?? ('#' . $line->cash_disbursement_id);
        $soNumber = $line->salesOrder->order_number ?? ('#' . $line->sales_order_id);

        // Nomor unik per percobaan: baris yang pernah diakui lalu dibatalkan (faktur di-void)
        // akan diakui ulang dan butuh nomor baru.
        $ke = Journal::where('reference_type', self::REFERENCE_TYPE)
            ->where('reference_id', $line->id)->count() + 1;

        $journal = Journal::create([
            'journal_number'   => 'SOC-' . $line->id . '-' . $ke,
            'date'             => $date->toDateString(),
            'period_id'        => $period->id,
            'reference_type'   => self::REFERENCE_TYPE,
            'reference_id'     => $line->id,
            'reference_number' => $invoice->invoice_number,
            'description'      => "Biaya pesanan {$soNumber} ({$cdNumber}) diakui di {$invoice->invoice_number}",
            'status'           => 'posted',
            'posted_at'        => now(),
        ]);

        $desc = trim(($line->description ?: 'Biaya pesanan') . ' — ' . $soNumber);
        foreach ([
            [$line->account_id, (float) $line->amount, 0],
            [$this->deferredAccountId(), 0, (float) $line->amount],
        ] as [$accountId, $debit, $credit]) {
            JournalLine::create([
                'journal_id'       => $journal->id,
                'account_id'       => $accountId,
                'debit'            => $debit,
                'credit'           => $credit,
                'description'      => $desc,
                'reference_type'   => self::REFERENCE_TYPE,
                'reference_id'     => $line->id,
                'reference_number' => $invoice->invoice_number,
            ]);
        }

        $line->forceFill([
            'cost_invoice_id'             => $invoice->id,
            'cost_recognition_journal_id' => $journal->id,
        ])->save();
    }

    private function unrecognize(CashDisbursementLine $line): void
    {
        if ($line->cost_recognition_journal_id) {
            Journal::whereKey($line->cost_recognition_journal_id)
                ->update(['status' => 'void', 'voided_at' => now()]);
        }

        $line->forceFill([
            'cost_invoice_id'             => null,
            'cost_recognition_journal_id' => null,
            'production_order_id'         => null,
        ])->save();
    }
}
