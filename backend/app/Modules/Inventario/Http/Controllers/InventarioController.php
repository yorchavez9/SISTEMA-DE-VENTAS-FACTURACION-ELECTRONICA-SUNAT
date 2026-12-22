<?php

namespace App\Modules\Inventario\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Http\Controllers\Controller;
use App\Models\Almacen;
use App\Models\Compra;
use App\Models\Comprobante;
use App\Models\LiquidacionCompra;
use App\Models\MovimientoInventario;
use App\Models\OperacionInventario;
use App\Models\Producto;
use App\Models\Stock;
use App\Modules\Organizacion\Support\AlmacenesPermitidos;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Consultas de stock y kardex. Los costos solo se envían con productos.ver_costos. */
final class InventarioController extends Controller
{
    private const TOTAL = '(select coalesce(sum(s.cantidad), 0) from stocks s where s.producto_id = productos.id)';

    /** Para los selectores: quien maneja inventario puede no tener acceso a Sucursales. */
    /** Todos, porque el destino de una transferencia es libre; `permitido` marca con cuáles opera el usuario. */
    public function almacenes(Request $request, AlmacenesPermitidos $permitidos): JsonResponse
    {
        return response()->json(['data' => Almacen::query()->with('sucursal:id,nombre')
            ->orderByDesc('es_principal')->orderBy('nombre')->get(['id', 'sucursal_id', 'nombre', 'es_principal', 'activo'])
            ->each(fn (Almacen $a) => $a->setAttribute('permitido', $permitidos->puede($request->user(), $a->id)))]);
    }

    public function stocks(Request $request): AnonymousResourceCollection
    {
        $f = $request->validate([
            'almacen_id' => ['nullable', 'integer'],
            'estado' => ['nullable', Rule::in(['bajo', 'sin', 'con'])],
        ]);
        $costos = $request->user()->can('productos.ver_costos');
        $almacen = $f['almacen_id'] ?? null;
        $delAlmacen = fn ($q) => $q->when($almacen, fn ($q) => $q->where('almacen_id', $almacen));

        $query = Producto::query()->where('tipo', 'bien')
            ->select(['id', 'sku', 'codigo_barras', 'nombre', 'unidad', 'stock_minimo', 'activo'])
            ->selectRaw(self::TOTAL.' as total')
            ->with(['stocks' => fn ($q) => $q->select(['id', 'producto_id', 'almacen_id', 'cantidad', ...($costos ? ['costo_promedio'] : [])])])
            ->where(fn ($q) => $q->where('activo', true)->orWhereRaw(self::TOTAL.' > 0'))
            ->when($almacen, fn ($q) => $q->whereHas('stocks', $delAlmacen));
        match ($f['estado'] ?? null) {
            // El mínimo del producto se compara con la suma de todos los almacenes.
            'bajo' => $query->where('stock_minimo', '>', 0)->whereRaw(self::TOTAL.' <= stock_minimo'),
            'sin' => $almacen
                ? $query->whereDoesntHave('stocks', fn ($q) => $delAlmacen($q)->where('cantidad', '>', 0))
                : $query->whereRaw(self::TOTAL.' = 0'),
            'con' => $query->whereHas('stocks', fn ($q) => $delAlmacen($q)->where('cantidad', '>', 0)),
            default => null,
        };

        $pagina = ListQuery::paginate($query, $request, ['nombre', 'sku', 'codigo_barras'], ['nombre', 'sku'], 'nombre');
        $pagina->through(fn (Producto $p) => $p->mergeCasts(['total' => 'decimal:6']));

        return JsonResource::collection($pagina)->additional($costos ? [
            'valor_total' => round((float) $delAlmacen(Stock::query())->sum(DB::raw('cantidad * coalesce(costo_promedio, 0)')), 2),
        ] : []);
    }

    /** El saldo es por almacén, por eso ambos filtros son obligatorios. */
    public function kardex(Request $request): AnonymousResourceCollection
    {
        $f = $request->validate([
            'producto_id' => ['required', 'integer'],
            'almacen_id' => ['required', 'integer'],
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $query = MovimientoInventario::query()
            ->with(['usuario:id,name', 'documento' => fn (MorphTo $m) => $m->constrain([
                Comprobante::class => fn ($q) => $q->select(['id', 'numero', 'cliente_nombre as observacion']),
                Compra::class => fn ($q) => $q->select(['id', 'numero', 'proveedor_nombre as observacion']),
                LiquidacionCompra::class => fn ($q) => $q->select(['id', 'serie', 'correlativo', 'vendedor_nombre as observacion']),
                OperacionInventario::class => fn ($q) => $q->select(['id', 'numero', 'tipo', 'observacion']),
            ])])
            ->where(['producto_id' => $f['producto_id'], 'almacen_id' => $f['almacen_id']])
            ->when($f['desde'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', $v.' 00:00:00'))
            ->when($f['hasta'] ?? null, fn ($q, $v) => $q->where('created_at', '<=', $v.' 23:59:59'));

        return JsonResource::collection(self::ocultarCostos($request, ListQuery::paginate($query, $request, [], ['id'], '-id')));
    }

    /**
     * @template T of \Illuminate\Support\Collection|\Illuminate\Contracts\Pagination\LengthAwarePaginator
     *
     * @param  T  $movimientos
     * @return T
     */
    public static function ocultarCostos(Request $request, mixed $movimientos): mixed
    {
        if (! $request->user()->can('productos.ver_costos')) {
            foreach ($movimientos as $m) {
                $m->makeHidden(['costo_unitario', 'costo_total', 'saldo_costo_promedio']);
            }
        }

        return $movimientos;
    }
}
