<?php

namespace App\Modules\Compras\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Core\Tenancy\EmpresaContext;
use App\Http\Controllers\Controller;
use App\Models\OrdenCompra;
use App\Models\Tercero;
use App\Modules\Compras\Services\OrdenesCompra;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Validation\Rule;

final class OrdenCompraController extends Controller
{
    public function __construct(private readonly OrdenesCompra $ordenes, private readonly EmpresaContext $context) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $f = $request->validate([
            'estado' => ['nullable', Rule::in([OrdenCompra::EMITIDA, OrdenCompra::RECIBIDA, OrdenCompra::ANULADA])],
            'tercero_id' => ['nullable', 'integer'],
        ]);
        $query = OrdenCompra::query()->with(['almacen:id,nombre', 'compra:id,numero'])
            ->when($f['estado'] ?? null, fn ($q, $v) => $q->where('estado', $v))
            ->when($f['tercero_id'] ?? null, fn ($q, $v) => $q->where('tercero_id', $v));
        $buscar = trim((string) $request->query('search', ''));
        if (preg_match('/^(?:OC-?)?0*(\d{1,9})$/i', $buscar, $m)) {
            // Por número: OC-000012, OC12 o 12.
            $query->where(fn ($q) => $q->where('numero', (int) $m[1])->orWhere('proveedor_num_doc', 'like', "%{$buscar}%"));
            $request->query->remove('search');
        }

        return JsonResource::collection(ListQuery::paginate($query, $request, ['proveedor_nombre', 'proveedor_num_doc'], ['id', 'numero', 'fecha_emision', 'total'], '-id'));
    }

    public function show(int $id): JsonResponse
    {
        $o = OrdenCompra::query()->with(['items.producto:id,tip_afe_igv', 'almacen:id,nombre', 'compra:id,numero', 'usuario:id,name'])->findOrFail($id);
        // Para llevarla a la compra: los productos con IGV.
        $o->items->each(fn ($i) => $i->setAttribute('gravado', str_starts_with($i->producto->tip_afe_igv, '1'))->makeHidden('producto'));

        // Para imprimirla: los datos del emisor y la dirección del proveedor.
        $o->setAttribute('empresa', $this->context->require()->only(['ruc', 'razon_social', 'nombre_comercial', 'direccion', 'telefono', 'email']));
        $o->setAttribute('proveedor_direccion', Tercero::query()->whereKey($o->tercero_id)->value('direccion'));

        return response()->json(['data' => $o]);
    }

    public function store(Request $request): JsonResponse
    {
        $o = $this->ordenes->crear($this->validar($request), $request->user());

        return response()->json(['data' => $o->load('items')], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->ordenes->actualizar($id, $this->validar($request), $request->user())->load('items')]);
    }

    public function anular(Request $request, int $id): JsonResponse
    {
        $motivo = $request->validate(['motivo' => ['required', 'string', 'min:3', 'max:250']])['motivo'];

        return response()->json(['data' => $this->ordenes->anular($id, $motivo)]);
    }

    /** @return array<string, mixed> */
    private function validar(Request $request): array
    {
        $empresaId = $this->context->id();

        return $request->validate([
            'tercero_id' => ['required', 'integer', Rule::exists('terceros', 'id')->where('empresa_id', $empresaId)->where('es_proveedor', true)->where('activo', true)],
            'almacen_id' => ['required', 'integer', Rule::exists('almacenes', 'id')->where('empresa_id', $empresaId)->where('activo', true)],
            'fecha_entrega' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            'condiciones' => ['nullable', 'string', 'max:500'],
            'observacion' => ['nullable', 'string', 'max:250'],
            'items' => ['required', 'array', 'list', 'min:1', 'max:200'],
            'items.*.producto_id' => ['required', 'integer', 'distinct', Rule::exists('productos', 'id')->where('empresa_id', $empresaId)->where('activo', true)],
            'items.*.cantidad' => ['required', 'numeric', 'decimal:0,6', 'gt:0', 'max:999999999'],
            'items.*.precio' => ['required', 'numeric', 'decimal:0,6', 'min:0', 'max:999999999'],
        ], [], ['tercero_id' => 'proveedor', 'almacen_id' => 'almacén', 'fecha_entrega' => 'fecha de entrega', 'items.*.precio' => 'precio']);
    }
}
