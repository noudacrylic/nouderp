<?php

namespace App\Modules\CRM\Support;

use App\Models\User;
use App\Modules\CRM\Models\CrmConversation;

/**
 * Berapa chat yang menunggu dibaca — angka untuk lencana menu CRM di sidebar.
 *
 * YANG DIHITUNG CHAT, BUKAN PESAN, dan itu keputusan sadar. Lencananya duduk
 * beberapa piksel dari chip "Belum dibaca" di kepala daftar Inbox, yang sudah
 * menghitung chat; dua angka berbeda untuk pertanyaan yang terdengar sama
 * membuat keduanya berhenti dipercaya. "3 chat menunggu" juga lebih bisa
 * dikerjakan daripada "17 pesan" — yang dibuka orang memang chatnya.
 *
 * CAKUPANNYA = CHAT "MILIK SAYA" SAJA, untuk siapa pun termasuk super admin.
 * Dulu (8 Okt 2026) ikut menghitung chat "Belum dioper"; sejak AI memegang chat
 * yang belum dioper, antrean itu pekerjaan AI dan angkanya selalu 99+ sehingga
 * chat milik sendiri tenggelam (keputusan owner 16 Des 2026). Chat di tangan
 * agen lain juga tidak dihitung — itu pekerjaan mereka.
 */
class BelumDibaca
{
    public static function untuk(?User $pengguna): int
    {
        if (! $pengguna) {
            return 0;
        }

        return CrmConversation::query()
            ->where('status', CrmConversation::STATUS_AKTIF)
            ->perluDibaca()
            ->where('owner_user_id', $pengguna->id)
            ->count();
    }
}
