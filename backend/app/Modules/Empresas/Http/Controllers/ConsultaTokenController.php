<?php

namespace App\Modules\Empresas\Http\Controllers;

use App\Core\Tenancy\EmpresaContext;
use App\Http\Controllers\Controller;
use App\Integrations\ApisPeru\ConsultaDocumento;
use App\Integrations\ApisPeru\ConsultaDocumentoException;
use App\Models\EmpresaIntegracion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Token de consulta DNI/RUC de la empresa. El token guardado nunca se devuelve. */
final class ConsultaTokenController extends Controller
{
    public function show(): JsonResponse
    {
        return $this->estado();
    }

    /** Se comprueba consultando el RUC de la propia empresa antes de guardar. */
    public function update(Request $request, ConsultaDocumento $consulta, EmpresaContext $context): JsonResponse
    {
        $token = $request->validate(['token' => ['required', 'string', 'max:1000', 'regex:/^\S+$/']])['token'];
        $aviso = null;

        try {
            $consulta->ruc($context->require()->ruc, $token);
        } catch (ConsultaDocumentoException $e) {
            if ($e->codigo === ConsultaDocumentoException::TOKEN) {
                throw ValidationException::withMessages(['token' => 'El servicio rechazó el token.']);
            }
            if ($e->codigo !== ConsultaDocumentoException::NO_ENCONTRADO) {
                throw $e; // Sin respuesta no se puede comprobar: se conserva el token anterior.
            }
            $aviso = $e->getMessage(); // Aceptó el token, pero no devolvió datos de este RUC.
        }

        $this->guardar($token, 'Token de consulta DNI/RUC actualizado');

        return $this->estado($aviso);
    }

    public function destroy(): JsonResponse
    {
        $this->guardar(null, 'Token de consulta DNI/RUC eliminado');

        return $this->estado();
    }

    private function guardar(?string $token, string $evento): void
    {
        $integracion = EmpresaIntegracion::query()->firstOrFail();
        $integracion->update(['consulta_token' => $token]);
        activity('empresas')->performedOn($integracion)->log($evento);
    }

    private function estado(?string $aviso = null): JsonResponse
    {
        return response()->json(['data' => [
            'configurado' => filled(EmpresaIntegracion::query()->first()?->consulta_token),
            'aviso' => $aviso,
        ]])->header('Cache-Control', 'no-store');
    }
}
