<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // Saluran WebSocket (Reverb) — saat ini hanya untuk sinyal Intercom divisi.
    ->withBroadcasting(__DIR__.'/../routes/channels.php')
    ->withMiddleware(function (Middleware $middleware): void {
        // Trust ngrok / reverse proxy supaya Laravel tahu request asli HTTPS
        // (mencegah mixed-content saat development via ngrok untuk Midtrans).
        $middleware->trustProxies(at: '*', headers:
            \Illuminate\Http\Request::HEADER_X_FORWARDED_FOR |
            \Illuminate\Http\Request::HEADER_X_FORWARDED_HOST |
            \Illuminate\Http\Request::HEADER_X_FORWARDED_PORT |
            \Illuminate\Http\Request::HEADER_X_FORWARDED_PROTO
        );

        // ADMS endpoint untuk fingerprint machine — device tidak kirim CSRF token.
        // Midtrans webhook & public pay endpoint — server-to-server, tidak kenal CSRF.
        $middleware->validateCsrfTokens(except: [
            'iclock/*',
            'midtrans/notify',
            'pay/*',
            'jubelio/webhook/*',
            'jubelio-shipment/webhook',
            'telegram/webhook/*',
            'crm/webhook',
            'crm/webhook/*',   // varian bertoken (lihat VerifyCrmWebhookSignature)
            'crm/waha/webhook/*',   // cermin WAHA (lihat VerifyWahaWebhook)
            'shopee/push',          // Live Push Shopee (tanda tangan dicek di ShopeePushController)
        ]);

        // Auto-record URL halaman index (dengan filter query string) ke session,
        // supaya redirect setelah save/finish bisa kembali ke list yang sudah difilter.
        $middleware->web(append: [
            \App\Http\Middleware\RememberListUrl::class,
            \App\Http\Middleware\EnsureMenuAccess::class,
            \App\Http\Middleware\RememberSubmenuUrl::class,
        ]);

        $middleware->alias([
            'midtrans.signature' => \App\Modules\Payment\Http\Middleware\VerifyMidtransSignature::class,
            'jubelio.signature'  => \App\Modules\Marketplace\Jubelio\Http\Middleware\VerifyJubelioSignature::class,
            'crm.signature'      => \App\Modules\CRM\Http\Middleware\VerifyCrmWebhookSignature::class,
            'waha.webhook'       => \App\Modules\CRM\Http\Middleware\VerifyWahaWebhook::class,
            'karyawan'           => \App\Http\Middleware\EnsureKaryawan::class,
            'crm.pwa'            => \App\Http\Middleware\EnsureCrmPwa::class,
            'mitra'              => \App\Http\Middleware\EnsureMitra::class,
            'storefront.api'     => \App\Http\Middleware\StorefrontApiKey::class,
        ]);

        $middleware->redirectGuestsTo(fn() => route('login'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Sesi/CSRF kedaluwarsa (419): jangan tampilkan halaman buntu "Page Expired".
        //
        // CATATAN PENTING: sejak Laravel 11 `prepareException()` mengubah
        // TokenMismatchException jadi HttpException(419) SEBELUM render callback
        // dijalankan, jadi closure yang di-type-hint TokenMismatchException tidak
        // pernah kepanggil. Karena itu kita tangkap HttpException status 419.
        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\HttpException $e, \Illuminate\Http\Request $request) {
            if ($e->getStatusCode() !== 419) {
                return null; // biar ditangani Laravel seperti biasa
            }

            if ($request->expectsJson()) {
                return response()->json(['message' => 'Sesi kedaluwarsa. Muat ulang halaman lalu coba lagi.'], 419);
            }

            $previous = url()->previous();

            // Belum login (sesi benar-benar hilang) → jangan lempar balik ke form
            // yang tokennya sudah mati, itu bikin lingkaran "login → page expired".
            // Antar ke halaman login, dan simpan halaman asal supaya setelah
            // berhasil masuk user kembali ke tempat dia tadi.
            if (! auth()->check()) {
                if ($previous && is_safe_redirect_target($previous)) {
                    session()->put('url.intended', $previous);
                }

                return redirect()->route('login')
                    ->withInput($request->only('username'))
                    ->withErrors(['session' => 'Sesi Anda sudah berakhir. Silakan masuk lagi.']);
            }

            // Masih login, cuma tokennya basi → kembalikan ke form dengan input
            // terisi supaya tinggal klik Simpan lagi.
            return redirect()->back()
                ->withInput($request->except(['_token', 'password', 'password_confirmation']))
                ->withErrors(['session' => 'Sesi Anda kedaluwarsa (halaman terbuka terlalu lama). Silakan periksa data lalu klik Simpan lagi.']);
        });
    })->create();
