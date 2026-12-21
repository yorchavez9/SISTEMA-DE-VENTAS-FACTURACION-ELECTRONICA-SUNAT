<?php

namespace App\Modules\Caja\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Core\Tenancy\EmpresaContext;
use App\Http\Controllers\Controller;
use App\Models\Caja;
use App\Models\CajaMovimiento;
use App\Models\CajaTurno;
use App\Modules\Caja\Services\Tesoreria;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Validation\Rule;

final class TurnoController extends Controller
{
    public function __construct(private readonly Tesoreria $tesoreria) {}

    /** El turno del usuario y las cajas que puede abrir. */
    public function actual(Request $request): JsonResponse
    {
        $turno = $this->tesoreria->turnoAbierto($request->user());
        $abiertos = CajaTurno::query()->with('usuario:id,name')->whereNotNull('caja_abierta_id')->get()->keyBy('caja_id');

        return response()->json(['data' => [
            'turno' => $turno ? $this->detalle($turno) : null,
            'cajas' => Caja::query()->with('sucursal:id,nombre')->where('activo', true)->orderBy('nombre')->get()->map(fn (Caja $c) => [
                ...$c->only(['id', 'nombre', 'sucursal']),
                'ocupada_por' => isset($abiertos[$c->id]) ? ($abiertos[$c->id]->usuario->name ?? 'otro usuario') : null,
            ]),
        ]]);
    }

    public function index(Request $request): AnonymousResourceCollection
    {
        return JsonResource::collection(ListQuery::paginate(
            CajaTurno::query()->with(['caja:id,nombre', 'usuario:id,name']), $request, [], ['id'], '-id'));
    }

    public function show(int $id): JsonResponse
    {
        return response()->json(['data' => $this->detalle(CajaTurno::findOrFail($id))]);
    }

    public function movimientos(Request $request, int $id): AnonymousResourceCollection
    {
        return JsonResource::collection(ListQuery::paginate(
            CajaTurno::findOrFail($id)->movimientos()->getQuery()->with('usuario:id,name'), $request, ['concepto', 'referencia'], ['id', 'monto'], '-id'));
    }

    public function abrir(Request $request, EmpresaContext $context): JsonResponse
    {
        $d = $request->validate([
            'caja_id' => ['required', 'integer', Rule::exists('cajas', 'id')->where('empresa_id', $context->id())->where('activo', true)],
            'monto_apertura' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999'],
        ]);

        return response()->json(['data' => $this->detalle($this->tesoreria->abrir($d['caja_id'], (string) $d['monto_apertura'], $request->user()))], 201);
    }

    public function cerrar(Request $request, int $id): JsonResponse
    {
        $d = $request->validate([
            'monto_declarado' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999'],
            'observacion' => ['nullable', 'string', 'max:250'],
        ]);

        return response()->json(['data' => $this->detalle(
            $this->tesoreria->cerrar($id, (string) $d['monto_declarado'], $d['observacion'] ?? null, $request->user()))]);
    }

    public function registrar(Request $request): JsonResponse
    {
        $d = $request->validate([
            'tipo' => ['required', Rule::in(['ingreso', 'egreso'])],
            'metodo' => ['required', Rule::in(CajaMovimiento::METODOS)],
            'monto' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999999'],
            'concepto' => ['required', 'string', 'max:150'],
            'referencia' => ['nullable', 'string', 'max:50'],
        ]);

        return response()->json(['data' => $this->tesoreria->registrarManual([...$d, 'monto' => (string) $d['monto']], $request->user())], 201);
    }

    /** @return array<string, mixed> */
    private function detalle(CajaTurno $turno): array
    {
        $turno->load(['caja:id,nombre,sucursal_id', 'usuario:id,name', 'cerradoPor:id,name']);

        return [...$turno->toArray(), 'resumen' => $this->tesoreria->resumen($turno)];
    }
}
