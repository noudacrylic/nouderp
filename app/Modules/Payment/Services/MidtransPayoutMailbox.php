<?php

namespace App\Modules\Payment\Services;

use App\Support\GmailMailbox;
use Carbon\Carbon;

/** Email "Payout Request" dari Midtrans (pembaca Gmail-nya: GmailMailbox). */
class MidtransPayoutMailbox extends GmailMailbox
{
    public const PENGIRIM = 'noreply@midtrans.com';

    /**
     * @return array<int, array{message_id:string, email_at:Carbon, subject:string, from:string, html:string}>
     */
    public function ambil(string $gmail, string $sandi, Carbon $sejak): array
    {
        return $this->cari($gmail, $sandi, self::PENGIRIM, 'Payout', $sejak);
    }
}
