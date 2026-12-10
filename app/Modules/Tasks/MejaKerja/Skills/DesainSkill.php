<?php

namespace App\Modules\Tasks\MejaKerja\Skills;

use App\Models\User;
use App\Modules\CRM\Services\ChatPesananService;
use App\Modules\POS\Services\FulfillmentReadinessService;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Tasks\MejaKerja\Contracts\JadiSkillManajer;
use App\Modules\Tasks\MejaKerja\Contracts\PunyaJawaban;
use App\Modules\Tasks\MejaKerja\Contracts\SkillAdmin;
use App\Modules\Tasks\MejaKerja\Models\MejaKerjaSkill;
use App\Modules\Tasks\Models\Task;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Desain pesanan: tiap SO berisi produk yang PASTI butuh desain → satu task desain. Daftar
 * produknya = pola SKU yang diatur admin di halaman Pengaturan skill (bawaan: semua KS & BC,
 * NM cetak, FF cetak foto). ±12–16 per hari (data Jul–Okt 2026), 97% marketplace.
 *
 * Tahap kartu (16 Nov 2026): Desain disetujui pembeli → Print & tempel stiker → Foto (hanya
 * barang wajib foto: KS, BC — lihat TahapFoto) → selesai. Otomatis selesai bila pesanan sudah
 * dikirim, batal bila SO di-void.
 *
 * Varian "Termasuk Print" TH/AF (SKU *-PRT, keputusan owner 10 Des 2026): desain WAJIB file final
 * dari pembeli — kami tidak mendesain/menerima request. Pesanan yang barang desainnya semua -PRT
 * jadi kartu "File cetak": sapaan minta file siap cetak, tahap pertama "File diterima". Pesanan
 * campur (mis. NM + TH-PRT) tetap alur desain biasa karena tetap ada yang harus didesain.
 */
class DesainSkill implements SkillAdmin, PunyaJawaban
{
    use JadiSkillManajer, TahapFoto;

    /** Pola SKU (LIKE) bawaan sebelum admin mengubahnya. */
    public const POLA_SKU = ['KS-%', 'BC-%', 'NM-%TXT', 'FF-%Foto%', 'TH-%-PRT', 'AF-%-PRT'];

    /** Akhiran SKU varian print dengan desain final dari pembeli (tanpa jasa desain). */
    public const AKHIRAN_FILE_PEMBELI = '-PRT';

    /** Teks pembuka bawaan "Mulai Chat Shopee" (dikirim setelah kartu pesanan; admin bisa mengubah sebelum kirim). */
    public const SAPAAN = 'Halo kak, terima kasih sudah order di Noud Acrylic 🙏 Untuk desain pesanannya mau dibuat seperti apa kak? Boleh kirim logo/tulisan/contoh gambar yang diinginkan ya.';

    /** Sapaan pesanan "Termasuk Print" (-PRT): minta file final, bukan menawarkan desain. */
    public const SAPAAN_FILE = 'Halo kak, terima kasih sudah order di Noud Acrylic 🙏 Untuk varian Termasuk Print, mohon kirim file desain final yang siap cetak ya kak (PDF/JPG/PNG resolusi tinggi, sesuai ukuran pesanan). Kami cetak sesuai file tanpa perubahan desain.';

    public function key(): string { return 'desain'; }

    public function label(): string { return 'Desain pesanan'; }

    public function deskripsi(): string
    {
        return 'Pesanan berisi produk yang butuh desain (daftarnya di Pengaturan: Kotak Saran, Box Charger, Nama Meja cetak, Frame Foto cetak, Tent Holder/Frame Poster termasuk print, …) → task desain dengan tombol ke chat pembeli. Varian -PRT: minta file final dari pembeli.';
    }

    /** @return string[] pola SKU (LIKE) yang berlaku sekarang */
    public function polaSku(): array
    {
        $opsi = MejaKerjaSkill::where('skill', $this->key())->value('opsi');
        $opsi = is_string($opsi) ? json_decode($opsi, true) : $opsi;
        return $opsi['pola_sku'] ?? self::POLA_SKU;
    }

    /** Data skill ini (daftar produk butuh desain) — ditautkan dari halaman pengaturan skill. */
    public function urlDataPengaturan(string $kode): string
    {
        return route('karyawan-virtual.admin.produk-desain', $kode);
    }

    public function peranBawaan(): string { return 'desain'; }

    public function bobotBawaan(): int { return 8; }

    public function slaMenitBawaan(): int { return 120; }

    public function tersedia(): bool { return true; }

    /** Mendesain punya masa kerja nyata → kartu ber-Mulai (lihat MejaKerjaService::butuhMulai). */
    public function butuhMulai(): bool { return true; }

    public function pindai(Carbon $sejak): iterable
    {
        $pola = $this->polaSku();
        if (!$pola) return;

        $rows = DB::table('sales_orders as s')
            ->join('sales_order_items as i', 'i.sales_order_id', '=', 's.id')
            ->join('products as p', 'p.id', '=', 'i.product_id')
            ->where('s.status', 'confirmed')
            // Diserahkan owner ke "Desain gambar" → kartunya dari DesainGambarSkill, jangan dobel.
            ->where('s.desain_gambar', false)
            ->where('s.created_at', '>=', $sejak)
            ->where(fn ($w) => collect($pola)->each(fn ($p) => $w->orWhere('p.sku', 'like', $p)))
            ->whereNotExists(fn ($q) => $q->from('sales_deliveries as d')->whereColumn('d.sales_order_id', 's.id')->where('d.status', 'posted'))
            ->select('s.id', 's.order_number', 's.customer_po_number', 's.notes', 's.created_at', 'p.sku', 'i.qty')
            ->orderBy('s.id')
            ->get()
            ->groupBy('id');

        foreach ($rows as $soId => $baris) {
            $so = $baris->first();
            $barang = $baris->map(fn ($b) => ($b->qty + 0) . '× ' . $b->sku)->implode(', ');
            $chat = DB::table('crm_pesanan_chat')->where('sales_order_id', $soId)->value('conversation_id');
            $filePembeli = self::semuaFilePembeli($baris->pluck('sku')->all());

            yield [
                'kunci'         => "desain:so:$soId",
                'judul'         => ($filePembeli ? 'File cetak' : 'Desain') . " {$so->order_number} — " . $baris->pluck('sku')->unique()->implode(', '),
                'deskripsi'     => trim("Barang: $barang" . ($so->notes ? "\nCatatan pembeli: {$so->notes}" : '')),
                'taskable_type' => SalesOrder::class,
                'taskable_id'   => (int) $soId,
                'meta'          => array_filter([
                    'order_number' => $so->order_number,
                    'no_marketplace' => $so->customer_po_number,
                    'crm_conversation_id' => $chat ? (int) $chat : null,
                    'batas_kirim' => true,
                    'file_pembeli' => $filePembeli ?: null,
                ]),
                'dibuat_at'     => Carbon::parse($so->created_at),
                // Target = batas kirim kartu Pemrosesan Pesanan; kosong → SLA skill.
                'tenggat_at'    => $this->batasKirim((int) $soId),
            ];
        }
    }

    /** Semua SKU desain pesanan ini varian -PRT → cukup minta file final dari pembeli. */
    public static function semuaFilePembeli(array $skus): bool
    {
        return $skus !== [] && collect($skus)->every(
            fn ($s) => str_ends_with(strtoupper((string) $s), self::AKHIRAN_FILE_PEMBELI)
        );
    }

    private function filePembeli(Task $task): bool
    {
        return !empty(($task->meta ?? [])['file_pembeli']);
    }

    /**
     * Target kartu ikut batas kirim Pemrosesan Pesanan (rumus yang sama). Batas kirim bisa
     * bergeser — mis. due date Shopee masuk belakangan, atau pesanan baru dibayar — jadi kartu
     * yang sudah ada ikut dibetulkan.
     */
    public function perbarui(Task $task): ?array
    {
        $batas = $this->batasKirim((int) $task->taskable_id);
        if (!$batas || $task->tenggat_at?->equalTo($batas)) return null;

        return [
            'status'     => null,
            'catatan'    => 'Target ikut batas kirim: ' . $batas->format('d/m H:i'),
            'meta'       => array_merge($task->meta ?? [], ['batas_kirim' => true]),
            'tenggat_at' => $batas,
        ];
    }

    private function batasKirim(int $soId): ?Carbon
    {
        $so = SalesOrder::with('items.product')->find($soId);
        if (!$so) return null;

        $d = app(FulfillmentReadinessService::class)->batasKirim(collect([$so]))[$soId]['deadline'] ?? null;

        if (!$d) return null;
        $d = Carbon::parse($d);

        // Non-marketplace: batas kirim berupa tanggal saja (00:00) = paling lambat hari itu.
        return $d->format('H:i:s') === '00:00:00' ? $d->endOfDay()->startOfMinute() : $d;
    }

    public function keadaan(Task $task): ?array
    {
        $so = DB::table('sales_orders')->where('id', $task->taskable_id)->first(['status', 'desain_gambar']);
        if (!$so || $so->status === 'void') return ['cancelled', 'Pesanan dibatalkan.'];
        if ($so->desain_gambar) return ['cancelled', 'Diserahkan ke Desain gambar (kartu terpisah).'];
        if (DB::table('sales_deliveries')->where('sales_order_id', $task->taskable_id)->where('status', 'posted')->exists()) {
            return ['done', $this->tahap($task) === 'foto' ? 'Otomatis: pesanan dikirim sebelum difoto.' : 'Otomatis: pesanan sudah dikirim.'];
        }
        return null;
    }

    /** Tombol per tahap. Kartu yang belum dimulai belum punya jawaban (Mulai dulu). */
    public function jawaban(Task $task): array
    {
        if ($task->status === 'open') return [];

        return match ($this->tahap($task)) {
            'cetak' => [['kunci' => 'cetak-ok', 'label' => $this->filePembeli($task) ? '✓ Print & pasang selesai' : '✓ Print & tempel selesai', 'utama' => true]],
            'foto'  => $this->jawabanFoto(),
            default => [['kunci' => 'desain-ok', 'label' => $this->filePembeli($task) ? '✓ File diterima' : '✓ Desain disetujui', 'utama' => true]],
        };
    }

    public function jawab(Task $task, string $kunci, User $u): string
    {
        $no = ($task->meta ?? [])['order_number'] ?? 'Pesanan';

        if ($kunci === 'desain-ok') {
            $this->keTahap($task, 'cetak');
            return $this->filePembeli($task)
                ? "$no: file dari pembeli diterima — lanjut print & pasang."
                : "$no: desain disetujui — lanjut print & tempel stiker.";
        }
        if ($kunci === 'cetak-ok') {
            if ($this->filePembeli($task)) {
                return $this->lanjutKeFotoAtauSelesai($task, $u, (int) $task->taskable_id, 'File diterima, print & pasang selesai')
                    ? "$no: print & pasang selesai — tinggal foto produknya."
                    : "$no: selesai.";
            }
            return $this->lanjutKeFotoAtauSelesai($task, $u, (int) $task->taskable_id, 'Desain, print & tempel selesai')
                ? "$no: print & tempel selesai — tinggal foto produknya."
                : "$no: selesai.";
        }

        return $this->jawabFoto($task, $kunci, $u, (int) $task->taskable_id)
            ?? throw new \RuntimeException('Jawaban tidak dikenal.');
    }

    /**
     * Tombol chat dicari saat kartu tampil (chat bisa muncul setelah task dibuat): pesanan
     * Shopee → chat Shopee di CRM (oranye); pesanan yang tertaut chat WhatsApp → Chat WA
     * (hijau) — pesanan Shopee pun bisa punya keduanya, desain kadang dikirim lewat WA.
     */
    public function aksi(Task $task): array
    {
        $m = $task->meta ?? [];
        $aksi = [['label' => 'Lihat SO', 'url' => route('sales.orders.show', $task->taskable_id)]];
        if ($this->tahap($task) === 'foto') {
            // Tahap foto: tak perlu chat lagi — tombol pokoknya membuka Galeri untuk pesanan ini.
            return [$this->aksiFoto((int) $task->taskable_id), ...$aksi];
        }
        $no = (string) ($m['no_marketplace'] ?? '');
        $shopee = str_starts_with($no, 'SP-');
        $chat = app(ChatPesananService::class)->untuk([(int) $task->taskable_id => $no])[(int) $task->taskable_id];

        if ($shopee && $chat['shopee']) {
            $aksi[] = ['label' => 'Chat Shopee', 'url' => route('crm.inbox.show', $chat['shopee']), 'warna' => 'oren', 'utama' => true];
        } elseif ($shopee) {
            // Pembeli belum pernah chat → toko menyapa duluan lewat API (kartu pesanan + teks),
            // percakapannya langsung masuk CRM. Seller Centre tinggal cadangan: ID pembeli belum
            // tertarik, atau admin ingin membuka di sana — nomor disalin, tempel di kolom cari.
            $bisaSapa = $chat['bisa_sapa'];
            if ($bisaSapa) {
                $aksi[] = ['label' => 'Mulai Chat Shopee', 'kirim' => route('tasks.meja.chat-shopee', $task->taskable_id),
                           'teks' => $this->filePembeli($task) ? self::SAPAAN_FILE : self::SAPAAN, 'warna' => 'oren', 'utama' => true];
            }
            $aksi[] = ['label' => $bisaSapa ? 'Seller Centre' : 'Chat di Seller Centre', 'url' => 'https://seller.shopee.co.id/portal/sale/order',
                       'salin' => substr($no, 3), 'warna' => $bisaSapa ? null : 'oren', 'utama' => !$bisaSapa];
        }

        if ($chat['wa']) {
            $aksi[] = ['label' => 'Chat WA', 'url' => route('crm.inbox.show', $chat['wa']), 'warna' => 'hijau', 'utama' => !$shopee];
        }
        if (!$shopee && $no !== '') {
            $aksi[] = ['label' => 'Salin no. pesanan', 'salin' => preg_replace('/^[A-Z]{2}-/', '', $no)];
        }

        return $aksi;
    }

    public function soUntukFoto(Task $task): ?int
    {
        return $task->taskable_id ? (int) $task->taskable_id : null;
    }

    /** Ditutup lewat jawaban per tahap (desain → print & tempel → foto). */
    public function selesaiManual(): bool { return false; }
}
