<?php

namespace App\Modules\CRM\Services;

use App\Models\CrmSetting;
use App\Modules\Assistant\Services\ClaudeClient;
use App\Modules\CRM\Agents\AgenPrompt;
use App\Modules\CRM\Models\CrmAgent;
use App\Modules\CRM\Models\CrmConversation;
use App\Modules\CRM\Models\CrmFollowup;
use App\Modules\CRM\Models\CrmMessage;
use App\Modules\Notifications\Services\TelegramNotifier;
use Illuminate\Support\Facades\Log;

/**
 * Follow-up penawaran oleh AI dari nomor utama WhatsApp (keputusan owner 7 Des 2026).
 *
 * Siapa: chat WA yang baru dilepas ke AI (LepasKeAiService — sepi 3 hari, pesan terakhir dari
 * toko, tanpa pesanan berjalan) dan menurut penilaian AI SUDAH MENDAPAT HARGA dari toko tetapi
 * tak dilanjutkan pembeli. Tidak dikirim bila pembeli sudah menyatakan tidak cocok/tidak jadi,
 * atau TOKO yang menolak (belum bisa membuat, jumlah terlalu kecil). Shopee tidak ikut.
 *
 * Risiko nomor tidak resmi (diukur 7 Des 2026) dijaga dengan:
 *  - hanya ke pembeli yang lebih dulu menghubungi kita (bukan orang asing), SATU pesan pendek
 *    tanpa link & tanpa emoji; follow-up ke-2 (hari ke-7) disiapkan tapi mati bawaannya;
 *  - maks MAKS_PER_HARI pesan sehari, Senin–Sabtu JAM_MULAI–JAM_SELESAI, jeda acak 5–15 menit;
 *  - rem: satu kiriman gagal (mis. kode 463 = WhatsApp membatasi kiriman) menghentikan semua
 *    follow-up 48 jam + alarm Telegram — TANPA restart sesi (anjuran WAHA);
 *  - mode BAYANGAN (bawaan): AI menilai & menyusun pesan, tidak mengirim apa pun.
 *
 * Dijalankan penjadwal tiap 5 menit (crm:followup).
 */
class FollowupService
{
    public const MAKS_PER_HARI = 5;
    public const JAM_MULAI     = 9;
    public const JAM_SELESAI   = 15;
    public const JEDA_MENIT    = [5, 15];
    public const REM_JAM       = 48;
    public const HARI_KE2      = 7;     // dihitung dari saat dilepas (hari ke-3) → 4 hari setelah ke-1
    public const MAKS_PERCOBAAN = 3;
    private const NILAI_PER_JALAN = 10;
    private const RIWAYAT_PESAN   = 40;

    public const MODE_BAYANGAN = 'bayangan';
    public const MODE_OTOMATIS = 'otomatis';

    public function __construct(
        private ClaudeClient $claude,
        private LabelPesananService $pesanan,
        private TelegramNotifier $telegram,
    ) {}

    /* ---------------------------------------------------------------- pengaturan */

    public function setelan(): CrmSetting
    {
        return CrmSetting::for('followup');
    }

    public function aktif(): bool
    {
        return (bool) $this->setelan()->is_enabled;
    }

    public function mode(): string
    {
        return ($this->setelan()->config['mode'] ?? null) === self::MODE_OTOMATIS ? self::MODE_OTOMATIS : self::MODE_BAYANGAN;
    }

    public function ke2Aktif(): bool
    {
        return (bool) ($this->setelan()->config['ke2'] ?? false);
    }

    public function remSampai(): ?\Illuminate\Support\Carbon
    {
        $rem = $this->setelan()->config['rem_sampai'] ?? null;
        $t = $rem ? \Illuminate\Support\Carbon::parse($rem) : null;

        return $t && $t->isFuture() ? $t : null;
    }

    private function simpanConfig(array $ubah): void
    {
        $s = $this->setelan();
        $s->config = array_merge($s->config ?? [], $ubah);
        $s->save();
    }

    /* ------------------------------------------------------------------- antrean */

    /** Dipanggil LepasKeAiService saat chat dilepas: hanya WhatsApp nomor utama. */
    public function jadwalkan(CrmConversation $c): void
    {
        if (! $this->aktif() || $c->channel !== CrmConversation::KANAL_CERMIN
            || CrmFollowup::where('conversation_id', $c->id)->whereIn('status', [CrmFollowup::ANTRE, CrmFollowup::SIAP])->exists()) {
            return;
        }

        CrmFollowup::create(['conversation_id' => $c->id, 'ke' => 1, 'status' => CrmFollowup::ANTRE, 'jadwal_at' => now()]);
    }

    /** @return array{dinilai:int, dikirim:int} */
    public function jalankan(): array
    {
        if (! $this->aktif()) {
            return ['dinilai' => 0, 'dikirim' => 0];
        }

        $dinilai = 0;
        CrmFollowup::where('status', CrmFollowup::ANTRE)->where('jadwal_at', '<=', now())
            ->orderBy('jadwal_at')->limit(self::NILAI_PER_JALAN)->get()
            ->each(function (CrmFollowup $f) use (&$dinilai) {
                $this->nilai($f);
                $dinilai++;
            });

        return ['dinilai' => $dinilai, 'dikirim' => $this->kirimSatu() ? 1 : 0];
    }

    /* -------------------------------------------------------------------- nilai */

    private function nilai(CrmFollowup $f): void
    {
        $c = $f->conversation;
        if ($batal = $this->alasanBatal($f, $c)) {
            $f->update(['status' => CrmFollowup::BATAL, 'alasan' => $batal]);

            return;
        }

        $hasil = $this->tanyaAi($f, $c);
        if ($hasil === null) {
            $f->percobaan++;
            $f->status = $f->percobaan >= self::MAKS_PERCOBAAN ? CrmFollowup::DILEWATI : CrmFollowup::ANTRE;
            $f->alasan = 'Penilaian AI gagal' . ($f->status === CrmFollowup::DILEWATI ? ' ' . self::MAKS_PERCOBAAN . '×' : '') . '.';
            $f->save();

            return;
        }

        $teks = $this->rapikanTeks((string) ($hasil['teks'] ?? ''));
        if (! ($hasil['layak'] ?? false) || $teks === '') {
            $f->update(['status' => CrmFollowup::DILEWATI, 'alasan' => mb_substr(trim((string) ($hasil['alasan'] ?? '')), 0, 255) ?: null]);

            return;
        }

        $f->update([
            'status' => $this->mode() === self::MODE_OTOMATIS ? CrmFollowup::SIAP : CrmFollowup::BAYANGAN,
            'teks'   => $teks,
            'alasan' => mb_substr(trim((string) ($hasil['alasan'] ?? '')), 0, 255) ?: null,
        ]);
    }

    /** Tanpa link & tanpa emoji, apa pun yang ditulis AI. */
    private function rapikanTeks(string $t): string
    {
        $t = preg_replace('~https?://\S+|www\.\S+~iu', '', $t);
        $t = preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{FE0F}]/u', '', $t);

        return trim(preg_replace('/[ \t]+/u', ' ', $t));
    }

    /** @return array{layak: bool, alasan: string, teks: string}|null */
    private function tanyaAi(CrmFollowup $f, CrmConversation $c): ?array
    {
        if (! $this->claude->enabled()) {
            return null;
        }

        $agen = CrmAgent::where('kode', CrmAgent::CS_WHATSAPP)->first();
        if (! $agen) {
            return null;
        }

        $resp = $this->claude->messages([
            'model'       => $agen->modelDipakai(),
            'max_tokens'  => 400,
            'system'      => self::instruksi($f->ke),
            'tools'       => [self::skemaAlat()],
            'tool_choice' => ['type' => 'tool', 'name' => 'nilai_followup'],
            'messages'    => [['role' => 'user', 'content' => $this->transkrip($c)]],
        ]);

        if (isset($resp['_error'])) {
            Log::warning('[CRM] penilaian follow-up gagal', ['followup' => $f->id, 'galat' => $resp['_error']]);

            return null;
        }

        $alat = collect((array) ($resp['content'] ?? []))->first(fn ($b) => ($b['type'] ?? null) === 'tool_use' && ($b['name'] ?? null) === 'nilai_followup');

        return $alat ? (array) ($alat['input'] ?? []) : null;
    }

    public static function instruksi(int $ke = 1): string
    {
        $kedua = $ke >= 2
            ? "\n\nIni follow-up KEDUA: follow-up pertama sudah dikirim dan tidak dibalas. Tulis kalimat yang berbeda dan lebih ringan, mis. menawarkan bantuan bila masih butuh. Bila follow-up pertama terasa sudah cukup, nilai tidak layak."
            : '';

        return <<<TXT
Kamu menilai satu chat WhatsApp toko akrilik Noud Acrylic yang sudah sepi 3 hari setelah toko membalas. Putuskan apakah pembeli layak dikirimi SATU pesan follow-up supaya jadi memesan, lalu panggil nilai_followup.

LAYAK hanya bila SEMUA terpenuhi:
- toko SUDAH memberi harga (nominal rupiah) untuk barang yang ditanyakan pembeli;
- barang dan jumlah/ukurannya jelas dari obrolan;
- pembeli belum memesan dan belum menutup pembicaraan.

TIDAK LAYAK bila salah satu:
- toko belum memberi harga (masih tanya ukuran, gambar, jumlah, dsb.);
- pembeli sudah menyatakan tidak cocok / tidak jadi / kemahalan / sudah beli di tempat lain / nanti saja kalau butuh / minta tidak dihubungi;
- TOKO yang menolak atau tidak bisa melayani: belum bisa membuat, jumlah terlalu kecil (di bawah minimal order), tidak melayani potongan lembaran, dsb.;
- pembicaraan sudah selesai (sudah order, sudah bayar, terima kasih penutup setelah transaksi);
- bukan pelanggan (kurir, pemasok, OTP, promo, spam) atau urusan komplain/retur.
Ragu = tidak layak.

Teks follow-up (hanya bila layak): gaya admin yang mengetik di HP — satu kalimat pendek, huruf kecil, sapa "kak", sebut barang dan jumlah/ukuran yang dibahas, tanyakan apakah jadi diproses. Contoh: "kak, untuk box mahar 30x40 yang 10 pcs kemarin jadi diproses?". DILARANG: link, emoji, menyebut atau mengubah harga, menawarkan diskon/promo, kata "follow up", "pengingat", atau "sekadar mengingatkan".{$kedua}
TXT;
    }

    private static function skemaAlat(): array
    {
        return [
            'name'         => 'nilai_followup',
            'description'  => 'Hasil penilaian: layak dikirimi follow-up atau tidak, alasannya, dan teks follow-up bila layak.',
            'input_schema' => [
                'type'       => 'object',
                'properties' => [
                    'layak'  => ['type' => 'boolean', 'description' => 'true hanya bila semua syarat LAYAK terpenuhi.'],
                    'alasan' => ['type' => 'string', 'description' => 'Satu kalimat untuk admin: kenapa layak / tidak.'],
                    'teks'   => ['type' => 'string', 'description' => 'Teks follow-up untuk pembeli; kosong bila tidak layak.'],
                ],
                'required'   => ['layak', 'alasan', 'teks'],
            ],
        ];
    }

    private function transkrip(CrmConversation $c): string
    {
        $baris = $c->messages()->with('attachments')->latest('id')->limit(self::RIWAYAT_PESAN)->get()->reverse()
            ->map(function (CrmMessage $m) {
                $isi = trim((string) $m->content);
                if ($isi === '' && $m->attachments->isNotEmpty()) {
                    $isi = '[mengirim ' . $m->attachments->count() . ' lampiran]';
                }

                return $isi === '' ? null
                    : '[' . optional($m->sent_at)->format('d/m H:i') . '] ' . ($m->isInbound() ? 'Pembeli' : 'Toko') . ': ' . $isi;
            })->filter()->implode("\n");

        return "Hari ini: " . now()->translatedFormat('l, d M Y') . "\nRiwayat chat (lama → baru):\n" . $baris;
    }

    /* --------------------------------------------------------------------- kirim */

    public function dalamJamKirim(): bool
    {
        $jam = (int) now()->format('G');

        return ! AgenPrompt::diLuarJamKerja() && $jam >= self::JAM_MULAI && $jam < self::JAM_SELESAI;
    }

    public function terkirimHariIni(): int
    {
        return CrmFollowup::where('status', CrmFollowup::TERKIRIM)->where('dikirim_at', '>=', today())->count();
    }

    private function kirimSatu(): bool
    {
        if ($this->mode() !== self::MODE_OTOMATIS || $this->remSampai() || ! $this->dalamJamKirim()
            || $this->terkirimHariIni() >= self::MAKS_PER_HARI) {
            return false;
        }

        $berikut = $this->setelan()->config['kirim_berikut_at'] ?? null;
        if ($berikut && \Illuminate\Support\Carbon::parse($berikut)->isFuture()) {
            return false;
        }

        $f = CrmFollowup::where('status', CrmFollowup::SIAP)->where('jadwal_at', '<=', now())->orderBy('jadwal_at')->first();
        if (! $f) {
            return false;
        }

        $c = $f->conversation;
        if ($batal = $this->alasanBatal($f, $c)) {
            $f->update(['status' => CrmFollowup::BATAL, 'alasan' => $batal]);

            return false;
        }

        $status = $c->status;
        $tutup  = $c->closed_at;
        $hasil  = app(CrmReplyService::class)->balas($c, (string) $f->teks);

        if (! ($hasil['success'] ?? false)) {
            $galat = (string) ($hasil['error'] ?? '?');
            $f->update(['status' => CrmFollowup::GAGAL, 'alasan' => mb_substr('Kirim gagal: ' . $galat, 0, 255)]);
            $this->rem($galat, $c);

            return false;
        }

        $hasil['message']?->update(['source' => CrmMessage::SOURCE_AI]);
        // Follow-up tidak membuka chat: tetap Close sampai pembeli membalas (lalu AI yang menangani).
        $c->refresh()->forceFill(['status' => $status, 'closed_at' => $tutup])->save();

        $f->update(['status' => CrmFollowup::TERKIRIM, 'dikirim_at' => now(), 'message_id' => $hasil['message']?->id]);
        $this->simpanConfig(['kirim_berikut_at' => now()->addMinutes(random_int(...self::JEDA_MENIT))->toIso8601String()]);

        if ($f->ke === 1 && $this->ke2Aktif()) {
            CrmFollowup::create(['conversation_id' => $c->id, 'ke' => 2, 'status' => CrmFollowup::ANTRE,
                'jadwal_at' => now()->addDays(self::HARI_KE2 - CrmConversation::HARI_LEPAS_KE_AI)]);
        }

        return true;
    }

    /** Satu kiriman gagal: semua follow-up berhenti 48 jam + alarm. Sesi WAHA TIDAK direstart. */
    private function rem(string $galat, CrmConversation $c): void
    {
        $sampai = now()->addHours(self::REM_JAM);
        $this->simpanConfig(['rem_sampai' => $sampai->toIso8601String()]);

        try {
            $this->telegram->notifyApprovers(
                "⚠️ Follow-up AI DIHENTIKAN sampai " . $sampai->translatedFormat('d M H:i') . ".\n"
                . "Kiriman ke chat #{$c->id} gagal: {$galat}\n"
                . "Bila galatnya kode 463, WhatsApp sedang membatasi nomor utama — JANGAN restart/logout sesi WAHA, tunggu pulih sendiri."
            );
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Null = boleh lanjut; selain itu alasan follow-up dibatalkan. */
    private function alasanBatal(CrmFollowup $f, ?CrmConversation $c): ?string
    {
        if (! $c || $c->channel !== CrmConversation::KANAL_CERMIN) {
            return 'Chat tidak ada / bukan WhatsApp nomor utama.';
        }
        if ($c->owner_user_id) {
            return 'Chat sudah dipegang admin.';
        }
        if ($c->is_distributor || $c->queue_state === 'bukan_costumer') {
            return 'Distributor / bukan pelanggan.';
        }
        if ($c->customer?->wa_opt_out_at) {
            return 'Pelanggan menolak dikirimi pesan.';
        }
        // Pembeli sudah menulis lagi sejak follow-up dijadwalkan → AI menanganinya lewat jalur biasa.
        if ($c->messages()->where('direction', CrmMessage::MASUK)->where('sent_at', '>', $f->created_at)->exists()) {
            return 'Pembeli sudah menulis lagi.';
        }
        if ($this->pesanan->adaPesananBerjalan($c)) {
            return 'Sudah ada pesanan berjalan.';
        }

        return null;
    }
}
