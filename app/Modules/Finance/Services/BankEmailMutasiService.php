<?php

namespace App\Modules\Finance\Services;

use App\Core\Accounting\Account;
use App\Models\BankEmailMutation;
use App\Models\MidtransSetting;
use App\Models\PaymentSetting;
use App\Models\User;
use App\Modules\Notifications\Services\TelegramNotifier;
use App\Support\GmailMailbox;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Pengingat mutasi bank dari email notifikasi — tahap 1: BRI keluar & masuk.
 *
 * Alur: email "Notification BRI" dibaca tiap jam → disimpan → mutasi yang 2 jam
 * kemudian BELUM ada di buku dikirim ke Telegram owner dengan tombol akun →
 * sekali tekan jadi Pengeluaran / Pemasukan / Transfer Bank yang langsung posted.
 *
 * Kenapa: rekonsiliasi Sep–Nov 2026 menemukan selisih yang hampir semuanya lupa
 * dicatat, dobel, atau salah ketik nominal, baru ketahuan berbulan-bulan kemudian.
 *
 * "Sudah dicatat" = ada baris jurnal di akun bank yang sama, arah sama, nominal
 * persis, tanggal ±1 hari, dan belum diklaim mutasi lain. Nominal yang hanya
 * MIRIP (selisih kecil) tidak dianggap sama — justru diberi tanda "salah ketik?".
 *
 * Gmail & sandi aplikasinya memakai yang diisi di Pengaturan → Midtrans.
 */
class BankEmailMutasiService
{
    public const PENGIRIM_BRI = 'bankbri@bri.co.id';
    public const PENGIRIM_BCA = 'bca@bca.co.id';

    /**
     * Sumber email per bank. BCA hanya mengirim transaksi yang dibuat lewat myBCA
     * (uang KELUAR) — uang masuk ke BCA tidak ada emailnya.
     */
    public const SUMBER = [
        'bri' => ['pengirim' => self::PENGIRIM_BRI, 'subjek' => 'Notification BRI'],
        'bca' => ['pengirim' => self::PENGIRIM_BCA, 'subjek' => 'Journal'],   // "Internet Transaction Journal"
    ];
    public const TUNDA_JAM = 2;
    public const MAKS_PESAN_SEKALI_JALAN = 20;
    private const PER_HALAMAN = 8;
    /** Biaya transfer antarbank BRImo yang umum: BI-FAST & online. */
    public const BIAYA_ADMIN = [2500, 6500];
    public const AKUN_ADMIN_BANK = '5103';

    /**
     * Mutasi yang polanya selalu sama dicatat sendiri tanpa bertanya: Transfer Bank dari
     * akun kas `dari` ke rekening bank ini (tanpa admin). Tetap menunggu 2 jam dan tetap
     * dicek "sudah ada di buku" dulu, jadi catatan tangan tidak pernah didobel.
     */
    public const ATURAN_OTOMATIS = [
        // Lazada mencairkan saldo tiap Senin: "CN#PT ECART W#CITIIDJX#…" / "PT ECART WEBPORTAL INDONESIA-CITIBANK-ID".
        // Selama ini dicatat BT 1293 Saldo Penjualan Lazada → Bank BRI (BT-2026-0151 s/d 0165).
        ['arah' => 'masuk', 'pola' => '/PT\s*ECART/i', 'dari' => '1293', 'nama' => 'Pencairan saldo Lazada'],
    ];

    public function __construct(
        private GmailMailbox $mailbox,
        private CashDisbursementService $pengeluaran,
        private CashReceiptService $pemasukan,
        private BankTransferService $transfer,
        private TelegramNotifier $telegram,
    ) {}

    // ───────────────────────────── membaca email ─────────────────────────────

    /**
     * Ambil angka dari isi email BRI. Null bila bukan kalimat mutasi BRI.
     *
     * @return array{amount:float, arah:string, rekening:string, waktu:Carbon, keterangan:string}|null
     */
    public static function bacaBri(string $isi): ?array
    {
        $teks = html_entity_decode(strip_tags(preg_replace('/<(br|\/p|\/td|\/tr|\/div)[^>]*>/i', ' $0', $isi)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $teks = trim(preg_replace('/\s+/u', ' ', str_replace("\u{a0}", ' ', $teks)));

        $pola = '/Dana\s+Rp\.?\s*([\d.]+(?:,\d{1,2})?)\s+(keluar\s+dari|masuk\s+ke)\s+rekening\s+\*+(\d{3,})\s+pada\s+'
            . '(\d{1,2})\/(\d{1,2})\/(\d{2,4})\s+(\d{1,2}:\d{2}(?::\d{2})?)\.?\s*Ket\.?\s*:?\s*(.*?)\s*'
            . '(?:JANGAN\s+MEMBERIKAN|Tips\s+untuk|$)/iu';
        if (! preg_match($pola, $teks, $m)) {
            return null;
        }

        $tahun = strlen($m[6]) === 2 ? 2000 + (int) $m[6] : (int) $m[6];
        $amount = (float) clean_number($m[1]);
        if ($amount <= 0) {
            return null;
        }

        return [
            'amount'     => $amount,
            'arah'       => stripos($m[2], 'keluar') === 0 ? BankEmailMutation::KELUAR : BankEmailMutation::MASUK,
            'rekening'   => $m[3],
            'waktu'      => Carbon::createFromFormat('Y-n-j H:i:s', sprintf('%d-%d-%d %s', $tahun, $m[5], $m[4],
                strlen($m[7]) <= 5 ? $m[7] . ':00' : $m[7]), config('app.timezone')),
            'keterangan' => mb_substr(trim($m[8], " .-"), 0, 500),
        ];
    }

    /**
     * Email BCA "Internet Transaction Journal" (myBCA): tabel "Label : Nilai", angka format
     * Inggris (IDR 3,552,800.00). Hanya status "Berhasil" — email "Dalam Proses" dilewati
     * (BCA menyusulkan email "Berhasil" dengan nomor referensi yang sama).
     *
     * @return array{amount:float, arah:string, rekening:string, waktu:Carbon, keterangan:string, referensi:?string, kunci:string}|null
     */
    public static function bacaBca(string $isi): ?array
    {
        $teks = html_entity_decode(strip_tags(preg_replace('/<(br|\/p|\/td|\/th|\/tr|\/div)[^>]*>/i', ' | ', $isi)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $teks = preg_replace('/\s*\|[\s|]*/u', ' | ', str_replace("\u{a0}", ' ', $teks)) . ' |';

        $f = [];
        if (preg_match_all('/(?:^|\| )([^|:]{2,40}?) \| : \| ([^|]*?) (?=\|)/u', $teks, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $x) {
                $f[strtolower(trim($x[1]))] ??= trim($x[2]);
            }
        }
        if (strcasecmp($f['status'] ?? '', 'Berhasil') !== 0) {
            return null;
        }

        $nominal = $f['nominal tujuan'] ?? $f['total bayar'] ?? $f['jumlah setoran'] ?? $f['jumlah bayar'] ?? $f['nominal'] ?? $f['total'] ?? null;
        $amount = $nominal !== null ? (float) str_replace(',', '', preg_replace('/[^\d.,]/', '', $nominal)) : 0;
        $waktu = self::tanggalIndonesia($f['tanggal transaksi'] ?? '');
        $rekening = preg_replace('/[^\dx*]/i', '', $f['dari rekening'] ?? $f['sumber dana'] ?? '');
        if ($amount <= 0 || ! $waktu || $rekening === '') {
            return null;
        }

        $jenis = $f['jenis transfer'] ?? $f['jenis transaksi'] ?? 'Transaksi myBCA';
        $tujuan = $f['rekening tujuan'] ?? $f['no. kartu / no. customer'] ?? $f['no. pelanggan'] ?? $f['no. customer'] ?? '';
        $nama = $f['nama penerima'] ?? $f['nama'] ?? '';
        $berita = $f['berita'] ?? '-';
        $ket = trim($jenis . ($tujuan !== '' ? " → {$tujuan}" : '') . ($nama !== '' ? " {$nama}" : '')
            . ($berita !== '-' && $berita !== '' ? " · {$berita}" : '')
            . (isset($f['kode billing']) ? " · billing {$f['kode billing']}" : ''));

        return [
            'amount'     => $amount,
            'arah'       => BankEmailMutation::KELUAR,
            'rekening'   => mb_substr(strtolower($rekening), 0, 10),
            'waktu'      => $waktu,
            'keterangan' => mb_substr($ket, 0, 500),
            'referensi'  => mb_substr((string) ($f['nomor referensi'] ?? $f['no. referensi'] ?? ''), 0, 60) ?: null,
            // Ingatan: jenis + tujuan tetap (kode billing pajak berganti tiap setoran → tidak dipakai).
            'kunci'      => mb_substr(strtoupper(trim($jenis . ' ' . $tujuan)), 0, 120),
        ];
    }

    /** "01 Des 2026 11:38:27" → Carbon. Nama bulan Indonesia atau Inggris. */
    private static function tanggalIndonesia(string $s): ?Carbon
    {
        $bulan = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'mei' => 5, 'may' => 5, 'jun' => 6, 'jul' => 7,
            'agu' => 8, 'agt' => 8, 'aug' => 8, 'sep' => 9, 'okt' => 10, 'oct' => 10, 'nov' => 11, 'des' => 12, 'dec' => 12];
        if (! preg_match('/(\d{1,2})\s+([a-z]{3})[a-z]*\s+(\d{4})\s+(\d{1,2}):(\d{2})(?::(\d{2}))?/i', $s, $m)
            || ! isset($bulan[strtolower($m[2])])) {
            return null;
        }

        return Carbon::create((int) $m[3], $bulan[strtolower($m[2])], (int) $m[1], (int) $m[4], (int) $m[5], (int) ($m[6] ?? 0), config('app.timezone'));
    }

    /**
     * Keterangan dinormalkan untuk "ingatan": nomor acak per transaksi dibuang,
     * pengenal tetap (nomor meter PLN, BRIVA, nama penerima, merchant QRIS) disimpan.
     */
    public static function kunci(string $ket): string
    {
        $k = strtoupper($ket);
        if (preg_match('/^QRIS\w*?\d*#(\d+)/', $k, $m)) {
            return 'QRIS#' . $m[1];                              // id merchant, bukan nomor ref
        }
        $k = preg_replace('/NBMB\d+X*\d*/', ' ', $k);            // ref BRImo: NBMB532659XXXXXXXX82
        $k = preg_replace('/X{3,}\d*/', ' ', $k);                // nomor tersamar
        $k = preg_replace('/#[A-Z0-9-]{6,}$/', ' ', $k);         // id transaksi di ujung (CN#PT ECART …#ID…)
        $k = preg_replace('/\b\d{1,2}[\/:]\d{2}\b/', ' ', $k);    // jam/tanggal

        return mb_substr(trim(preg_replace('/\s+/', ' ', $k)), 0, 120);
    }

    /**
     * Akun bank ERP dari nomor rekening tersamar di email (daftar rekening di Integrasi →
     * Pembayaran Toko Online). BRI: "9562" (4 digit akhir); BCA: "8030xxxx56" (depan + akhir).
     */
    public static function akunRekening(string $bank, string $samaran): ?int
    {
        [$depan, $akhir] = ctype_digit($samaran) ? ['', $samaran]
            : (preg_match('/^(\d*)\D+(\d+)$/', $samaran, $x) ? [$x[1], $x[2]] : ['', '']);
        if ($akhir === '') {
            return null;
        }
        foreach ((array) (PaymentSetting::first()?->bank_accounts ?? []) as $r) {
            $no = preg_replace('/\D/', '', (string) ($r['account_number'] ?? ''));
            if ($no !== '' && str_ends_with($no, $akhir) && str_starts_with($no, $depan)
                && stripos((string) ($r['bank_name'] ?? ''), $bank) !== false
                && ! empty($r['cash_account_id'])) {
                return (int) $r['cash_account_id'];
            }
        }

        return null;
    }

    /**
     * Satu putaran: baca Gmail → simpan → kirim pengingat. Dikunci supaya jadwal dan
     * tombol "Tarik Sekarang" tak berjalan bersamaan (bisa mengirim pesan dobel).
     *
     * @return array{ok:bool, pesan:string}
     */
    public function tarik(?Carbon $sejak = null): array
    {
        $kunci = Cache::lock('bank-mutasi-email', 600);
        if (! $kunci->get()) {
            return ['ok' => true, 'pesan' => 'Penarikan lain masih berjalan — tunggu 1–2 menit lalu muat ulang halaman.'];
        }

        try {
            return $this->tarikTanpaKunci($sejak);
        } finally {
            $kunci->release();
        }
    }

    private function tarikTanpaKunci(?Carbon $sejak): array
    {
        $ps = PaymentSetting::first();
        $mt = MidtransSetting::singleton();
        if (! $mt->payout_gmail || ! $mt->payout_sandi) {
            return $this->selesai($ps, false, 'Gmail / sandi aplikasi belum diisi di Pengaturan → Midtrans.');
        }

        $baru = 0;
        $dibaca = [];
        $gagal = [];
        foreach (self::SUMBER as $bank => $sumber) {
            // Jendela per bank: sejak mutasi terakhir yang tersimpan (mundur 2 hari), atau 35 hari;
            // tak pernah sebelum tanggal mulai. Mengulang email aman (message_id unik).
            $dari = $sejak;
            if (! $dari) {
                $terakhir = BankEmailMutation::where('bank', $bank)->max('waktu');
                $dari = $terakhir ? Carbon::parse($terakhir)->subDays(2) : now()->subDays(35);
            }
            if ($ps?->mutasi_mulai && $dari->lt(Carbon::parse($ps->mutasi_mulai))) {
                $dari = Carbon::parse($ps->mutasi_mulai);
            }

            try {
                $email = $this->mailbox->cari($mt->payout_gmail, $mt->payout_sandi, $sumber['pengirim'], $sumber['subjek'], $dari);
            } catch (\Throwable $e) {
                Log::warning("Mutasi bank email ({$bank}): gagal membaca Gmail — " . $e->getMessage());
                $gagal[] = strtoupper($bank) . ': ' . mb_substr($e->getMessage(), 0, 150);
                continue;
            }

            foreach ($email as $m) {
                if (GmailMailbox::alamat($m['from']) !== $sumber['pengirim']) {
                    continue; // pengirim tiruan — jangan pernah dibukukan
                }
                $baru += $this->simpan($m, $ps, $bank) ? 1 : 0;
            }
            $dibaca[] = count($email) . ' email ' . strtoupper($bank);
        }

        if (! $dibaca) {
            return $this->selesai($ps, false, 'Gagal masuk Gmail — ' . implode('; ', $gagal));
        }

        $kirim = $this->ingatkan();

        return $this->selesai($ps, true, implode(' + ', $dibaca) . " dibaca, {$baru} mutasi baru, {$kirim} dikirim ke Telegram."
            . ($gagal ? ' Gagal: ' . implode('; ', $gagal) : ''));
    }

    /** Simpan satu email. True bila mutasi baru tersimpan. */
    public function simpan(array $m, ?PaymentSetting $ps = null, string $bank = 'bri'): bool
    {
        if (BankEmailMutation::where('message_id', $m['message_id'])->exists()) {
            return false;
        }
        $isi = $bank === 'bca' ? self::bacaBca((string) $m['html']) : self::bacaBri((string) $m['html']);
        if (! $isi) {
            return false; // email bank lain (promo, OTP, "Dalam Proses") — bukan mutasi
        }
        if (! empty($isi['referensi']) && BankEmailMutation::where('bank', $bank)->where('referensi', $isi['referensi'])->exists()) {
            return false; // transaksi yang sama, email kedua
        }
        $ps ??= PaymentSetting::first();
        if ($ps?->mutasi_mulai && $isi['waktu']->lt(Carbon::parse($ps->mutasi_mulai)->startOfDay())) {
            return false;
        }

        BankEmailMutation::create([
            'message_id'      => $m['message_id'],
            'bank'            => $bank,
            'rekening'        => $isi['rekening'],
            'cash_account_id' => self::akunRekening(strtoupper($bank), $isi['rekening']),
            'arah'            => $isi['arah'],
            'amount'          => $isi['amount'],
            'waktu'           => $isi['waktu'],
            'keterangan'      => $isi['keterangan'],
            'referensi'       => $isi['referensi'] ?? null,
            'kunci'           => $isi['kunci'] ?? self::kunci($isi['keterangan']),
            'status'          => BankEmailMutation::BARU,
        ]);

        return true;
    }

    // ──────────────────────────── cocok dengan buku ────────────────────────────

    /** Baris jurnal pasangan mutasi ini (nominal persis, ±1 hari), atau null. */
    public function pasangan(BankEmailMutation $m): ?object
    {
        if (! $m->cash_account_id) {
            return null;
        }
        $kolom = $m->keluar() ? 'l.credit' : 'l.debit';
        $tgl = $m->waktu->toDateString();
        $rentang = [$m->waktu->copy()->subDay()->toDateString(), $m->waktu->copy()->addDay()->toDateString()];
        $sudahDiklaim = BankEmailMutation::whereNotNull('journal_line_id')->where('id', '!=', $m->id)->select('journal_line_id');
        $kolomHasil = ['l.id', 'j.reference_type', 'j.reference_id', 'j.reference_number', 'j.date'];

        $persis = DB::table('journal_lines as l')->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->where('l.account_id', $m->cash_account_id)->where('j.status', 'posted')
            ->where($kolom, $m->amount)
            ->whereBetween('j.date', $rentang)
            ->whereNotIn('l.id', $sudahDiklaim)
            ->orderByRaw('ABS(DATEDIFF(j.date, ?))', [$tgl])->orderBy('l.id')
            ->first($kolomHasil);
        if ($persis) {
            return $persis;
        }

        // Transfer Bank dengan biaya admin: email BRI hanya menyebut nilai transfer (11.000.000),
        // sedangkan baris BRI di jurnal = transfer + admin (11.006.500). Cocokkan dari nilai
        // transfernya. (Kasus BT-2026-0147 vs BT-2026-0249, 16 Des 2026.)
        return DB::table('bank_transfers as t')
            ->join('journals as j', 'j.id', '=', 't.journal_id')
            ->join('journal_lines as l', fn ($q) => $q->on('l.journal_id', '=', 'j.id')->where('l.account_id', $m->cash_account_id))
            ->where('t.status', 'posted')->where('j.status', 'posted')
            ->where($m->keluar() ? 't.from_account_id' : 't.to_account_id', $m->cash_account_id)
            ->where('t.amount', $m->amount)
            ->whereBetween('t.date', $rentang)
            ->whereNotIn('l.id', $sudahDiklaim)
            ->orderByRaw('ABS(DATEDIFF(t.date, ?))', [$tgl])->orderBy('l.id')
            ->first($kolomHasil);
    }

    /** Catatan yang nominalnya MIRIP (kemungkinan salah ketik), maks 2. */
    public function mirip(BankEmailMutation $m): array
    {
        if (! $m->cash_account_id) {
            return [];
        }
        $kolom = $m->keluar() ? 'l.credit' : 'l.debit';
        $jarak = max(1000, round((float) $m->amount * 0.005));

        return DB::table('journal_lines as l')->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->where('l.account_id', $m->cash_account_id)->where('j.status', 'posted')
            ->whereBetween($kolom, [(float) $m->amount - $jarak, (float) $m->amount + $jarak])
            ->where($kolom, '!=', $m->amount)
            ->whereBetween('j.date', [$m->waktu->copy()->subDays(3)->toDateString(), $m->waktu->copy()->addDays(3)->toDateString()])
            ->limit(2)->get(['j.reference_number', 'j.date', $kolom . ' as nominal'])->all();
    }

    /**
     * Kirim mutasi yang sudah lewat 2 jam dan belum ada di buku; tandai yang ternyata
     * sudah dicatat (dan perbarui pesannya bila sempat terkirim). Return jumlah terkirim.
     */
    public function ingatkan(): int
    {
        $terkirim = 0;
        $antre = BankEmailMutation::where('status', BankEmailMutation::BARU)
            ->where('waktu', '<=', now()->subHours(self::TUNDA_JAM))
            ->orderBy('waktu')->get();

        foreach ($antre as $m) {
            if ($p = $this->pasangan($m)) {
                $this->tandaiSudahAda($m, $p);
                continue;
            }
            if ($this->catatOtomatis($m)) {
                continue;
            }
            if ($m->dikirim_at || $terkirim >= self::MAKS_PESAN_SEKALI_JALAN) {
                continue;
            }
            $pesan = [];
            foreach ($this->telegram->ownerChatIds() as $chat) {
                if ($id = $this->telegram->sendAndGetMessageId($chat, $this->teks($m), ['reply_markup' => json_encode($this->tombolUtama($m))])) {
                    $pesan[$chat] = $id;
                }
            }
            if ($pesan) {
                $m->forceFill(['dikirim_at' => now(), 'pesan_telegram' => $pesan])->save();
                $terkirim++;
            }
        }

        return $terkirim;
    }

    /** Aturan otomatis yang cocok untuk mutasi ini, atau null. */
    public static function aturanOtomatis(BankEmailMutation $m): ?array
    {
        foreach (self::ATURAN_OTOMATIS as $a) {
            if ($a['arah'] === $m->arah && preg_match($a['pola'], (string) $m->keterangan)) {
                return $a;
            }
        }

        return null;
    }

    /**
     * Catat mutasi berpola tetap tanpa bertanya. True bila tercatat. Gagal (mis. akun
     * tidak ada) → false, dan mutasi dikirim ke Telegram seperti biasa.
     */
    private function catatOtomatis(BankEmailMutation $m): bool
    {
        $aturan = self::aturanOtomatis($m);
        $dari = $aturan && $m->cash_account_id
            ? Account::where('code', $aturan['dari'])->where('is_active', 1)->where('is_cash_account', 1)->value('id') : null;
        if (! $dari) {
            return false;
        }

        try {
            $dok = $this->catatTransfer($m, (int) $dari);
        } catch (\Throwable $e) {
            Log::warning("Mutasi bank #{$m->id} gagal dicatat otomatis: " . $e->getMessage());

            return false;
        }

        $m->forceFill([
            'status' => BankEmailMutation::TERCATAT, 'dokumen_type' => $dok['type'], 'dokumen_id' => $dok['id'],
            'dokumen_number' => $dok['number'], 'journal_line_id' => $dok['journal_line_id'], 'diputus_at' => now(),
        ])->save();

        $hasil = '🤖 ' . $aturan['nama'] . ' — dicatat otomatis sebagai <b>' . e($dok['number']) . '</b>.';
        if ($m->pesan_telegram) {
            $this->perbaruiPesan($m, $hasil); // pesan lama (sebelum aturan ada) diganti hasilnya
        } else {
            $this->telegram->notifyOwners('💰 ' . strtoupper($m->bank) . ' masuk Rp' . number_format((float) $m->amount, 0, ',', '.')
                . ' — ' . $m->waktu->translatedFormat('j M H.i') . "\n" . $hasil);
        }

        return true;
    }

    private function tandaiSudahAda(BankEmailMutation $m, object $p, ?User $oleh = null): void
    {
        $m->forceFill([
            'status' => BankEmailMutation::SUDAH_ADA, 'journal_line_id' => $p->id,
            'dokumen_type' => $p->reference_type, 'dokumen_id' => $p->reference_id, 'dokumen_number' => $p->reference_number,
            'diputus_oleh' => $oleh?->id, 'diputus_at' => now(),
        ])->save();
        $this->perbaruiPesan($m, '✅ Sudah tercatat di ERP sebagai <b>' . e((string) $p->reference_number) . '</b>.');
    }

    // ─────────────────────────────── Telegram ───────────────────────────────

    public function teks(BankEmailMutation $m): string
    {
        $ikon = $m->keluar() ? '💸' : '💰';
        $t = "{$ikon} <b>" . strtoupper($m->bank) . ' ' . ($m->keluar() ? 'keluar' : 'masuk') . ' Rp'
            . number_format((float) $m->amount, 0, ',', '.') . '</b> — ' . $m->waktu->translatedFormat('j M H.i') . "\n"
            . '<code>' . e((string) $m->keterangan) . "</code>\n"
            . ($m->cash_account_id ? '' : "⚠️ Rekening {$m->rekening} belum terdaftar di Integrasi → Pembayaran Toko Online.\n")
            . 'Belum ada di buku ' . ($m->cashAccount?->name ?? 'bank') . '. Pilih akunnya:';

        foreach ($this->mirip($m) as $x) {
            $t .= "\n⚠️ Ada catatan mirip: <b>" . e($x->reference_number) . '</b> Rp'
                . number_format((float) $x->nominal, 0, ',', '.') . ' (' . Carbon::parse($x->date)->format('j/n') . ') — salah ketik?';
        }

        return $t;
    }

    /** @return array{inline_keyboard: array} */
    public function tombolUtama(BankEmailMutation $m): array
    {
        $rows = [];
        if ($m->cash_account_id) {
            $saran = DB::table('bank_email_ingatan as i')->join('accounts as a', 'a.id', '=', 'i.account_id')
                ->where('i.arah', $m->arah)->where('i.kunci', $m->kunci)->where('a.is_active', 1)
                ->orderByDesc('i.jumlah')->limit(3)->get(['i.jenis', 'i.account_id', 'a.name']);
            foreach ($saran as $s) {
                $rows[] = [['text' => ($s->jenis === 'transfer' ? '🔁 ' : '⭐ ') . mb_substr($s->name, 0, 40),
                    'callback_data' => 'mb:' . ($s->jenis === 'transfer' ? 't' : 'a') . ":{$m->id}:{$s->account_id}"]];
            }
            $rows[] = [
                ['text' => $m->keluar() ? '📒 Pilih akun beban' : '📒 Pilih akun pendapatan', 'callback_data' => "mb:l:{$m->id}:0"],
                ['text' => $m->keluar() ? '🔁 Ke rekening sendiri' : '🔁 Dari saldo / rekening', 'callback_data' => "mb:tl:{$m->id}"],
            ];
            if (! $m->keluar()) {
                $rows[] = [['text' => '🧾 Pembayaran pelanggan (buka ERP)', 'url' => route('sales.payment.create')]];
            }
        }
        $rows[] = [
            ['text' => '✅ Sudah dicatat', 'callback_data' => "mb:s:{$m->id}"],
            ['text' => '🙈 Abaikan', 'callback_data' => "mb:x:{$m->id}"],
        ];

        return ['inline_keyboard' => $rows];
    }

    private function daftarAkun(BankEmailMutation $m, bool $transfer)
    {
        $q = Account::where('is_active', 1)->orderBy('code');
        if ($transfer) {
            return $q->where('is_cash_account', 1)->where('id', '!=', $m->cash_account_id)->get(['id', 'code', 'name']);
        }

        return $q->where('is_cash_account', 0)
            ->whereIn('type', $m->keluar() ? ['expense', 'equity', 'liability'] : ['revenue', 'liability', 'equity'])
            ->get(['id', 'code', 'name']);
    }

    private function tombolDaftar(BankEmailMutation $m, bool $transfer, int $hal): array
    {
        $akun = $this->daftarAkun($m, $transfer);
        $jumlahHal = max(1, (int) ceil($akun->count() / self::PER_HALAMAN));
        $hal = max(0, min($hal, $jumlahHal - 1));
        $rows = [];
        foreach ($akun->slice($hal * self::PER_HALAMAN, self::PER_HALAMAN)->chunk(2) as $pasang) {
            $rows[] = $pasang->map(fn ($a) => ['text' => mb_substr("{$a->code} {$a->name}", 0, 32),
                'callback_data' => 'mb:' . ($transfer ? 't' : 'a') . ":{$m->id}:{$a->id}"])->values()->all();
        }
        $nav = [];
        if (! $transfer && $hal > 0) {
            $nav[] = ['text' => '◀', 'callback_data' => "mb:l:{$m->id}:" . ($hal - 1)];
        }
        $nav[] = ['text' => '↩ Kembali', 'callback_data' => "mb:b:{$m->id}"];
        if (! $transfer && $hal < $jumlahHal - 1) {
            $nav[] = ['text' => '▶ ' . ($hal + 2) . "/{$jumlahHal}", 'callback_data' => "mb:l:{$m->id}:" . ($hal + 1)];
        }
        $rows[] = $nav;

        return ['inline_keyboard' => $rows];
    }

    /**
     * Tangani tombol "mb:…". Return [jawaban singkat, tampilkan sebagai alert?].
     * Pengeklik sudah dipastikan owner oleh pengendali webhook.
     */
    public function tombol(string $data, User $user, string $chatId, int $messageId): array
    {
        if (! preg_match('/^mb:(a|t|tf|l|tl|b|s|x):(\d+)(?::(\d+))?(?::(\d+))?$/', $data, $x)) {
            return ['', false];
        }
        [$aksi, $id, $arg] = [$x[1], (int) $x[2], isset($x[3]) && $x[3] !== '' ? (int) $x[3] : 0];
        $biaya = isset($x[4]) ? (int) $x[4] : 0;
        $m = BankEmailMutation::find($id);
        if (! $m) {
            return ['Mutasi tidak ditemukan.', true];
        }
        if ($m->status !== BankEmailMutation::BARU) {
            $this->perbaruiPesan($m, $this->ringkasStatus($m));

            return ['Sudah diproses sebelumnya.', true];
        }

        // Transfer KELUAR: tanya biaya admin dulu — email BRI hanya menyebut nilai transfer,
        // potongan admin (BI-FAST 2.500 / online 6.500) tak pernah ada di email.
        if ($aksi === 't' && $m->keluar()) {
            $lawan = Account::find($arg);
            $this->telegram->editMessageText($chatId, $messageId,
                $this->teks($m) . "\n\n🔁 Ke <b>" . e((string) $lawan?->name) . '</b>. Ada biaya admin bank?',
                ['reply_markup' => json_encode($this->tombolBiaya($m, $arg))]);

            return ['', false];
        }

        // Navigasi: hanya ganti tombol pada pesan yang diklik.
        if (in_array($aksi, ['l', 'tl', 'b'], true)) {
            $kb = match ($aksi) {
                'l'  => $this->tombolDaftar($m, false, $arg),
                'tl' => $this->tombolDaftar($m, true, 0),
                'b'  => $this->tombolUtama($m),
            };
            $this->telegram->editMessageText($chatId, $messageId, $this->teks($m), ['reply_markup' => json_encode($kb)]);

            return ['', false];
        }

        if ($aksi === 'x') {
            $m->forceFill(['status' => BankEmailMutation::DIABAIKAN, 'diputus_oleh' => $user->id, 'diputus_at' => now()])->save();
            $this->perbaruiPesan($m, $this->ringkasStatus($m));

            return ['Diabaikan.', false];
        }

        // Sebelum mencatat apa pun: mungkin admin sudah mencatatnya sejak pesan terkirim.
        if ($p = $this->pasangan($m)) {
            $this->tandaiSudahAda($m, $p, $user);

            return ['Sudah tercatat sebagai ' . $p->reference_number . ' — tidak dibuat lagi.', true];
        }

        if ($aksi === 's') {
            $m->forceFill(['status' => BankEmailMutation::SUDAH_ADA, 'diputus_oleh' => $user->id, 'diputus_at' => now()])->save();
            $this->perbaruiPesan($m, $this->ringkasStatus($m));

            return ['Ditandai sudah dicatat.', false];
        }

        try {
            $dok = in_array($aksi, ['t', 'tf'], true) ? $this->catatTransfer($m, $arg, $biaya) : $this->catatAkun($m, $arg);
        } catch (\Throwable $e) {
            Log::warning("Mutasi bank #{$m->id} gagal dicatat: " . $e->getMessage());

            return ['❌ Gagal: ' . mb_substr($e->getMessage(), 0, 180), true];
        }

        $this->ingat($m, in_array($aksi, ['t', 'tf'], true) ? 'transfer' : 'akun', $arg);
        $m->forceFill([
            'status' => BankEmailMutation::TERCATAT, 'dokumen_type' => $dok['type'], 'dokumen_id' => $dok['id'],
            'dokumen_number' => $dok['number'], 'journal_line_id' => $dok['journal_line_id'],
            'diputus_oleh' => $user->id, 'diputus_at' => now(),
        ])->save();
        $this->perbaruiPesan($m, $this->ringkasStatus($m));

        return ['Tercatat ' . $dok['number'], false];
    }

    /** @return array{type:string, id:int, number:string, journal_line_id:?int} */
    private function catatAkun(BankEmailMutation $m, int $akunId): array
    {
        $akun = Account::where('is_active', 1)->where('is_cash_account', 0)->findOrFail($akunId);
        $ket = strtoupper($m->bank) . ': ' . $m->keterangan;
        $data = [
            'date' => $m->waktu->toDateString(), 'type' => 'general', 'cash_account_id' => $m->cash_account_id,
            'reference' => 'Email ' . strtoupper($m->bank) . ' ' . $m->waktu->format('d/m H:i'), 'notes' => $ket,
            'lines' => [['account_id' => $akun->id, 'amount' => (float) $m->amount, 'description' => $ket]],
        ];

        return DB::transaction(function () use ($m, $data) {
            if ($m->keluar()) {
                $dok = $this->pengeluaran->post($this->pengeluaran->createDraft($data));
                $tipe = 'cash_disbursement';
            } else {
                $dok = $this->pemasukan->post($this->pemasukan->createDraft($data));
                $tipe = 'cash_receipt';
            }

            return ['type' => $tipe, 'id' => $dok->id, 'number' => $dok->number,
                'journal_line_id' => $this->barisKas($dok->journal_id, $m)];
        });
    }

    /** Pilihan biaya admin untuk transfer keluar. */
    private function tombolBiaya(BankEmailMutation $m, int $akunId): array
    {
        $b = fn (int $fee, string $label) => ['text' => $label, 'callback_data' => "mb:tf:{$m->id}:{$akunId}:{$fee}"];

        return ['inline_keyboard' => [
            [$b(0, 'Tanpa admin')],
            [$b(2500, 'Admin 2.500 (BI-FAST)'), $b(6500, 'Admin 6.500 (online)')],
            [['text' => '↩ Kembali', 'callback_data' => "mb:b:{$m->id}"]],
        ]];
    }

    private function catatTransfer(BankEmailMutation $m, int $akunId, int $biaya = 0): array
    {
        $lawan = Account::where('is_active', 1)->where('is_cash_account', 1)->findOrFail($akunId);
        $biaya = $m->keluar() && in_array($biaya, self::BIAYA_ADMIN, true) ? $biaya : 0;
        $akunBiaya = $biaya > 0 ? Account::where('code', self::AKUN_ADMIN_BANK)->where('is_active', 1)->value('id') : null;
        if ($biaya > 0 && ! $akunBiaya) {
            throw new \DomainException('Akun ' . self::AKUN_ADMIN_BANK . ' (Beban Administrasi Bank) tidak ditemukan.');
        }

        return DB::transaction(function () use ($m, $lawan, $biaya, $akunBiaya) {
            $bt = $this->transfer->createDraft([
                'date'            => $m->waktu->toDateString(),
                'from_account_id' => $m->keluar() ? $m->cash_account_id : $lawan->id,
                'to_account_id'   => $m->keluar() ? $lawan->id : $m->cash_account_id,
                'amount'          => (float) $m->amount,
                'admin_fee'            => $biaya,
                'admin_fee_account_id' => $akunBiaya,
                'fee_borne_by'         => 'source', // admin dipotong dari rekening pengirim
                'reference'       => 'Email ' . strtoupper($m->bank) . ' ' . $m->waktu->format('d/m H:i'),
                'notes'           => strtoupper($m->bank) . ': ' . $m->keterangan,
            ]);
            $bt = $this->transfer->post($bt);

            return ['type' => 'bank_transfer', 'id' => $bt->id, 'number' => $bt->number,
                'journal_line_id' => $this->barisKas($bt->journal_id, $m)];
        });
    }

    private function barisKas(?int $journalId, BankEmailMutation $m): ?int
    {
        return $journalId ? DB::table('journal_lines')->where('journal_id', $journalId)
            ->where('account_id', $m->cash_account_id)->value('id') : null;
    }

    private function ingat(BankEmailMutation $m, string $jenis, int $akunId): void
    {
        if (! $m->kunci) {
            return;
        }
        $ada = DB::table('bank_email_ingatan')->where(['arah' => $m->arah, 'kunci' => $m->kunci, 'jenis' => $jenis, 'account_id' => $akunId]);
        if ($ada->exists()) {
            $ada->update(['jumlah' => DB::raw('jumlah + 1'), 'updated_at' => now()]);
        } else {
            DB::table('bank_email_ingatan')->insert(['arah' => $m->arah, 'kunci' => $m->kunci, 'jenis' => $jenis,
                'account_id' => $akunId, 'jumlah' => 1, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function ringkasStatus(BankEmailMutation $m): string
    {
        $oleh = $m->diputus_oleh ? ' oleh ' . e((string) User::whereKey($m->diputus_oleh)->value('name')) : '';

        return match ($m->status) {
            BankEmailMutation::TERCATAT  => '✅ Dicatat' . ($m->diputus_oleh ? '' : ' otomatis') . ' sebagai <b>' . e((string) $m->dokumen_number) . '</b>' . $oleh
                . '. Salah akun? Void dokumennya di ERP lalu catat ulang.',
            BankEmailMutation::SUDAH_ADA => '✅ Sudah tercatat' . ($m->dokumen_number ? ' sebagai <b>' . e($m->dokumen_number) . '</b>' : '') . $oleh . '.',
            BankEmailMutation::DIABAIKAN => '🙈 Diabaikan' . $oleh . '.',
            default                      => '',
        };
    }

    /** Ganti tombol di semua pesan Telegram mutasi ini dengan keterangan hasilnya. */
    private function perbaruiPesan(BankEmailMutation $m, string $hasil): void
    {
        $kepala = ($m->keluar() ? '💸 ' : '💰 ') . strtoupper($m->bank) . ' ' . $m->arah . ' Rp'
            . number_format((float) $m->amount, 0, ',', '.') . ' — ' . $m->waktu->translatedFormat('j M H.i') . "\n"
            . '<code>' . e((string) $m->keterangan) . "</code>\n";
        foreach ((array) ($m->pesan_telegram ?? []) as $chat => $pesanId) {
            $this->telegram->editMessageText((string) $chat, (int) $pesanId, $kepala . $hasil,
                ['reply_markup' => json_encode(['inline_keyboard' => []])]);
        }
    }

    private function selesai(?PaymentSetting $ps, bool $ok, string $pesan): array
    {
        $ps?->forceFill(['mutasi_cek_at' => now(), 'mutasi_hasil' => mb_substr($pesan, 0, 500)])->save();

        return ['ok' => $ok, 'pesan' => $pesan];
    }
}
