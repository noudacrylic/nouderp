<?php

namespace App\Support;

use Carbon\Carbon;
use Webklex\PHPIMAP\ClientManager;
use Webklex\PHPIMAP\IMAP;

/**
 * Pembaca Gmail lewat IMAP untuk email otomatis (Midtrans, bank).
 *
 * Memakai webklex/php-imap (IMAP versi PHP murni) karena server tidak punya
 * ekstensi PHP `imap`, dan ekstensi itu sudah dikeluarkan dari PHP 8.4.
 * Email dibaca dengan FT_PEEK: status "belum dibaca" di Gmail TIDAK berubah.
 *
 * Kelas terpisah supaya tes bisa menggantinya dengan kotak surat palsu —
 * logika pencatatan diuji tanpa pernah menyentuh Gmail sungguhan.
 */
class GmailMailbox
{
    /**
     * @return array<int, array{message_id:string, email_at:Carbon, subject:string, from:string, html:string}>
     */
    public function cari(string $gmail, string $sandi, string $pengirim, string $subjek, Carbon $sejak): array
    {
        // Sambungan Gmail dari server sesekali putus/timeout (15–16 Des 2026: 4x, jam
        // berikutnya selalu normal). Coba sekali lagi sebelum menyerah.
        try {
            return $this->cariSekali($gmail, $sandi, $pengirim, $subjek, $sejak);
        } catch (\Throwable $e) {
            sleep(5);

            return $this->cariSekali($gmail, $sandi, $pengirim, $subjek, $sejak);
        }
    }

    private function cariSekali(string $gmail, string $sandi, string $pengirim, string $subjek, Carbon $sejak): array
    {
        $client = (new ClientManager(['options' => ['fetch' => IMAP::FT_PEEK, 'fetch_body' => true]]))->make([
            'host'          => 'imap.gmail.com',
            'port'          => 993,
            'encryption'    => 'ssl',
            'validate_cert' => true,
            'username'      => $gmail,
            'password'      => $sandi,
            'protocol'      => 'imap',
            'timeout'       => 30,
        ]);
        $client->connect();

        try {
            $pesan = $client->getFolderByPath('INBOX')->query()
                ->whereFrom($pengirim)
                ->whereSubject($subjek)
                ->whereSince($sejak->copy()->startOfDay())
                ->leaveUnread()
                ->setFetchBody(true)
                ->get();

            $hasil = [];
            foreach ($pesan as $m) {
                $hasil[] = [
                    // Message-ID unik per email; uid cadangan bila header kosong.
                    'message_id' => (string) ($m->getMessageId()->toString() ?: ('uid:' . $m->getUid())),
                    'email_at'   => $m->getDate()->toDate()->setTimezone(config('app.timezone')),
                    'subject'    => (string) $m->getSubject()->toString(),
                    'from'       => strtolower((string) ($m->getFrom()->first()?->mail ?? '')), // alamat murni, tanpa nama
                    'html'       => $m->hasHTMLBody() ? $m->getHTMLBody() : $m->getTextBody(),
                ];
            }

            return $hasil;
        } finally {
            $client->disconnect();
        }
    }

    /** Alamat email persis dari header From ("Nama <a@b.c>" atau "a@b.c"), huruf kecil. */
    public static function alamat(string $from): string
    {
        if (preg_match('/<\s*([^<>\s]+@[^<>\s]+)\s*>/', $from, $m)) {
            return strtolower($m[1]);
        }

        return strtolower(trim($from, " \t\"'"));
    }
}
