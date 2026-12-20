<?php

namespace App\Core\Http;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cierra la sesión si el usuario o su cuenta fueron desactivados.
 */
final class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && ! $user->puedeIngresar()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();

            return response()->json(['message' => 'Usuario o cuenta inactivos.', 'code' => 'usuario_inactivo'], 403);
        }

        return $next($request);
    }
}
