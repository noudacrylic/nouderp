<?php

namespace App\Modules\CRM\Services;

use App\Modules\CRM\Models\CrmConversation;
use App\Modules\CRM\Models\CrmMessage;
use Illuminate\Database\Eloquent\Builder;

/**
 * Chat yang dipegang admin dilepas ke AI setelah sepi (keputusan owner 7 Des 2026),
 * WhatsApp maupun Shopee. Syaratnya, semuanya:
 *  1. sepi CrmConversation::HARI_LEPAS_KE_AI hari, dihitung dari pesan terakhir siapa pun;
 *  2. tidak ada pesanan berjalan (LabelPesananService::adaPesananBerjalan — dari SO ERP,
 *     bukan tebakan AI dari isi chat);
 *  3. pesan terakhir dari toko — yang belum dibalas admin tetap tanggung jawab admin.
 * Distributor & "Bukan Costumer" tidak pernah dilepas. Label tidak diubah.
 *
 * Yang dilepas sekalian di-Close (keputusan owner 7 Des 2026): urusannya praktis selesai, dan
 * tab "Milik AI" (chat Open) hanya berisi chat yang sedang dibalas AI. Pelanggan yang menulis
 * lagi membuka chatnya sendiri — dan AI yang menanganinya.
 *
 * Admin pemegangnya dicatat di pemilik_terakhir_user_id: bila pelanggan kembali melanjutkan
 * pembahasan lama (pesanan berjalan, harga yang pernah diberikan, nego, revisi), AI
 * mengembalikan chat ke admin itu (lempar_ke `admin_terakhir`, SaranAiService). Produk lain
 * atau pesanan baru → AI profiling dulu seperti chat baru.
 *
 * Chat Close ≥ 30 hari tidak perlu disentuh: begitu pelanggan menulis lagi, chat itu memang
 * lahir sebagai pesanan baru tanpa pemilik (CrmConversation::perubahanSaatPesanMasuk).
 *
 * Dipanggil penjadwal tiap jam (crm:lepas-ke-ai).
 */
class LepasKeAiService
{
    public function __construct(private LabelPesananService $pesanan) {}

    /** @return array<string, int> jumlah chat yang (akan) dilepas per kanal */
    public function jalankan(bool $simulasi = false): array
    {
        $hasil = [];

        $this->calon()->chunkById(200, function ($chat) use ($simulasi, &$hasil) {
            foreach ($chat as $c) {
                if ($this->pesanan->adaPesananBerjalan($c)) {
                    continue;
                }

                if (! $simulasi) {
                    $this->lepas($c);
                }
                $hasil[$c->channel] = ($hasil[$c->channel] ?? 0) + 1;
            }
        });

        if (! $simulasi) {
            $this->tutupYangTerlanjurOpen();
        }

        return $hasil;
    }

    /**
     * Jalan pertama 7 Des 2026 melepas tanpa menutup: yang dilepas & belum ada pesan baru
     * sejak itu di-Close sekarang. Yang sudah ditulisi pelanggan lagi dibiarkan Open.
     */
    private function tutupYangTerlanjurOpen(): void
    {
        CrmConversation::query()
            ->whereNotNull('dilepas_ke_ai_at')
            ->whereNull('owner_user_id')
            ->where('status', CrmConversation::STATUS_AKTIF)
            ->where('is_distributor', false)
            ->whereRaw('COALESCE(last_message_at, created_at) <= dilepas_ke_ai_at')
            ->update(CrmConversation::nilaiTutup());
    }

    public function lepas(CrmConversation $c): void
    {
        $c->forceFill(($c->terbuka() ? CrmConversation::nilaiTutup() : []) + [
            'pemilik_terakhir_user_id' => $c->owner_user_id,
            'owner_user_id'            => null,
            'dilepas_ke_ai_at'         => now(),
            // Tanda oper pengganti admin tak berlaku lagi: chatnya kini milik AI.
            'dioper_dari_user_id'      => null,
        ])->save();

        // WA yang sudah mendapat harga tapi tak dilanjutkan pembeli: dinilai AI untuk follow-up.
        app(FollowupService::class)->jadwalkan($c);
    }

    /** Syarat yang bisa diperiksa di SQL; pesanan berjalan diperiksa per chat. */
    private function calon(): Builder
    {
        $sepi = now()->subDays(CrmConversation::HARI_LEPAS_KE_AI);

        return CrmConversation::query()
            ->whereNotNull('owner_user_id')
            ->where('is_distributor', false)
            ->where(fn ($q) => $q->whereNull('queue_state')->orWhere('queue_state', '!=', 'bukan_costumer'))
            ->where(fn ($q) => $q
                ->where('status', CrmConversation::STATUS_AKTIF)
                ->orWhere('closed_at', '>', now()->subDays(CrmConversation::HARI_KEMBALI_KE_PEMILIK)))
            ->whereRaw('COALESCE(last_message_at, created_at) <= ?', [$sepi])
            ->whereRaw('(SELECT m.direction FROM crm_messages m WHERE m.conversation_id = crm_conversations.id'
                . ' ORDER BY m.id DESC LIMIT 1) = ?', [CrmMessage::KELUAR]);
    }
}
