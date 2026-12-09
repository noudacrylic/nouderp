<?php

namespace App\Modules\CRM\Services;

use App\Modules\Assistant\Services\ClaudeClient;
use App\Modules\CRM\Models\CrmConversation;
use App\Modules\CRM\Models\CrmMessage;
use App\Modules\Shipping\ShippingManager;
use Illuminate\Support\Facades\Log;

/**
 * "Isi dari alamat" di tab Ongkir CRM (permintaan owner 9 Des 2026).
 *
 * Pembeli mengetik alamat bebas ("Jl. Sunter Muara Baru, Kec. Tj. Priok, Jkt Utara");
 * kurir butuh id wilayah (kelurahan). Dua langkah, sengaja dipisah:
 *
 *  1. AI hanya MEMBACA: memecah alamat jadi kelurahan / kecamatan / kota / provinsi /
 *     kode pos, termasuk singkatan ("Tj. Priok", "Jkt Utara"). Ia tidak memilih id —
 *     id yang dikarang AI tidak bisa diperiksa siapa pun.
 *  2. Sistem MENCARI di penyedia kurir yang sama dengan kotak pencarian manual, lalu
 *     memilih hasil dengan skor kecocokan tertinggi. Admin tetap melihat labelnya.
 */
class WilayahDariAlamatService
{
    private const PESAN_CHAT = 20;

    public function __construct(
        private ClaudeClient $claude,
        private ShippingManager $kurir,
    ) {
    }

    /**
     * @return array{ok: bool, pesan?: string, alamat?: string, area?: array}
     */
    public function cari(CrmConversation $chat, ?string $alamat, ?string $provider): array
    {
        $alamat = trim((string) $alamat);

        if (! $this->claude->enabled()) {
            return ['ok' => false, 'pesan' => 'AI belum aktif (Pengaturan → Integrasi → Claude AI).'];
        }

        $penyedia = $this->kurir->provider($provider ?: ($this->kurir->defaultProviderKey() ?? ''));
        if (! $penyedia) {
            return ['ok' => false, 'pesan' => 'Penyedia kurir untuk pencarian wilayah belum aktif.'];
        }

        $bagian = $this->pecah($alamat, $alamat === '' ? $this->chatTerakhir($chat) : '');
        if (! $bagian) {
            return ['ok' => false, 'pesan' => 'AI gagal membaca alamat — coba lagi, atau cari wilayah manual.'];
        }
        if (empty($bagian['ditemukan'])) {
            return ['ok' => false, 'pesan' => $alamat === ''
                ? 'Alamat belum ditemukan di chat. Isi Alamat Lengkap di tab Pesanan dulu.'
                : 'Alamat terlalu umum — kecamatan / kota tidak terbaca.'];
        }

        $kandidat = [];
        foreach ($this->kataCari($bagian) as $q) {
            $hasil = $penyedia->searchAreas($q);
            if (! ($hasil['success'] ?? false)) {
                continue;
            }
            foreach ((array) ($hasil['areas'] ?? []) as $a) {
                if (! empty($a['id'])) {
                    $kandidat[(string) $a['id']] = $a;
                }
            }
            if ($this->terbaik($kandidat, $bagian)[1] >= 8) {
                break; // kelurahan + kecamatan (+ kota/kode pos) sudah cocok — tak perlu cari lagi
            }
        }

        [$area, $skor] = $this->terbaik($kandidat, $bagian);
        if (! $area || $skor < 3) {
            return ['ok' => false, 'alamat' => $bagian['alamat'] ?? $alamat,
                'pesan' => 'Wilayah "' . $this->ringkas($bagian) . '" tidak ditemukan di daftar kurir — cari manual.'];
        }

        return [
            'ok'     => true,
            'alamat' => (string) ($bagian['alamat'] ?? $alamat),
            'yakin'  => $skor >= 8,
            'area'   => [
                'id'          => (string) $area['id'],
                'name'        => (string) ($area['name'] ?? ''),
                'postal_code' => $area['postal_code'] ?? null,
                'province'    => $area['province'] ?? null,
                'city'        => $area['city'] ?? null,
                'district'    => $area['district'] ?? null,
            ],
        ];
    }

    /** Pesan terakhir chat (dua arah) — admin sering menempel alamat dari pembeli. */
    private function chatTerakhir(CrmConversation $chat): string
    {
        return CrmMessage::where('conversation_id', $chat->id)
            ->whereNotNull('content')->where('content', '!=', '')
            ->latest('id')->limit(self::PESAN_CHAT)->get(['direction', 'content'])
            ->reverse()
            ->map(fn ($m) => ($m->direction === CrmMessage::MASUK ? 'Pembeli: ' : 'Toko: ') . mb_substr($m->content, 0, 500))
            ->implode("\n");
    }

    /** @return array<string, mixed>|null */
    private function pecah(string $alamat, string $chat): ?array
    {
        $isi = $alamat !== ''
            ? "Alamat:\n" . $alamat
            : "Percakapan (ambil alamat PENGIRIMAN terbaru yang disebut):\n" . $chat;

        $r = $this->claude->messages([
            'model'      => (string) config('services.anthropic.model_wilayah', 'claude-haiku-5-5'),
            // Haiku berpikir dulu secara bawaan, dan pikirannya memakan jatah yang sama:
            // dengan 400 token jatahnya habis sebelum JSON ditulis (galat 9 Des 2026).
            'max_tokens'    => 4000,
            'output_config' => ['effort' => 'low'],
            'system'     => "Kamu membaca alamat pengiriman Indonesia. Pecah ke komponen wilayah resmi, perluas singkatan "
                . "(Tj. = Tanjung, Jkt = Jakarta, Smg = Semarang, Kab. = Kabupaten, Kec. = Kecamatan, Kel./Ds. = Kelurahan/Desa). "
                . "Isi kecamatan/kota dari pengetahuanmu bila jelas dari kelurahan atau nama jalan terkenal; jangan mengarang bila ragu (null). "
                . "Jawab HANYA JSON: {\"ditemukan\":true|false,\"alamat\":\"alamat lengkap seperti ditulis\",\"kelurahan\":...,\"kecamatan\":...,"
                . "\"kota\":\"nama kota/kabupaten tanpa awalan\",\"provinsi\":...,\"kode_pos\":\"5 digit\"|null}. kode_pos HANYA bila tertulis di alamat — jangan ditebak. "
                . "ditemukan=false bila tidak ada alamat atau kecamatan dan kota sama-sama tak terbaca.",
            'messages'   => [['role' => 'user', 'content' => $isi]],
        ], 30);

        if (isset($r['_error'])) {
            Log::warning('Wilayah dari alamat: AI gagal', ['error' => $r['_error']]);

            return null;
        }

        $teks = collect($r['content'] ?? [])->where('type', 'text')->pluck('text')->implode("\n");
        $a = strpos($teks, '{');
        $b = strrpos($teks, '}');
        $json = ($a !== false && $b > $a) ? json_decode(substr($teks, $a, $b - $a + 1), true) : null;

        if (! is_array($json)) {
            Log::warning('Wilayah dari alamat: jawaban AI tak terbaca', [
                'stop' => $r['stop_reason'] ?? null, 'teks' => mb_substr($teks, 0, 500),
            ]);

            return null;
        }

        return $json;
    }

    /** Urutan kata cari: kelurahan paling tajam, lalu kecamatan, lalu kode pos. */
    private function kataCari(array $b): array
    {
        return array_values(array_unique(array_filter([
            $b['kelurahan'] ?? null,
            $b['kecamatan'] ?? null,
            $b['kode_pos'] ?? null,
        ], fn ($v) => is_string($v) && mb_strlen(trim($v)) >= 3)));
    }

    /** @return array{0: ?array, 1: int} area dengan skor tertinggi */
    private function terbaik(array $kandidat, array $b): array
    {
        $terbaik = null;
        $skorMaks = 0;

        foreach ($kandidat as $a) {
            $skor = 0;
            if ($this->sama($a['subdistrict'] ?? $this->bagianNama($a, 0), $b['kelurahan'] ?? null)) $skor += 4;
            if ($this->sama($a['district'] ?? $this->bagianNama($a, 1), $b['kecamatan'] ?? null)) $skor += 4;
            if ($this->sama($a['city'] ?? $this->bagianNama($a, 2), $b['kota'] ?? null)) $skor += 2;
            if (! empty($b['kode_pos']) && (string) ($a['postal_code'] ?? '') === (string) $b['kode_pos']) $skor += 3;

            if ($skor > $skorMaks) {
                [$terbaik, $skorMaks] = [$a, $skor];
            }
        }

        return [$terbaik, $skorMaks];
    }

    /** Nama area berbentuk "Kelurahan, Kecamatan, KOTA, PROVINSI. 12345". */
    private function bagianNama(array $a, int $i): ?string
    {
        $bagian = explode(',', preg_replace('/\.\s*\d{5}\s*$/', '', (string) ($a['name'] ?? '')));

        return isset($bagian[$i]) ? trim($bagian[$i]) : null;
    }

    private function sama(?string $x, ?string $y): bool
    {
        $x = $this->normal($x);
        $y = $this->normal($y);

        return $x !== '' && $y !== '' && ($x === $y || str_contains($x, $y) || str_contains($y, $x));
    }

    private function normal(?string $s): string
    {
        $s = mb_strtolower(trim((string) $s));
        $s = preg_replace('/\b(kota adm\.?|kota administrasi|kabupaten|kab\.?|kota|kecamatan|kec\.?|kelurahan|kel\.?|desa|ds\.?)\s*/u', '', $s);

        return preg_replace('/[^a-z0-9]/u', '', $s);
    }

    private function ringkas(array $b): string
    {
        return collect([$b['kelurahan'] ?? null, $b['kecamatan'] ?? null, $b['kota'] ?? null])
            ->filter()->implode(', ');
    }
}
