<?php

namespace App\Modules\Payment\Services;

use Carbon\Carbon;
use Webklex\PHPIMAP\ClientManager;
use Webklex\PHPIMAP\IMAP;

/**
 * Pintu ke Gmail: mengambil email "Payout Request" dari Midtrans.
 *
 * Dipisah dari MidtransPayoutService supaya tes bisa menggantinya dengan kotak
 * surat palsu — logika pencatatan diuji tanpa pernah menyentuh Gmail sungguhan.
 *
 * Memakai webklex/php-imap (IMAP versi PHP murni) karena server tidak punya
 * ekstensi PHP `imap`, dan ekstensi itu sudah dikeluarkan dari PHP 8.4.
 * Email dibaca dengan FT_PEEK: status "belum dibaca" di Gmail TIDAK berubah.
 */
class MidtransPayoutMailbox
{
    public const PENGIRIM = 'noreply@midtrans.com';

    /**
     * @return array<int, array{message_id:string, email_at:Carbon, subject:string, from:string, html:string}>
     */
    public function ambil(string $gmail, string $sandi, Carbon $sejak): array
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
            $folder = $client->getFolderByPath('INBOX');
            $pesan = $folder->query()
                ->whereFrom(self::PENGIRIM)
                ->whereSubject('Payout')
                ->whereSince($sejak->copy()->startOfDay())
                ->leaveUnread()
                ->setFetchBody(true)
                ->get();

            $hasil = [];
            foreach ($pesan as $m) {
                $tanggal = $m->getDate()->toDate()->setTimezone(config('app.timezone'));
                $hasil[] = [
                    // Message-ID unik per email; uid cadangan bila header kosong.
                    'message_id' => (string) ($m->getMessageId()->toString() ?: ('uid:' . $m->getUid())),
                    'email_at'   => $tanggal,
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
}
