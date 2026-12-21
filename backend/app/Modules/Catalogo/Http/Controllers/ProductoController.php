<?php

namespace App\Modules\Catalogo\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Core\Tenancy\EmpresaContext;
use App\Http\Controllers\Controller;
use App\Models\Categoria;
use App\Models\Empresa;
use App\Models\ListaPrecio;
use App\Models\Marca;
use App\Models\Producto;
use App\Models\TasaTributaria;
use App\Modules\Catalogo\Support\CatalogosSunat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class ProductoController extends Controller
{
    public function __construct(private readonly EmpresaContext $context) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $f = $request->validate([
            'tipo' => ['nullable', Rule::in(['bien', 'servicio'])],
            'categoria_id' => ['nullable', 'integer'],
        ]);
        $query = Producto::query()->with(['categoria:id,nombre', 'marca:id,nombre', 'precios'])
            ->when($f['tipo'] ?? null, fn ($q, $v) => $q->where('tipo', $v))
            ->when($f['categoria_id'] ?? null, fn ($q, $v) => $q->where('categoria_id', $v));
        $pagina = ListQuery::paginate($query, $request, ['nombre', 'sku', 'codigo_barras'], ['nombre', 'sku', 'precio_venta'], 'nombre');

        return JsonResource::collection($pagina->through(fn (Producto $p) => $this->visible($request, $p)));
    }

    /** Todo lo que necesita el formulario, en una sola llamada. */
    public function opciones(): JsonResponse
    {
        return response()->json(['data' => [
            'unidades' => CatalogosSunat::opciones(CatalogosSunat::UNIDADES),
            'afectaciones' => CatalogosSunat::opciones(CatalogosSunat::AFECTACIONES),
            'sistemas_isc' => CatalogosSunat::opciones(CatalogosSunat::SISTEMAS_ISC),
            'categorias' => Categoria::query()->orderBy('nombre')->get(['id', 'nombre']),
            'marcas' => Marca::query()->orderBy('nombre')->get(['id', 'nombre']),
            'listas_precio' => ListaPrecio::query()->orderBy('nombre')->get(['id', 'nombre']),
            'detracciones' => TasaTributaria::query()->where('tipo', 'detraccion')->orderBy('codigo')
                ->get(['id', 'codigo', 'descripcion', 'porcentaje', 'activo']),
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        [$datos, $precios] = $this->validar($request);
        $producto = DB::transaction(function () use ($datos, $precios): Producto {
            $datos['sku'] ??= $this->siguienteSku();
            $producto = Producto::create($datos);
            $producto->precios()->createMany($precios);

            return $producto;
        });

        return response()->json(['data' => $this->visible($request, $this->cargar($producto->id))], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $producto = Producto::findOrFail($id);
        [$datos, $precios] = $this->validar($request, $producto);
        $datos['sku'] ??= $producto->sku;

        DB::transaction(function () use ($producto, $datos, $precios): void {
            $producto->update($datos);
            $this->reemplazarPrecios($producto, $precios);
        });

        return response()->json(['data' => $this->visible($request, $this->cargar($id))]);
    }

    // Desde F3, las claves foráneas de stock y comprobantes impedirán borrar productos con movimientos.
    public function destroy(int $id): JsonResponse
    {
        Producto::findOrFail($id)->delete();

        return response()->json(['message' => 'Producto eliminado.']);
    }

    private function cargar(int $id): Producto
    {
        return Producto::query()->with(['categoria:id,nombre', 'marca:id,nombre', 'precios'])->findOrFail($id);
    }

    private function visible(Request $request, Producto $producto): Producto
    {
        return $request->user()->can('productos.ver_costos') ? $producto : $producto->makeHidden('precio_compra');
    }

    /** Correlativo por empresa; el bloqueo evita que dos altas simultáneas obtengan el mismo. */
    private function siguienteSku(): string
    {
        Empresa::query()->whereKey($this->context->id())->lockForUpdate()->first();
        $n = Producto::query()->count();
        do {
            $sku = 'P'.str_pad((string) ++$n, 5, '0', STR_PAD_LEFT);
        } while (Producto::query()->where('sku', $sku)->exists());

        return $sku;
    }

    /** @param list<array<string, mixed>> $nuevos */
    private function reemplazarPrecios(Producto $producto, array $nuevos): void
    {
        $foto = fn () => $producto->precios()->get(['lista_precio_id', 'cantidad_minima', 'precio'])->toArray();
        $antes = $foto();
        $producto->precios()->delete();
        $producto->precios()->createMany($nuevos);
        $despues = $foto();

        if ($antes !== $despues) {
            activity('productos')->performedOn($producto)->event('updated')
                ->withProperties(['old' => ['precios' => $antes], 'attributes' => ['precios' => $despues]])
                ->log('Precios por lista actualizados');
        }
    }

    /** @return array{0: array<string, mixed>, 1: list<array<string, mixed>>} datos del producto y precios por lista */
    private function validar(Request $request, ?Producto $actual = null): array
    {
        $empresaId = $this->context->id();
        $unico = fn () => Rule::unique('productos')->where('empresa_id', $empresaId)->ignore($actual?->id);
        $propio = fn (string $tabla) => Rule::exists($tabla, 'id')->where('empresa_id', $empresaId);
        $precio = ['numeric', 'decimal:0,6', 'min:0', 'max:999999999'];

        $d = $request->validate([
            'tipo' => ['required', Rule::in(['bien', 'servicio'])],
            'sku' => ['nullable', 'string', 'max:30', $unico()],
            'codigo_barras' => ['nullable', 'string', 'max:50', $unico()],
            'nombre' => ['required', 'string', 'max:250'],
            'categoria_id' => ['nullable', 'integer', $propio('categorias')],
            'marca_id' => ['nullable', 'integer', $propio('marcas')],
            'unidad' => ['required', 'string', Rule::in(CatalogosSunat::codigos(CatalogosSunat::UNIDADES))],
            'cod_producto_sunat' => ['nullable', 'digits:8'],
            'tip_afe_igv' => ['required', 'string', Rule::in(CatalogosSunat::codigos(CatalogosSunat::AFECTACIONES))],
            'tip_sis_isc' => ['nullable', 'string', Rule::in(CatalogosSunat::codigos(CatalogosSunat::SISTEMAS_ISC))],
            'porcentaje_isc' => ['nullable', 'required_with:tip_sis_isc', 'numeric', 'gt:0', 'max:999'],
            'afecto_icbper' => ['required', 'boolean'],
            'detraccion_tasa_id' => ['nullable', 'integer', Rule::exists('tasas_tributarias', 'id')->where('tipo', 'detraccion')
                // Una tasa desactivada no se puede elegir, pero no impide editar el producto que ya la tenía.
                ->where(fn ($q) => $q->where('activo', true)->orWhere('id', $actual?->detraccion_tasa_id))],
            'sujeto_percepcion' => ['required', 'boolean'],
            'precio_venta' => ['required', ...$precio],
            'precio_compra' => ['nullable', ...$precio],
            'stock_minimo' => ['nullable', ...$precio],
            'activo' => ['required', 'boolean'],
            'precios' => ['present', 'array', 'max:50'],
            'precios.*.lista_precio_id' => ['required', 'integer', $propio('listas_precio')],
            'precios.*.cantidad_minima' => ['required', 'numeric', 'decimal:0,6', 'gt:0', 'max:999999999'],
            'precios.*.precio' => ['required', ...$precio],
        ]);

        $this->sinRepetidos($d['precios']);
        $d['stock_minimo'] = $d['tipo'] === 'bien' ? ($d['stock_minimo'] ?? 0) : 0;
        if (empty($d['tip_sis_isc'])) {
            $d['tip_sis_isc'] = $d['porcentaje_isc'] = null;
        }
        // Quien no puede ver el costo tampoco lo cambia (ni lo borra por enviarlo vacío).
        if (! $request->user()->can('productos.ver_costos')) {
            unset($d['precio_compra']);
        }

        return [Arr::except($d, 'precios'), $d['precios']];
    }

    /** @param list<array<string, mixed>> $precios */
    private function sinRepetidos(array $precios): void
    {
        $vistos = [];
        foreach ($precios as $i => $p) {
            $clave = $p['lista_precio_id'].'|'.(float) $p['cantidad_minima'];
            if (isset($vistos[$clave])) {
                throw ValidationException::withMessages(["precios.{$i}.cantidad_minima" => 'Ya hay un precio de esa lista para esa cantidad.']);
            }
            $vistos[$clave] = true;
        }
    }
}
