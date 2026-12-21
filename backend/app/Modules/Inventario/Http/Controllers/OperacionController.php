<?php

namespace App\Modules\Inventario\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Core\Tenancy\EmpresaContext;
use App\Http\Controllers\Controller;
use App\Models\OperacionInventario;
use App\Modules\Inventario\Services\RegistrarOperacion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Validation\Rule;

final class OperacionController extends Controller
{
    private const RELACIONES = ['almacen:id,nombre', 'destino:id,nombre', 'usuario:id,name'];

    public function __construct(private readonly EmpresaContext $context) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $f = $request->validate(['tipo' => ['nullable', Rule::in(array_keys(OperacionInventario::PERMISOS))]]);
        $query = OperacionInventario::query()->with(self::RELACIONES)
            ->when($f['tipo'] ?? null, fn ($q, $v) => $q->where('tipo', $v));

        return JsonResource::collection(ListQuery::paginate($query, $request, ['numero', 'observacion'], ['numero'], '-numero'));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $operacion = OperacionInventario::query()
            ->with([...self::RELACIONES, 'movimientos.producto:id,sku,nombre,unidad'])->findOrFail($id);
        InventarioController::ocultarCostos($request, $operacion->movimientos);

        return response()->json(['data' => $operacion]);
    }

    public function store(Request $request, RegistrarOperacion $registrar): JsonResponse
    {
        $tipo = $request->validate(['tipo' => ['required', 'string', Rule::in(array_keys(OperacionInventario::PERMISOS))]])['tipo'];
        abort_unless($request->user()->can(OperacionInventario::PERMISOS[$tipo]), 403);

        $empresaId = $this->context->id();
        $almacen = Rule::exists('almacenes', 'id')->where('empresa_id', $empresaId)->where('activo', true);
        $conteo = $tipo === OperacionInventario::CONTEO;
        $numero = ['numeric', 'decimal:0,6', 'max:999999999'];

        $d = $request->validate([
            'almacen_id' => ['required', 'integer', $almacen],
            'almacen_destino_id' => $tipo === OperacionInventario::TRANSFERENCIA
                ? ['required', 'integer', 'different:almacen_id', $almacen] : ['exclude'],
            // Una entrada o salida manual debe explicar su motivo.
            'observacion' => [in_array($tipo, [OperacionInventario::ENTRADA, OperacionInventario::SALIDA], true) ? 'required' : 'nullable', 'string', 'max:250'],
            'items' => ['required', 'array', 'list', 'min:1', 'max:200'],
            'items.*.producto_id' => ['required', 'integer', 'distinct',
                Rule::exists('productos', 'id')->where('empresa_id', $empresaId)->where('tipo', 'bien')],
            'items.*.cantidad' => ['required', ...$numero, $conteo ? 'min:0' : 'gt:0'],
            'items.*.cantidad_sistema' => $conteo ? ['required', ...$numero, 'min:0'] : ['exclude'],
            'items.*.costo_unitario' => ['nullable', ...$numero, 'min:0'],
        ]);

        return response()->json(['data' => $registrar->ejecutar(['tipo' => $tipo, ...$d], $request->user())->load(self::RELACIONES)], 201);
    }
}
