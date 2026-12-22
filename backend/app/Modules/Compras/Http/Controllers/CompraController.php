<?php

namespace App\Modules\Compras\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Core\Tenancy\EmpresaContext;
use App\Http\Controllers\Controller;
use App\Models\Almacen;
use App\Models\CajaMovimiento;
use App\Models\Compra;
use App\Models\OrdenCompra;
use App\Models\Producto;
use App\Modules\Caja\Services\Tesoreria;
use App\Modules\Compras\Services\RegistrarCompra;
use App\Modules\Cuentas\Services\Pagos;
use App\Modules\Organizacion\Support\AlmacenesPermitidos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Validation\Rule;

final class CompraController extends Controller
{
    public function __construct(private readonly EmpresaContext $context, private readonly Pagos $pagos) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $f = $request->validate([
            'tipo' => ['nullable', Rule::in(Compra::TIPOS)], 'desde' => ['nullable', 'date_format:Y-m-d'], 'hasta' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $query = Compra::query()->with('almacen:id,nombre')
            ->when($f['tipo'] ?? null, fn ($q, $v) => $q->where('tipo_comprobante', $v))
            ->when($f['desde'] ?? null, fn ($q, $v) => $q->whereDate('fecha_emision', '>=', $v))
            ->when($f['hasta'] ?? null, fn ($q, $v) => $q->whereDate('fecha_emision', '<=', $v));
        $pagina = ListQuery::paginate($query, $request, ['numero', 'proveedor_nombre', 'proveedor_num_doc'], ['fecha_emision', 'total', 'id'], '-id');

        return JsonResource::collection($pagina->through(fn (Compra $c) => $this->ocultar($request, $c)));
    }

    public function opciones(Request $request, Tesoreria $tesoreria): JsonResponse
    {
        return response()->json(['data' => [
            'almacenes' => app(AlmacenesPermitidos::class)->filtrar(Almacen::query(), $request->user())->with('sucursal:id,nombre')->where('activo', true)->orderByDesc('es_principal')->orderBy('nombre')->get(['id', 'nombre', 'sucursal_id']),
            'credito_fiscal' => $this->context->require()->tax_regime !== 'rus',
            'puede_pagar' => $request->user()->can('cuentas.pagar') && $tesoreria->turnoAbierto($request->user()) !== null,
        ]]);
    }

    /** Bienes y servicios que se pueden comprar. */
    public function productos(Request $request): AnonymousResourceCollection
    {
        $pagina = ListQuery::paginate(Producto::query()->where('activo', true), $request, ['nombre', 'sku', 'codigo_barras'], ['nombre'], 'nombre');

        return JsonResource::collection($pagina->through(fn (Producto $p) => [
            ...$p->only(['id', 'sku', 'nombre', 'unidad', 'tipo']), 'gravado' => str_starts_with($p->tip_afe_igv, '1'),
        ]));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        abort_unless($request->user()->canAny(['compras.ver', 'cuentas.ver']), 403);

        return response()->json(['data' => $this->cargar($request, $id)]);
    }

    public function store(Request $request, RegistrarCompra $registrar): JsonResponse
    {
        $empresaId = $this->context->id();
        $d = $request->validate([
            'almacen_id' => ['required', 'integer', Rule::exists('almacenes', 'id')->where('empresa_id', $empresaId)->where('activo', true)],
            'tercero_id' => ['required', 'integer', Rule::exists('terceros', 'id')->where('empresa_id', $empresaId)->where('es_proveedor', true)->where('activo', true)],
            'tipo_comprobante' => ['required', Rule::in(Compra::TIPOS)],
            'serie' => ['required', 'string', 'regex:/^[A-Za-z0-9]{1,4}$/'],
            'correlativo' => ['required', 'string', 'regex:/^0*[1-9]\d{0,9}$/', 'max:10'],
            'fecha_emision' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'forma_pago' => ['required', Rule::in(['contado', 'credito'])],
            'fecha_vencimiento' => ['required_if:forma_pago,credito', 'nullable', 'date_format:Y-m-d', 'after_or_equal:fecha_emision'],
            'credito_fiscal' => ['required', 'boolean'],
            'tasa_igv' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:18'],
            'precios_con_igv' => ['required', 'boolean'],
            'total_documento' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999999'],
            'observacion' => ['nullable', 'string', 'max:250'],
            'orden_compra_id' => ['nullable', 'integer'],
            'items' => ['required', 'array', 'list', 'min:1', 'max:200'],
            'items.*.producto_id' => ['required', 'integer', 'distinct', Rule::exists('productos', 'id')->where('empresa_id', $empresaId)],
            'items.*.cantidad' => ['required', 'numeric', 'decimal:0,6', 'gt:0', 'max:999999999'],
            'items.*.precio' => ['required', 'numeric', 'decimal:0,6', 'min:0', 'max:999999999'],
            'items.*.gravado' => ['required', 'boolean'],
            'pago' => ['nullable', 'array', 'prohibited_if:forma_pago,credito'],
            'pago.metodo' => ['required_with:pago', Rule::in(CajaMovimiento::METODOS)],
            'pago.referencia' => ['nullable', 'string', 'max:50'],
            'pago.sin_retencion' => ['nullable', Rule::in(array_keys(Pagos::EXCLUSIONES))],
        ], [], ['tercero_id' => 'proveedor', 'correlativo' => 'número', 'items.*.precio' => 'precio', 'total_documento' => 'total', 'observacion' => 'observación']);
        abort_if(($d['pago'] ?? null) && ! $request->user()->can('cuentas.pagar'), 403, 'No tiene permiso para registrar pagos.');

        return response()->json(['data' => $this->cargar($request, $registrar->ejecutar($d, $request->user())->id)], 201);
    }

    public function anular(Request $request, int $id, RegistrarCompra $registrar): JsonResponse
    {
        $motivo = $request->validate(['motivo' => ['required', 'string', 'min:3', 'max:250']])['motivo'];
        $registrar->anular($id, $motivo, $request->user());

        return response()->json(['data' => $this->cargar($request, $id)]);
    }

    private function cargar(Request $request, int $id): Compra
    {
        $c = Compra::query()->with(['items', 'almacen:id,nombre', 'usuario:id,name', 'pagos.usuario:id,name', 'retenciones'])->findOrFail($id);
        $c->setAttribute('orden', OrdenCompra::query()->where('compra_id', $c->id)->first(['id', 'numero'])?->only(['id', 'codigo']));
        $c->setAttribute('saldo', $c->estado === 'registrada' ? (string) $this->pagos->saldo($c) : '0.00');
        // Porcentaje que se retendrá en el próximo pago, si corresponde.
        $c->setAttribute('retencion', $c->estado === 'registrada' ? $this->pagos->tasaRetencion($c)?->porcentaje : null);

        return $this->ocultar($request, $c);
    }

    /** El almacenero ve qué llegó, pero no cuánto costó. */
    private function ocultar(Request $request, Compra $c): Compra
    {
        if ($request->user()->canAny(['productos.ver_costos', 'cuentas.ver', 'compras.crear'])) {
            return $c;
        }
        if ($c->relationLoaded('items')) {
            $c->items->each->makeHidden(['valor', 'igv', 'total', 'costo_unitario']);
        }

        return $c->makeHidden(['gravadas', 'no_gravadas', 'igv', 'redondeo', 'total', 'saldo', 'pagos', 'retenciones', 'retencion']);
    }
}
