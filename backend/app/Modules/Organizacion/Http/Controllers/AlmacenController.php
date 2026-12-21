<?php

namespace App\Modules\Organizacion\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Core\Tenancy\EmpresaContext;
use App\Http\Controllers\Controller;
use App\Models\Almacen;
use App\Models\Comprobante;
use App\Models\MovimientoInventario;
use App\Models\OperacionInventario;
use App\Models\Stock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class AlmacenController extends Controller
{
    public function __construct(private readonly EmpresaContext $context) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        return JsonResource::collection(ListQuery::paginate(
            Almacen::query()->with('sucursal:id,nombre,cod_local'), $request, ['nombre'], ['nombre'], 'nombre'));
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->guardar(new Almacen, $this->validar($request))], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $almacen = Almacen::findOrFail($id);
        $datos = $this->validar($request, $almacen);
        if (! $datos['activo'] && Stock::query()->where('almacen_id', $id)->where('cantidad', '>', 0)->exists()) {
            throw ValidationException::withMessages(['activo' => 'El almacén tiene stock. Transfiéralo antes de desactivarlo.']);
        }

        return response()->json(['data' => $this->guardar($almacen, $datos)]);
    }

    public function destroy(int $id): JsonResponse
    {
        $almacen = Almacen::findOrFail($id);
        abort_if(MovimientoInventario::query()->where('almacen_id', $id)->exists()
            || OperacionInventario::query()->where('almacen_id', $id)->orWhere('almacen_destino_id', $id)->exists()
            || Comprobante::query()->where('almacen_id', $id)->exists(),
            422, 'El almacén tiene ventas o movimientos de inventario. Desactívelo en lugar de eliminarlo.');
        $almacen->delete();

        return response()->json(['message' => 'Almacén eliminado.']);
    }

    /**
     * Solo un almacén principal por sucursal (el que usará la venta por defecto).
     *
     * @param  array<string, mixed>  $datos
     */
    private function guardar(Almacen $almacen, array $datos): Almacen
    {
        return DB::transaction(function () use ($almacen, $datos): Almacen {
            $almacen->fill($datos)->save();
            if ($almacen->es_principal) {
                Almacen::query()->where('sucursal_id', $almacen->sucursal_id)->whereKeyNot($almacen->id)->update(['es_principal' => false]);
            }

            return $almacen->refresh()->load('sucursal:id,nombre,cod_local');
        });
    }

    /** @return array<string, mixed> */
    private function validar(Request $request, ?Almacen $actual = null): array
    {
        $empresaId = $this->context->id();

        return $request->validate([
            'sucursal_id' => ['required', 'integer', Rule::exists('sucursales', 'id')->where('empresa_id', $empresaId)],
            'nombre' => ['required', 'string', 'max:100', Rule::unique('almacenes')->where('empresa_id', $empresaId)->ignore($actual?->id)],
            'es_principal' => ['required', 'boolean'],
            'activo' => ['required', 'boolean'],
        ]);
    }
}
