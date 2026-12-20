<?php

namespace App\Http\Middleware;

use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;

/**
 * Rute panel admin di luar halaman Filament (mis. /admin/videos/*): hanya akun tim dengan is_admin
 * yang boleh lewat, aturan yang sama dengan User::canAccessPanel() untuk panel admin. Pengunjung
 * yang sudah masuk (akun tanpa kata sandi) ditolak 403; tamu sudah ditolak 401 oleh 'auth' sebelumnya.
 */
class EnsureAdmin
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();

        abort_unless($user?->is_admin === true && $user->canAccessPanel(Filament::getPanel('admin')), 403, 'Hanya admin.');

        return $next($request);
    }
}
