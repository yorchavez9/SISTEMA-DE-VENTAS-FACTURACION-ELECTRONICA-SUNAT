<?php

namespace App\Core\Http;

use App\Modules\Auth\Support\Impersonacion;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** La sesión de soporte dentro de una cuenta de cliente dura un tiempo limitado (auth.impersonacion_minutos). */
final class LimitarImpersonacion
{
    public function __construct(private readonly Impersonacion $impersonacion) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->hasSession() && Impersonacion::impersonadorId() !== null && Impersonacion::vencida($request)) {
            $this->impersonacion->expirar($request);

            return response()->json(['message' => 'La sesión de soporte terminó por tiempo. Inicie sesión de nuevo.', 'code' => 'soporte_vencido'], 401);
        }

        return $next($request);
    }
}
