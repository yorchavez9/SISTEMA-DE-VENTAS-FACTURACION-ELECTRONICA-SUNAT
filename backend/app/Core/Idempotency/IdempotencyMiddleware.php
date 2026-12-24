<?php

namespace App\Core\Idempotency;

use App\Core\Tenancy\EmpresaContext;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Evita operaciones duplicadas (doble clic, reintentos de red) en POST críticos.
 * El cliente envía "Idempotency-Key: <uuid>"; la misma clave devuelve la misma respuesta.
 * Uso: ->middleware('idempotente') (obligatoria) o 'idempotente:opcional'.
 */
final class IdempotencyMiddleware
{
    public const HEADER = 'Idempotency-Key';

    private const TTL_HORAS = 24;

    public function __construct(private readonly EmpresaContext $context) {}

    public function handle(Request $request, Closure $next, string $modo = 'obligatoria'): Response
    {
        $clave = (string) $request->header(self::HEADER, '');

        if ($clave === '') {
            if ($modo === 'opcional') {
                return $next($request);
            }

            return response()->json(['message' => 'Falta la cabecera Idempotency-Key.', 'code' => 'idempotency_requerida'], 428);
        }

        if (strlen($clave) > 100 || ! preg_match('/^[A-Za-z0-9\-_:.]+$/', $clave)) {
            return response()->json(['message' => 'Idempotency-Key inválida.', 'code' => 'idempotency_invalida'], 422);
        }

        $empresaId = $this->context->id();
        $userId = $request->user()?->id;
        // Dos clics simultáneos con la misma clave: el segundo espera su turno como «en proceso». Necesario además
        // porque, sin empresa (panel de plataforma), el índice único no frena duplicados (NULL no se repite).
        $candado = Cache::lock('idempotencia:'.sha1($empresaId.'|'.$userId.'|'.$clave), 120);
        if (! $candado->get()) {
            return $this->enProceso();
        }

        try {
            return $this->procesar($request, $next, $empresaId, $userId, $clave);
        } finally {
            $candado->release();
        }
    }

    private function procesar(Request $request, Closure $next, ?int $empresaId, ?int $userId, string $clave): Response
    {
        $hash = hash('sha256', $request->method().'|'.$request->path().'|'.$request->getContent());

        $existente = DB::table('idempotency_keys')
            ->where('empresa_id', $empresaId)->where('user_id', $userId)->where('clave', $clave)
            ->where('expira_at', '>', now())
            ->first();

        if ($existente) {
            return $this->repetir($existente, $hash);
        }

        DB::table('idempotency_keys')
            ->where('empresa_id', $empresaId)->where('user_id', $userId)->where('clave', $clave)
            ->where('expira_at', '<=', now())
            ->delete();

        try {
            $id = DB::table('idempotency_keys')->insertGetId([
                'empresa_id' => $empresaId,
                'user_id' => $userId,
                'clave' => $clave,
                'ruta' => $request->method().' '.$request->path(),
                'hash_request' => $hash,
                'expira_at' => now()->addHours(self::TTL_HORAS),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return $this->enProceso();
        }

        $response = $next($request);

        if ($response->getStatusCode() >= 500) {
            // Error del servidor: se permite reintentar con la misma clave.
            DB::table('idempotency_keys')->where('id', $id)->delete();
        } else {
            DB::table('idempotency_keys')->where('id', $id)->update([
                'status' => $response->getStatusCode(),
                'respuesta' => $response->getContent(),
                'updated_at' => now(),
            ]);
        }

        return $response;
    }

    private function repetir(object $registro, string $hash): Response
    {
        if (! hash_equals($registro->hash_request, $hash)) {
            return response()->json([
                'message' => 'La Idempotency-Key ya se usó con otros datos.',
                'code' => 'idempotency_conflicto',
            ], 422);
        }

        if ($registro->status === null) {
            return $this->enProceso();
        }

        return response($registro->respuesta, $registro->status, [
            'Content-Type' => 'application/json',
            'Idempotent-Replayed' => 'true',
        ]);
    }

    private function enProceso(): Response
    {
        return response()->json([
            'message' => 'La operación ya se está procesando.',
            'code' => 'idempotency_en_proceso',
        ], 409);
    }
}
