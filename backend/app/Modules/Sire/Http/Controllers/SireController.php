<?php

namespace App\Modules\Sire\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Integrations\SunatApi\Exceptions\ApiFacturacionException;
use App\Integrations\SunatApi\Resources\SireApi;
use App\Integrations\SunatApi\SunatApiFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** SIRE RCE: activación con credenciales que el usuario ingresa y que no se guardan aquí. */
final class SireController extends Controller
{
    /** Si SIRE está activo en la API y, en ese caso, sus periodos tal como los devuelve. */
    public function estado(SunatApiFactory $factory): JsonResponse
    {
        $r = (new SireApi($factory->actual()))->periodos();
        if (! $r->ok() && str_contains($r->cuerpo, '"sire_no_activado"')) {
            return response()->json(['data' => ['activo' => false, 'periodos' => null]]);
        }
        ApiFacturacionException::exigir($r);

        return response()->json(['data' => ['activo' => true, 'periodos' => $r->datos]]);
    }

    public function activar(Request $request, SunatApiFactory $factory): JsonResponse
    {
        $d = $request->validate([
            'sol_user' => ['required', 'string', 'max:20'],
            'sol_pass' => ['required', 'string', 'max:50'],
            'client_id' => ['required', 'string', 'max:100'],
            'client_secret' => ['required', 'string', 'max:200'],
        ], [], ['sol_user' => 'usuario SOL', 'sol_pass' => 'clave SOL', 'client_id' => 'client_id', 'client_secret' => 'client_secret']);
        $r = ApiFacturacionException::exigir((new SireApi($factory->actual()))->activar($d));
        activity('facturacion')->log('SIRE activado'); // sin credenciales

        return response()->json(['message' => $r->mensaje ?: 'SIRE activado.']);
    }

    public function desactivar(SunatApiFactory $factory): JsonResponse
    {
        $r = ApiFacturacionException::exigir((new SireApi($factory->actual()))->desactivar());
        activity('facturacion')->log('SIRE desactivado');

        return response()->json(['message' => $r->mensaje ?: 'SIRE desactivado.']);
    }
}
