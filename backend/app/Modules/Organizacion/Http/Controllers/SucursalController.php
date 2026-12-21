<?php

namespace App\Modules\Organizacion\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Core\Tenancy\EmpresaContext;
use App\Http\Controllers\Controller;
use App\Integrations\SunatApi\Exceptions\ApiFacturacionException;
use App\Integrations\SunatApi\ResultadoApi;
use App\Models\Sucursal;
use App\Modules\Organizacion\Services\SincronizadorOrganizacion;
use App\Modules\Saas\Support\LimitesPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class SucursalController extends Controller
{
    public function __construct(
        private readonly EmpresaContext $context,
        private readonly SincronizadorOrganizacion $sincronizador,
        private readonly LimitesPlan $limites,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $query = Sucursal::query()->withCount(['almacenes', 'cajas', 'series']);

        return JsonResource::collection(ListQuery::paginate($query, $request, ['nombre', 'cod_local', 'direccion'], ['cod_local', 'nombre'], 'cod_local'));
    }

    public function store(Request $request): JsonResponse
    {
        $datos = $this->validar($request);
        $sucursal = DB::transaction(function () use ($datos): Sucursal {
            $this->limites->exigirSucursal($this->context->require());

            return Sucursal::create($datos);
        });
        $this->sincronizador->sucursal($sucursal);

        return response()->json(['data' => $sucursal->refresh()], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $sucursal = Sucursal::findOrFail($id);
        $datos = $this->validar($request, $sucursal);

        if ($datos['cod_local'] !== $sucursal->cod_local && ($sucursal->es_principal || $sucursal->api_sucursal_id)) {
            throw ValidationException::withMessages(['cod_local' => 'No se puede cambiar el código de la sucursal principal ni de una ya sincronizada.']);
        }
        if ($sucursal->es_principal && ! $datos['activo']) {
            throw ValidationException::withMessages(['activo' => 'La sucursal principal no se puede desactivar.']);
        }
        $sucursal->update($datos);
        $this->sincronizador->sucursal($sucursal);

        return response()->json(['data' => $sucursal->refresh()]);
    }

    public function destroy(int $id): JsonResponse
    {
        $sucursal = Sucursal::query()->withCount(['almacenes', 'cajas', 'series'])->findOrFail($id);
        abort_if($sucursal->es_principal, 422, 'La sucursal principal no se puede eliminar.');
        abort_if($sucursal->almacenes_count + $sucursal->cajas_count + $sucursal->series_count > 0, 422,
            'La sucursal tiene almacenes, cajas o series. Elimínelos primero o desactive la sucursal.');

        if ($sucursal->api_sucursal_id) {
            $r = $this->sincronizador->api()->eliminarSucursal($sucursal->api_sucursal_id);
            if ($r->resultado !== ResultadoApi::NoEncontrado) {
                ApiFacturacionException::exigir($r);
            }
        }
        $sucursal->delete();

        return response()->json(['message' => 'Sucursal eliminada.']);
    }

    /** @return array<string, mixed> */
    private function validar(Request $request, ?Sucursal $actual = null): array
    {
        return $request->validate([
            'nombre' => ['required', 'string', 'max:100'],
            'cod_local' => ['required', 'digits:4',
                Rule::unique('sucursales')->where('empresa_id', $this->context->id())->ignore($actual?->id)],
            'direccion' => ['required', 'string', 'max:250'],
            'ubigeo' => ['required', 'digits:6'],
            'telefono' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:150'],
            'activo' => ['required', 'boolean'],
        ]);
    }
}
