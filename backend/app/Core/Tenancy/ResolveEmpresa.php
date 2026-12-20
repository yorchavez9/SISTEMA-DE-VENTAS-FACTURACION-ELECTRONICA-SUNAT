<?php

namespace App\Core\Tenancy;

use App\Models\Empresa;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fija la empresa activa a partir de la cabecera X-Empresa-Id (o la última usada)
 * verificando que el usuario pertenezca a ella y que ambas estén activas.
 */
final class ResolveEmpresa
{
    public const HEADER = 'X-Empresa-Id';

    public function __construct(private readonly EmpresaContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        /** @var User $user */
        $user = $request->user();
        $empresaId = $request->header(self::HEADER) ?: $user->ultima_empresa_id;

        if (! $empresaId || ! ctype_digit((string) $empresaId)) {
            return $this->denegar('Seleccione una empresa.', 'empresa_requerida');
        }

        $empresa = $user->empresasAccesibles()->whereKey((int) $empresaId)->first();

        if (! $empresa instanceof Empresa) {
            return $this->denegar('No tiene acceso a la empresa indicada.', 'empresa_sin_acceso');
        }

        $this->context->set($empresa);

        if ($user->ultima_empresa_id !== $empresa->id) {
            $user->forceFill(['ultima_empresa_id' => $empresa->id])->saveQuietly();
        }

        try {
            return $next($request);
        } finally {
            $this->context->clear();
        }
    }

    private function denegar(string $mensaje, string $codigo): Response
    {
        return response()->json(['message' => $mensaje, 'code' => $codigo], 403);
    }
}
