<?php

namespace App\Modules\Organizacion\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Core\Tenancy\EmpresaContext;
use App\Http\Controllers\Controller;
use App\Models\Caja;
use App\Models\CajaTurno;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Validation\Rule;

final class CajaController extends Controller
{
    public function __construct(private readonly EmpresaContext $context) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        return JsonResource::collection(ListQuery::paginate(
            Caja::query()->with('sucursal:id,nombre,cod_local'), $request, ['nombre'], ['nombre'], 'nombre'));
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json(['data' => Caja::create($this->validar($request))->refresh()], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $caja = Caja::findOrFail($id);
        $datos = $this->validar($request, $caja);
        abort_if((! $datos['activo'] || (int) $datos['sucursal_id'] !== $caja->sucursal_id) && CajaTurno::query()->where('caja_abierta_id', $id)->exists(),
            422, 'La caja tiene un turno abierto. Ciérrelo antes de desactivarla o cambiarla de sucursal.');
        $caja->update($datos);

        return response()->json(['data' => $caja]);
    }

    public function destroy(int $id): JsonResponse
    {
        $caja = Caja::findOrFail($id);
        abort_if(CajaTurno::query()->where('caja_id', $id)->exists(), 422, 'La caja tiene turnos registrados. Desactívela en lugar de eliminarla.');
        $caja->delete();

        return response()->json(['message' => 'Caja eliminada.']);
    }

    /** @return array<string, mixed> */
    private function validar(Request $request, ?Caja $actual = null): array
    {
        $empresaId = $this->context->id();

        return $request->validate([
            'sucursal_id' => ['required', 'integer', Rule::exists('sucursales', 'id')->where('empresa_id', $empresaId)],
            'nombre' => ['required', 'string', 'max:100', Rule::unique('cajas')->where('empresa_id', $empresaId)->ignore($actual?->id)],
            'activo' => ['required', 'boolean'],
        ]);
    }
}
