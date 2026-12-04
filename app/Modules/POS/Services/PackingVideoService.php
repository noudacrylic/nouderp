<?php

namespace App\Modules\POS\Services;

use App\Modules\Notifications\Services\TelegramNotifier;
use App\Modules\POS\Models\PackingCatatan;
use App\Modules\SDM\Models\NationalHoliday;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Video Packing dari HP (2 Des 2026). HP merekam sejak scan resi pertama sampai scan kedua dan
 * mengirim potongan ±4 detik BERURUTAN; server menyambung potongan ke satu berkas di NAS
 * (satu take utuh, tanpa suntingan — syarat banding Shopee).
 *
 * Urutan dijaga dengan nomor potongan: hanya potongan ke-`video_potong` yang ditulis; nomor lebih
 * kecil = kiriman ulang (diabaikan), lebih besar = ada yang hilang (ditolak, HP mengirim ulang).
 */
class PackingVideoService
{
    public function root(): string
    {
        $root = rtrim(str_replace('\\', '/', (string) config('packing.video_root')), '/');
        if (!config('galeri.wajib_mount') && !is_dir($root)) {
            @mkdir($root, 0775, true);
        }

        return $root;
    }

    /** Sama dengan penjaga Galeri: wajib benar-benar ter-mount bila GALERI_WAJIB_MOUNT. */
    public function tersambung(): bool
    {
        $root = $this->root();
        if (!is_dir($root)) return false;
        if (!config('galeri.wajib_mount')) return true;

        $a = @stat($root);
        $b = @stat(dirname($root));

        return $a && $b && $a['dev'] !== $b['dev'];
    }

    public function pathPenuh(PackingCatatan $c): ?string
    {
        return $c->video_path ? $this->root() . '/' . $c->video_path : null;
    }

    /**
     * Terima satu potongan.
     *
     * @return array{status: int, pesan: string, diterima: int}
     */
    public function terima(PackingCatatan $c, int $seq, string $isi, ?string $mime): array
    {
        if ($c->status === 'batal') {
            return ['status' => 410, 'pesan' => 'Catatan dibatalkan.', 'diterima' => (int) $c->video_potong];
        }
        if (!$this->tersambung()) {
            return ['status' => 503, 'pesan' => 'NAS tidak tersambung.', 'diterima' => (int) $c->video_potong];
        }
        if ($seq < $c->video_potong) {
            return ['status' => 200, 'pesan' => 'Sudah diterima.', 'diterima' => (int) $c->video_potong];
        }
        if ($seq > $c->video_potong) {
            return ['status' => 409, 'pesan' => 'Potongan sebelumnya belum diterima.', 'diterima' => (int) $c->video_potong];
        }

        if (!$c->video_path) {
            $c->video_mime = $this->mimeBersih($mime);
            $c->video_path = $this->namaBerkas($c);
            $c->video_status = 'merekam';
        }
        $penuh = $this->root() . '/' . $c->video_path;
        if (!is_dir(dirname($penuh))) @mkdir(dirname($penuh), 0775, true);

        if (@file_put_contents($penuh, $isi, FILE_APPEND | LOCK_EX) === false) {
            return ['status' => 503, 'pesan' => 'Gagal menulis ke NAS.', 'diterima' => (int) $c->video_potong];
        }

        $c->video_potong = $seq + 1;
        $c->video_bytes = (int) $c->video_bytes + strlen($isi);
        $c->save();

        return ['status' => 200, 'pesan' => 'OK', 'diterima' => (int) $c->video_potong];
    }

    /** HP selesai merekam: lengkap bila semua potongan sampai. */
    public function tutup(PackingCatatan $c, int $total): void
    {
        if (!$c->video_path) return;
        $c->update(['video_status' => $c->video_potong >= $total ? 'lengkap' : 'terputus']);
    }

    /** Salah scan → berkas video dibuang (bukan bukti paket apa pun). */
    public function hapus(PackingCatatan $c): void
    {
        $p = $this->pathPenuh($c);
        if ($p && is_file($p)) @unlink($p);
        if ($c->video_path) {
            $c->update(['video_path' => null, 'video_potong' => 0, 'video_bytes' => 0, 'video_status' => null]);
        }
    }

    /**
     * Buang video yang lewat masa simpan supaya NAS tidak penuh. Pesanan yang punya retur
     * (masih bisa dibutuhkan untuk banding/klaim) dilewati. Mount putus = tidak menyentuh apa pun.
     */
    public function sapu(): int
    {
        $hari = (int) config('packing.simpan_hari');
        if ($hari < 1 || !$this->tersambung()) return 0;

        $n = 0;
        PackingCatatan::whereNotNull('video_path')
            ->where('mulai_at', '<', now()->subDays($hari))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('sales_returns')
                ->whereColumn('sales_returns.sales_order_id', 'packing_catatan.sales_order_id')
                ->whereNotIn('sales_returns.status', ['cancelled', 'void']))
            ->orderBy('id')
            ->chunkById(200, function ($daftar) use (&$n) {
                foreach ($daftar as $c) {
                    $p = $this->pathPenuh($c);
                    if ($p && is_file($p)) @unlink($p);
                    $c->update(['video_path' => null, 'video_status' => 'dihapus']);
                    $n++;
                }
            });

        return $n;
    }

    public const KUNCI_PUTUS = 'packing.nas.putus_sejak';

    /**
     * Alarm Telegram "NAS packing putus" (3 Des 2026: server reboot saat NAS belum siap → mount
     * gagal permanen, video baru tak bisa masuk dan tak ada yang tahu). Dijalankan tiap 5 menit.
     * Putus di jam kerja → kabar sekali, diulang tiap `alarm_ulang_menit`; pulih → kabar sekali.
     * Di luar jam kerja tidak berbunyi (tak ada yang packing), tapi kabar pulih tetap dikirim.
     *
     * @return string 'aman' | 'putus' | 'dikabari' | 'pulih'
     */
    public function pantau(?CarbonInterface $kini = null): string
    {
        $kini ??= now();
        if (!config('galeri.wajib_mount')) return 'aman';   // dev/lokal: folder biasa, tak perlu dipantau

        $sejak = Cache::get(self::KUNCI_PUTUS);
        if ($this->tersambung()) {
            if (!$sejak) return 'aman';
            Cache::forget(self::KUNCI_PUTUS);
            Cache::forget(self::KUNCI_PUTUS . '.dikabari');
            $this->kabari('✅ <b>NAS video packing tersambung lagi.</b> Video dari HP kamera kembali masuk ke NAS.');

            return 'pulih';
        }

        if (!$sejak) Cache::forever(self::KUNCI_PUTUS, $kini->toIso8601String());
        if (!$this->jamKerja($kini)) return 'putus';

        $terakhir = Cache::get(self::KUNCI_PUTUS . '.dikabari');
        $ulang = max(15, (int) config('packing.alarm_ulang_menit', 120));
        if ($terakhir && Carbon::parse($terakhir)->diffInMinutes($kini) < $ulang) return 'putus';

        Cache::forever(self::KUNCI_PUTUS . '.dikabari', $kini->toIso8601String());
        $this->kabari('🚨 <b>NAS video packing PUTUS</b> sejak ' . Carbon::parse($sejak ?? $kini)->translatedFormat('j M H:i')
            . ".\nVideo dari HP kamera tertahan di HP dan tidak masuk NAS. Cek NAS 192.168.1.30 nyala, lalu di server:\n"
            . '<code>sudo systemctl restart mnt-nas-packing.automount</code>');

        return 'dikabari';
    }

    private function jamKerja(CarbonInterface $t): bool
    {
        if ($t->isSunday() || NationalHoliday::isLibur($t->toDateString())) return false;

        return $t->hour >= (int) config('crm.store_open_hour', 8) && $t->hour < (int) config('crm.store_close_hour', 16);
    }

    private function kabari(string $pesan): void
    {
        if (app(TelegramNotifier::class)->notifyApprovers($pesan) === 0) {
            Log::warning('[Packing] alarm NAS tidak terkirim ke Telegram', ['pesan' => strip_tags($pesan)]);
        }
    }

    private function mimeBersih(?string $mime): string
    {
        $m = strtolower(trim(explode(';', (string) $mime)[0]));

        return in_array($m, ['video/mp4', 'video/webm'], true) ? $m : 'video/webm';
    }

    /** packing/2026-12/02/2026-12-02_093012_M1_SP-2611ABC_JX123.mp4 */
    private function namaBerkas(PackingCatatan $c): string
    {
        $c->loadMissing('order:id,order_number');
        $t = $c->mulai_at ?? now();
        $bagian = array_filter([$t->format('Y-m-d_His'), 'M' . $c->meja, $c->order?->order_number, $c->resi]);
        $nama = collect($bagian)->map(fn ($b) => trim(preg_replace('/[^A-Za-z0-9_\-]+/', '-', (string) $b), '-'))->filter()->implode('_');

        return $t->format('Y-m') . '/' . $t->format('d') . '/' . Str::limit($nama, 150, '') . '_' . $c->id
            . ($c->video_mime === 'video/mp4' ? '.mp4' : '.webm');
    }
}
