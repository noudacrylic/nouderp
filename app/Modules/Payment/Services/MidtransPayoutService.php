<?php

namespace App\Modules\Payment\Services;

use App\Models\MidtransPayout;
use App\Models\MidtransSetting;
use App\Models\PaymentSetting;
use App\Modules\Finance\Models\BankTransfer;
use App\Modules\Finance\Services\BankTransferService;
use App\Modules\Notifications\Services\TelegramNotifier;
use App\Support\GmailMailbox;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Pencairan Midtrans → transfer Saldo Midtrans ke bank, dari email "Payout Request".
 *
 * Midtrans mencairkan saldo hampir tiap pagi (±04.15) tanpa webhook; emailnya
 * satu-satunya jejak. Sep–Nov 2026 tidak tercatat sama sekali (lihat migrasi
 * create_midtrans_payouts). Nominal yang dicatat = "Net (Rounded) Payout Amount":
 * MDR-nya sudah dibebankan ERP saat tiap pembayaran settle (1111 didebit NETO),
 * jadi yang keluar dari Saldo Midtrans memang angka neto.
 *
 * Dipanggil dua tempat — perintah terjadwal & tombol "Tarik Sekarang" di
 * Pengaturan → Midtrans — keduanya lewat tarik() yang sama.
 */
class MidtransPayoutService
{
    /** Kapan Gmail terakhir berhasil dibaca — dasar alarm "gagal terus". */
    private const KUNCI_GMAIL_OK = 'midtrans:payout:gmail-ok-at';
    private const ALARM_GAGAL_JAM = 6;

    public function __construct(
        private MidtransPayoutMailbox $mailbox,
        private BankTransferService $transfers,
    ) {}

    /**
     * Ambil angka dari isi email. Null bila nomor payout / nominal bersih tak ketemu —
     * lebih baik gagal & dikabarkan daripada menebak nominal uang.
     *
     * @return array{payout_id:string, net:float, gross:?float, mdr:?float, rekening:?string}|null
     */
    public static function baca(string $html): ?array
    {
        $teks = html_entity_decode(strip_tags(preg_replace('/<(br|\/p|\/td|\/th|\/tr|\/div)[^>]*>/i', ' $0', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $teks = preg_replace('/\s+/u', ' ', str_replace("\u{a0}", ' ', $teks));

        $uang = '(-?)\s*Rp\.?\s*([\d.]+(?:,\d{1,2})?)';
        $ambil = function (string $label) use ($teks, $uang): ?float {
            if (! preg_match('/' . $label . '\s*:?\s*' . $uang . '/i', $teks, $m)) {
                return null;
            }

            return (float) clean_number($m[2]);
        };

        if (! preg_match('/payout\s+(P[0-9A-Z]{4,})\b/i', $teks, $p)) {
            return null;
        }
        $net = $ambil('Net\s*\(Rounded\)\s*Payout\s*Amount');
        if ($net === null || $net <= 0) {
            return null;
        }

        return [
            'payout_id' => strtoupper($p[1]),
            'net'       => $net,
            'gross'     => $ambil('Gross\s+payout\s+amount'),
            'mdr'       => $ambil('MDR'),
            'rekening'  => preg_match('/Account\s*No\s*:?\s*(\d{6,})/i', $teks, $r) ? $r[1] : null,
        ];
    }

    /**
     * Tarik email dari Gmail lalu catat. Ringkasan disimpan di pengaturan supaya
     * terlihat di layar tanpa membuka log.
     *
     * @return array{ok:bool, pesan:string, dicatat:int, sudah_ada:int, gagal:int, dilewati:int}
     */
    public function tarik(?Carbon $sejak = null): array
    {
        $s = MidtransSetting::singleton();
        $hitung = ['dicatat' => 0, 'sudah_ada' => 0, 'gagal' => 0, 'dilewati' => 0];

        if (! $s->payout_gmail || ! $s->payout_sandi) {
            return $this->selesai($s, false, 'Gmail / sandi aplikasi belum diisi.', $hitung);
        }

        // Jendela: 35 hari ke belakang, tapi tak pernah sebelum tanggal mulai.
        // Mengulang email lama aman — message_id & nomor payout unik.
        $sejak ??= now()->subDays(35);
        if ($s->payout_mulai && $sejak->lt($s->payout_mulai)) {
            $sejak = Carbon::parse($s->payout_mulai);
        }

        try {
            $email = $this->mailbox->ambil($s->payout_gmail, $s->payout_sandi, $sejak);
        } catch (\Throwable $e) {
            Log::warning('Pencairan Midtrans: gagal membaca Gmail — ' . $e->getMessage());
            // Gangguan sesaat tidak perlu alarm: kabari owner hanya bila Gmail gagal terus
            // ≥ 6 jam (sejak terakhir berhasil), paling banyak sekali sehari.
            $terakhirOk = Cache::get(self::KUNCI_GMAIL_OK);
            if (! $terakhirOk) {
                Cache::forever(self::KUNCI_GMAIL_OK, $terakhirOk = now()->toIso8601String());
            }
            if (Carbon::parse($terakhirOk)->lte(now()->subHours(self::ALARM_GAGAL_JAM))
                && Cache::add('midtrans:payout:gmail-gagal:' . now()->toDateString(), 1, now()->endOfDay())) {
                app(TelegramNotifier::class)->notifyOwners(
                    "⚠️ <b>Pencairan Midtrans tidak bisa dicatat otomatis</b>\nERP gagal masuk Gmail sejak "
                    . Carbon::parse($terakhirOk)->format('d/m H:i') . ': '
                    . e(mb_substr($e->getMessage(), 0, 200))
                    . "\nPeriksa Gmail & sandi aplikasi di Pengaturan → Midtrans."
                );
            }

            return $this->selesai($s, false, 'Gagal masuk Gmail: ' . mb_substr($e->getMessage(), 0, 300), $hitung);
        }

        Cache::forever(self::KUNCI_GMAIL_OK, now()->toIso8601String());

        foreach ($email as $m) {
            if (GmailMailbox::alamat($m['from']) !== MidtransPayoutMailbox::PENGIRIM) {
                continue; // bukan dari Midtrans (termasuk tiruan seperti noreply@midtrans.com.xyz) — jangan dibukukan
            }
            $baris = $this->catat($m, $s);
            $hitung[$baris->status] = ($hitung[$baris->status] ?? 0) + ($baris->wasRecentlyCreated || $baris->wasChanged('status') ? 1 : 0);
        }

        $pesan = count($email) . ' email pencairan dibaca: ' . $hitung['dicatat'] . ' transfer baru, '
            . $hitung['sudah_ada'] . ' sudah tercatat tangan, ' . $hitung['gagal'] . ' gagal.';

        return $this->selesai($s, $hitung['gagal'] === 0, $pesan, $hitung);
    }

    /** Catat satu email. Aman diulang: email yang sudah beres dikembalikan apa adanya. */
    public function catat(array $m, ?MidtransSetting $s = null): MidtransPayout
    {
        $s ??= MidtransSetting::singleton();
        $baris = MidtransPayout::firstOrNew(['message_id' => $m['message_id']]);
        if ($baris->exists && $baris->status !== MidtransPayout::GAGAL) {
            return $baris;
        }

        $tanggal = Carbon::parse($m['email_at'])->setTimezone(config('app.timezone'));
        $baris->email_at = $tanggal;
        $baris->tanggal = $tanggal->toDateString();

        $isi = self::baca((string) $m['html']);
        if (! $isi) {
            return $this->gagal($baris, 'Isi email tidak terbaca (nomor payout / Net Payout Amount tidak ditemukan). Subjek: ' . ($m['subject'] ?? '-'));
        }

        $baris->fill([
            'payout_id'       => $isi['payout_id'],
            'gross_amount'    => $isi['gross'],
            'mdr'             => $isi['mdr'],
            'net_amount'      => $isi['net'],
            'rekening_tujuan' => $isi['rekening'],
        ]);

        // Nomor payout yang sama dari email lain (mis. email diteruskan) — sudah diurus.
        $kembar = MidtransPayout::where('payout_id', $isi['payout_id'])->where('id', '!=', $baris->id ?? 0)->first();
        if ($kembar) {
            $baris->payout_id = null; // kolom unik; tautan cukup lewat transfer
            $baris->bank_transfer_id = $kembar->bank_transfer_id;
            $baris->status = MidtransPayout::SUDAH_ADA;
            $baris->catatan = "Email kembar dari payout {$isi['payout_id']}.";
            $baris->save();

            return $baris;
        }

        if ($s->payout_mulai && $tanggal->lt(Carbon::parse($s->payout_mulai)->startOfDay())) {
            $baris->status = 'dilewati';
            $baris->catatan = 'Sebelum tanggal mulai pencatatan otomatis.';
            $baris->save();

            return $baris;
        }

        $dari = (int) $s->cash_account_id;
        $ke = $this->akunTujuan($isi['rekening'], $s);
        if (! $dari || ! $ke) {
            return $this->gagal($baris, 'Akun Saldo Midtrans / bank tujuan pencairan belum diatur.');
        }

        // Sudah dicatat tangan (mis. saat rekonsiliasi)? Tautkan, jangan buat lagi.
        $sudah = BankTransfer::where('status', 'posted')
            ->where('from_account_id', $dari)->where('to_account_id', $ke)
            ->where('amount', $isi['net'])
            ->whereBetween('date', [$tanggal->copy()->subDay()->toDateString(), $tanggal->copy()->addDay()->toDateString()])
            ->whereNotIn('id', MidtransPayout::whereNotNull('bank_transfer_id')->select('bank_transfer_id'))
            ->orderBy('id')->first();
        if ($sudah) {
            $baris->bank_transfer_id = $sudah->id;
            $baris->status = MidtransPayout::SUDAH_ADA;
            $baris->catatan = "Sudah tercatat sebagai {$sudah->number}.";
            $baris->save();

            return $baris;
        }

        try {
            DB::transaction(function () use ($baris, $isi, $tanggal, $dari, $ke) {
                $bt = $this->transfers->createDraft([
                    'date'            => $tanggal->toDateString(),
                    'from_account_id' => $dari,
                    'to_account_id'   => $ke,
                    'amount'          => $isi['net'],
                    'admin_fee'       => 0,
                    'fee_borne_by'    => 'source',
                    'reference'       => 'Pencairan Midtrans ' . $isi['payout_id'],
                    'notes'           => 'Dicatat otomatis dari email Midtrans "Payout Request"'
                        . ($isi['gross'] !== null ? ' (bruto Rp' . number_format($isi['gross'], 0, ',', '.')
                            . ', MDR Rp' . number_format((float) $isi['mdr'], 0, ',', '.') . ')' : '') . '.',
                ]);
                $this->transfers->post($bt);

                $baris->bank_transfer_id = $bt->id;
                $baris->status = MidtransPayout::DICATAT;
                $baris->catatan = "Dicatat sebagai {$bt->number}.";
                $baris->save();
            });
        } catch (\Throwable $e) {
            return $this->gagal($baris, 'Gagal membuat transfer: ' . $e->getMessage());
        }

        return $baris;
    }

    /**
     * Bank tujuan: dicocokkan dari nomor rekening di email ke daftar rekening di
     * Pengaturan → Pembayaran; kalau tak ketemu, pakai bank tujuan di Pengaturan → Midtrans.
     */
    private function akunTujuan(?string $rekening, MidtransSetting $s): ?int
    {
        if ($rekening) {
            foreach ((array) (PaymentSetting::first()?->bank_accounts ?? []) as $r) {
                if (preg_replace('/\D/', '', (string) ($r['account_number'] ?? '')) === $rekening && ! empty($r['cash_account_id'])) {
                    return (int) $r['cash_account_id'];
                }
            }
        }

        return $s->payout_bank_account_id ? (int) $s->payout_bank_account_id : null;
    }

    private function gagal(MidtransPayout $baris, string $alasan): MidtransPayout
    {
        $baru = ! $baris->exists || $baris->catatan !== $alasan;
        $baris->status = MidtransPayout::GAGAL;
        $baris->catatan = mb_substr($alasan, 0, 1000);
        $baris->save();

        if ($baru) {
            app(TelegramNotifier::class)->notifyOwners(
                "⚠️ <b>Pencairan Midtrans perlu dicek</b>\n"
                . 'Email ' . ($baris->email_at?->format('d/m/Y H:i') ?? '-')
                . ($baris->net_amount ? ', Rp' . number_format((float) $baris->net_amount, 0, ',', '.') : '') . "\n"
                . e($baris->catatan) . "\nCatat manual sebagai transfer Saldo Midtrans → bank bila perlu."
            );
        }

        return $baris;
    }

    private function selesai(MidtransSetting $s, bool $ok, string $pesan, array $hitung): array
    {
        $s->forceFill(['payout_cek_at' => now(), 'payout_hasil' => mb_substr($pesan, 0, 500)])->save();

        return ['ok' => $ok, 'pesan' => $pesan] + $hitung;
    }
}
