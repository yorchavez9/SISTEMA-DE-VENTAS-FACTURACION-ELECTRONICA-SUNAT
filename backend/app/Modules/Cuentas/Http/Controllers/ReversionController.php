<?php

namespace App\Modules\Cuentas\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\CajaMovimiento;
use App\Models\Percepcion;
use App\Models\Retencion;
use App\Modules\Cuentas\Services\GestorReversiones;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Reversión (RR) de comprobantes de retención y de percepción, y devolución de lo percibido. */
final class ReversionController extends Controller
{
    public function __construct(private readonly GestorReversiones $gestor) {}

    public function retencion(Request $request, int $id): JsonResponse
    {
        return $this->solicitar($request, Retencion::class, $id);
    }

    public function percepcion(Request $request, int $id): JsonResponse
    {
        return $this->solicitar($request, Percepcion::class, $id);
    }

    public function devolverPercepcion(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['metodo' => ['required', Rule::in(CajaMovimiento::METODOS)], 'referencia' => ['nullable', 'string', 'max:50']]);

        return response()->json(['data' => $this->gestor->devolverPercepcion($id, $d['metodo'], $d['referencia'] ?? null, $request->user())]);
    }

    /** @param class-string<Retencion|Percepcion> $clase */
    private function solicitar(Request $request, string $clase, int $id): JsonResponse
    {
        $motivo = $request->validate(['motivo' => ['required', 'string', 'min:3', 'max:100']])['motivo'];

        return response()->json(['data' => $this->gestor->solicitar($clase, $id, $motivo, $request->user())], 201);
    }
}
