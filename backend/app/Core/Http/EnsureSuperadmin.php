<?php

namespace App\Core\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureSuperadmin
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->es_superadmin, 403, 'Acceso solo para la administración de la plataforma.');

        if (config('auth.superadmin_dos_pasos') && ! $request->user()->tieneDosPasos()) {
            return response()->json([
                'message' => 'Active la verificación en dos pasos para usar el panel de plataforma.',
                'code' => 'dos_pasos_requerido',
            ], 403);
        }

        return $next($request);
    }
}
