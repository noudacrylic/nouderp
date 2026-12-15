<?php

namespace App\Http\Controllers\Settings;

use App\Core\Accounting\Account;
use App\Http\Controllers\Controller;
use App\Models\MidtransSetting;
use App\Modules\Payment\Services\MidtransPayoutService;
use App\Modules\Payment\Services\MidtransService;
use Illuminate\Http\Request;

class MidtransSettingController extends Controller
{
    public function edit()
    {
        $setting = MidtransSetting::singleton();
        $cashAccounts = Account::where('is_active', 1)
            ->whereIn('account_category', ['cash', 'cash_equivalent'])
            ->orderBy('code')->get();
        $expenseAccounts = Account::where('is_active', 1)
            ->where('type', 'expense')
            ->orderBy('code')->get();

        $payouts = \App\Models\MidtransPayout::with('bankTransfer:id,number')->latest('email_at')->limit(10)->get();

        return view('erp.settings.midtrans.edit', compact('setting', 'cashAccounts', 'expenseAccounts', 'payouts'));
    }

    /**
     * Tarik status transaksi pending dari Midtrans sekarang juga.
     *
     * Logikanya sama persis dengan yang dijalankan cron tiap 15 menit — dipanggil dari
     * dua tempat, bukan disalin. Tombol ini ada supaya tidak perlu menunggu jadwal
     * berikutnya saat pelanggan menelepon bilang "saya sudah bayar".
     */
    public function reconcilePending(MidtransService $midtrans)
    {
        $r = $midtrans->reconcilePending();

        $pesan = "Dicek {$r['checked']} transaksi pending: "
            . count($r['updated']) . ' berubah status, '
            . $r['unchanged'] . ' masih pending, '
            . $r['not_found'] . ' tidak dikenal Midtrans.';

        if ($r['failed']) {
            return back()->with('error', $pesan . ' ' . count($r['failed']) . ' gagal dicek — lihat log.');
        }

        return back()->with('success', $pesan);
    }

    /**
     * Baca email pencairan sekarang juga — logikanya sama dengan jadwal tiap jam
     * (MidtransPayoutService::tarik), berguna untuk tes koneksi Gmail.
     */
    public function tarikPencairan(MidtransPayoutService $payout)
    {
        $r = $payout->tarik();

        return back()->with($r['ok'] ? 'success' : 'error', 'Pencairan Midtrans: ' . $r['pesan']);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'server_key' => 'nullable|string|max:255',
            'client_key' => 'nullable|string|max:255',
            'merchant_id' => 'nullable|string|max:255',
            'is_production' => 'nullable|boolean',
            'show_payment_method' => 'nullable|boolean',
            'pos_qris_enabled' => 'nullable|boolean',
            'link_expiry_days' => 'required|integer|min:1|max:90',
            'qris_expiry_minutes' => 'required|integer|min:5|max:1440',
            'va_fee' => 'required|numeric|min:0',
            'qris_fee_percent' => 'required|numeric|min:0|max:100',
            'customer_fee_threshold' => 'required|numeric|min:0',
            'customer_fee_amount' => 'required|numeric|min:0',
            'cash_account_id' => 'required|exists:accounts,id',
            'fee_account_id' => 'required|exists:accounts,id',
            'payout_gmail' => 'nullable|email|max:255',
            'payout_sandi' => 'nullable|string|max:100',
            'payout_bank_account_id' => 'nullable|exists:accounts,id',
            'payout_mulai' => 'nullable|date',
        ], [], [
            'va_fee' => 'tarif VA',
            'customer_fee_amount' => 'biaya admin customer',
        ]);

        // Jaga agar beban bersih (MDR - biaya customer) tidak pernah negatif —
        // generic journal tidak mendukung admin_fee negatif.
        if ((float) $data['va_fee'] < (float) $data['customer_fee_amount']) {
            return back()->withInput()->withErrors([
                'va_fee' => 'Tarif VA tidak boleh lebih kecil dari biaya admin yang dibebankan ke customer.',
            ]);
        }

        $data['is_production'] = $request->boolean('is_production');
        $data['show_payment_method'] = $request->boolean('show_payment_method');
        $data['pos_qris_enabled'] = $request->boolean('pos_qris_enabled');
        $data['payout_email_aktif'] = $request->boolean('payout_email_aktif');
        // Sandi aplikasi Google ditampilkan berspasi (abcd efgh …) — spasi dibuang.
        // Kosong = sandi lama dipertahankan (kolom password tak pernah diisi ulang dari server).
        $sandi = preg_replace('/\s+/', '', (string) ($data['payout_sandi'] ?? ''));
        if ($sandi === '') {
            unset($data['payout_sandi']);
        } else {
            $data['payout_sandi'] = $sandi;
        }
        if ($data['payout_email_aktif'] && (empty($data['payout_gmail']) || (! isset($data['payout_sandi']) && ! MidtransSetting::singleton()->payout_sandi))) {
            return back()->withInput()->withErrors([
                'payout_gmail' => 'Isi Gmail dan sandi aplikasi dulu sebelum menyalakan pencatatan pencairan otomatis.',
            ]);
        }

        // Tarif & subsidi per metode. Input <number> → dikirim kanonik (titik = desimal),
        // jadi cast langsung; JANGAN clean_number (bisa salah baca desimal persen).
        $channelFees = [];
        foreach (array_keys(\App\Modules\Payment\Services\MidtransFeeCalculator::channelLabels()) as $ch) {
            $row = (array) $request->input("channel_fees.$ch", []);
            $channelFees[$ch] = [
                'mdr_percent'     => max(0, (float) ($row['mdr_percent'] ?? 0)),
                'mdr_flat'        => max(0, (int) ($row['mdr_flat'] ?? 0)),
                'subsidy_percent' => max(0, (float) ($row['subsidy_percent'] ?? 0)),
                'subsidy_flat'    => max(0, (int) ($row['subsidy_flat'] ?? 0)),
                'flat_threshold'  => max(0, (int) ($row['flat_threshold'] ?? 0)),
            ];
        }
        $data['channel_fees'] = $channelFees;

        // Metode yang ditawarkan ke pembeli. Disaring ke daftar yang dikenal, dan tidak
        // boleh kosong — halaman bayar tanpa satu pun metode berarti pesanan yang sudah
        // dibuat tidak bisa dibayar sama sekali.
        $known = array_keys(\App\Modules\Payment\Services\MidtransFeeCalculator::channelLabels());
        $active = array_values(array_intersect($known, (array) $request->input('active_channels', [])));
        if (empty($active)) {
            return back()->withInput()->withErrors([
                'active_channels' => 'Pilih minimal satu metode pembayaran yang aktif.',
            ]);
        }
        $data['active_channels'] = $active;

        MidtransSetting::singleton()->update($data);

        return redirect()->route('settings.integrations.index')
            ->with('success', 'Pengaturan Midtrans tersimpan.');
    }
}
