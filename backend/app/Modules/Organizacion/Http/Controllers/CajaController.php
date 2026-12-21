<?php

namespace App\Modules\Organizacion\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Core\Tenancy\EmpresaContext;
use App\Http\Controllers\Controller;
use App\Models\Caja;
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
        $caja->update($this->validar($request, $caja));

        return response()->json(['data' => $caja]);
    }

    // F5 agregará la comprobación de turnos.
    public function destroy(int $id): JsonResponse
    {
        Caja::findOrFail($id)->delete();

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
