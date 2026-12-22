<?php

namespace App\Modules\Catalogo\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Http\Controllers\Controller;
use App\Models\Categoria;
use App\Models\CompraItem;
use App\Models\ComprobanteItem;
use App\Models\CotizacionItem;
use App\Models\ListaPrecio;
use App\Models\Marca;
use App\Models\Producto;
use App\Models\TasaTributaria;
use App\Modules\Catalogo\Services\GestorProducto;
use App\Modules\Catalogo\Services\ImagenProducto;
use App\Modules\Catalogo\Support\CatalogosSunat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ProductoController extends Controller
{
    public function __construct(private readonly GestorProducto $gestor) {}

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
        $producto = $this->gestor->crear($request->all(), $request->user()->can('productos.ver_costos'));

        return response()->json(['data' => $this->visible($request, $this->cargar($producto->id))], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $this->gestor->actualizar(Producto::findOrFail($id), $request->all(), $request->user()->can('productos.ver_costos'));

        return response()->json(['data' => $this->visible($request, $this->cargar($id))]);
    }

    public function destroy(int $id): JsonResponse
    {
        $producto = Producto::findOrFail($id);
        abort_if($producto->movimientos()->exists() || ComprobanteItem::query()->where('producto_id', $id)->exists()
            || CompraItem::query()->where('producto_id', $id)->exists()
            || CotizacionItem::query()->where('producto_id', $id)->exists(), 422, 'El producto tiene ventas, compras, cotizaciones o movimientos de inventario. Desactívelo en lugar de eliminarlo.');
        DB::transaction(function () use ($producto): void {
            $producto->stocks()->delete(); // saldos en cero de conteos sin diferencia
            $producto->delete();
        });

        return response()->json(['message' => 'Producto eliminado.']);
    }

    public function subirImagen(Request $request, int $id, ImagenProducto $imagenes): JsonResponse
    {
        $request->validate(['imagen' => ['required', 'image', 'mimes:png,jpg,jpeg,webp', 'max:4096', 'dimensions:max_width=6000,max_height=6000']]);
        $imagenes->guardar(Producto::findOrFail($id), $request->file('imagen'));

        return response()->json(['data' => $this->visible($request, $this->cargar($id))]);
    }

    public function quitarImagen(Request $request, int $id, ImagenProducto $imagenes): JsonResponse
    {
        $imagenes->quitar(Producto::findOrFail($id));

        return response()->json(['data' => $this->visible($request, $this->cargar($id))]);
    }

    /** Ruta firmada y sin sesión (ver ImagenProducto::url): la firma impide adivinar archivos de otras empresas. */
    public function imagen(string $empresa, string $archivo): StreamedResponse
    {
        $ruta = "empresas/{$empresa}/productos/{$archivo}";
        abort_unless(Storage::exists($ruta), 404);

        return Storage::response($ruta, headers: ['Content-Type' => 'image/webp', 'Cache-Control' => 'public, max-age=31536000, immutable']);
    }

    private function cargar(int $id): Producto
    {
        return Producto::query()->with(['categoria:id,nombre', 'marca:id,nombre', 'precios'])->findOrFail($id);
    }

    private function visible(Request $request, Producto $producto): Producto
    {
        $producto->makeHidden('imagen_path')->setAttribute('imagen_url', ImagenProducto::url($producto->imagen_path));

        return $request->user()->can('productos.ver_costos') ? $producto : $producto->makeHidden('precio_compra');
    }
}
