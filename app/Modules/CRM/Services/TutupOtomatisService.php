<?php

namespace App\Modules\CRM\Services;

use App\Modules\CRM\Models\CrmConversation;

/**
 * Tutup chat yang pekerjaannya sudah selesai.
 *
 * Sama-sama setelah sepi CrmConversation::HARI_TUTUP_OTOMATIS hari:
 *  - chat berlabel Selesai — pesanannya sudah sampai ke pelanggan;
 *  - chat berlabel Tanya Harga — penanya yang tak melanjutkan (ditambahkan
 *    8 Okt 2026). Kalau ia menulis lagi < 30 hari, chatnya kembali ke
 *    pemilik & label terakhirnya, jadi tak ada yang hilang;
 *
 * Chat distributor TIDAK PERNAH ditutup otomatis (keputusan owner 7 Des 2026:
 * "biar terbuka saja") — langganan yang terus berjalan, bukan percakapan selesai.
 *
 * "Sepi" dihitung dari pesan terakhir, bukan dari saat label dipasang:
 * pelanggan yang masih mengirim ucapan terima kasih atau foto barang yang
 * sudah sampai tidak boleh ditutup di tengah obrolan.
 *
 * Dipanggil penjadwal (crm:tutup-otomatis) DAN tombol manual di layar Label.
 */
class TutupOtomatisService
{
    /** @return int jumlah chat yang ditutup */
    public function jalankan(): int
    {
        return CrmConversation::query()
            ->where('status', CrmConversation::STATUS_AKTIF)
            ->whereIn('queue_state', CrmConversation::LABEL_TUTUP_OTOMATIS)
            ->where('is_distributor', false)
            ->whereRaw('COALESCE(last_message_at, created_at) <= ?', [now()->subDays(CrmConversation::HARI_TUTUP_OTOMATIS)])
            ->update(CrmConversation::nilaiTutup());
    }
}
