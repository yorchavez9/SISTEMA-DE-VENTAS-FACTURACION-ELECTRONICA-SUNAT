<?php

namespace App\Core\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cuenta con prueba o suscripción vencida: solo lectura. Las consultas y descargas
 * nunca se bloquean (el cliente está obligado a conservar sus comprobantes).
 */
final class EnsureCuentaVigente
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethodSafe() && $request->user()?->cuenta?->soloLectura()) {
            return response()->json([
                'message' => 'Su suscripción está vencida: la cuenta está en modo de solo lectura.', 'code' => 'cuenta_vencida',
            ], 403);
        }

        return $next($request);
    }
}
