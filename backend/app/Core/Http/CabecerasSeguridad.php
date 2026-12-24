<?php

namespace App\Core\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cabeceras de seguridad en todas las respuestas. La API solo devuelve JSON y archivos: su CSP no permite cargar
 * nada ni ser enmarcada. Las que ya fije una respuesta (por ejemplo la descarga de un PDF) se respetan.
 */
final class CabecerasSeguridad
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $h = $response->headers;

        $h->set('X-Content-Type-Options', 'nosniff', false);
        $h->set('X-Frame-Options', 'DENY', false);
        $h->set('Referrer-Policy', 'no-referrer', false);
        $h->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()', false);
        $h->set('Cross-Origin-Opener-Policy', 'same-origin', false);
        if ($request->is('api/*')) {
            $h->set('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'", false);
        }
        if ($request->isSecure()) {
            $h->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains', false);
        }

        return $response;
    }
}
