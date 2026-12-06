<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware Aplikasi Mitra (`/mitra/*`) — partner dropship melihat katalog harga beli,
 * pesanan tokonya, laporan, dan tagihan ke Noud.
 *
 * Syarat: login, akun aktif, role 'mitra', terhubung ke mitra dropship yang AKTIF.
 * Role lain dikembalikan ke landing perannya. Data yang ditampilkan selalu dibatasi ke
 * mitra milik akun ini (controller tak pernah menerima id mitra dari request).
 */
class EnsureMitra
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!auth()->check()) {
            return redirect()->guest(route('login'));
        }

        $user = auth()->user();

        if (!$user->is_active || ($user->role === 'mitra' && !$user->mitraDropship?->is_active)) {
            auth()->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')
                ->withErrors(['username' => 'Akun mitra Anda belum aktif / telah dinonaktifkan. Hubungi Noud Acrylic.']);
        }

        if ($user->role !== 'mitra' || !$user->mitra_dropship_id) {
            return redirect(user_landing_url());
        }

        return $next($request);
    }
}
