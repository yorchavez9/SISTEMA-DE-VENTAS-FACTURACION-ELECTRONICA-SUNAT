<?php

namespace App\Modules\Importacion\Services;

use App\Models\Categoria;
use App\Models\Marca;
use App\Models\Producto;
use App\Models\TasaTributaria;
use App\Models\User;
use App\Modules\Catalogo\Services\GestorProducto;
use App\Modules\Catalogo\Support\CatalogosSunat;
use App\Modules\Importacion\Support\LibroExcel;
use Illuminate\Database\Eloquent\Model;

/** El ISC y los precios por lista no se importan: se conservan los que tenga el producto. */
final class ImportadorProductos extends Importador
{
    private const TIPOS = ['bien' => 'Producto', 'servicio' => 'Servicio'];

    /** @var array<string, int>|null código => id */
    private ?array $detracciones = null;

    public function __construct(LibroExcel $libro, private readonly GestorProducto $gestor)
    {
        parent::__construct($libro);
    }

    public function columnas(User $user): array
    {
        $lista = fn (array $c) => implode(', ', array_map(fn ($k, $v) => "{$k} = {$v}", array_keys($c), $c));
        $columnas = [
            'sku' => ['titulo' => 'Código interno', 'ayuda' => 'Identifica al producto. Si lo deja vacío se busca por código de barras o por nombre; si no existe, se genera uno.'],
            'nombre' => ['titulo' => 'Nombre', 'ayuda' => 'Nombre del producto o servicio.', 'obligatoria' => true],
            'tipo' => ['titulo' => 'Tipo', 'ayuda' => 'Producto o Servicio. Vacío = Producto.'],
            'unidad' => ['titulo' => 'Unidad', 'ayuda' => 'Código o nombre. Vacío = NIU, o ZZ si es servicio. Valores: '.$lista(CatalogosSunat::UNIDADES).'.'],
            'categoria' => ['titulo' => 'Categoría', 'ayuda' => 'Si no existe, se crea.'],
            'marca' => ['titulo' => 'Marca', 'ayuda' => 'Si no existe, se crea.'],
            'codigo_barras' => ['titulo' => 'Código de barras', 'ayuda' => 'Si empieza con cero, dé formato de texto a la celda.'],
            'precio_venta' => ['titulo' => 'Precio de venta', 'ayuda' => 'En soles y con impuestos. Punto decimal, sin separador de miles.', 'obligatoria' => true],
            'precio_compra' => ['titulo' => 'Precio de compra', 'ayuda' => 'En soles y con impuestos.'],
            'stock_minimo' => ['titulo' => 'Stock mínimo', 'ayuda' => 'Solo para productos.'],
            'tip_afe_igv' => ['titulo' => 'Afectación IGV', 'ayuda' => 'Código o nombre. Vacío = 10. Valores: '.$lista(CatalogosSunat::AFECTACIONES).'.'],
            'cod_producto_sunat' => ['titulo' => 'Código producto SUNAT', 'ayuda' => '8 dígitos.'],
            'detraccion' => ['titulo' => 'Código de detracción', 'ayuda' => 'Código SUNAT del bien o servicio sujeto a detracción, por ejemplo 037.'],
            'sujeto_percepcion' => ['titulo' => 'Sujeto a percepción', 'ayuda' => 'Sí o No. Vacío = No.'],
            'afecto_icbper' => ['titulo' => 'Bolsa plástica', 'ayuda' => 'Sí o No (ICBPER). Vacío = No.'],
            'activo' => ['titulo' => 'Activo', 'ayuda' => 'Sí o No. Vacío = Sí.'],
        ];
        if (! $user->can('productos.ver_costos')) {
            unset($columnas['precio_compra']);
        }

        return $columnas;
    }

    protected function log(): string
    {
        return 'productos';
    }

    protected function buscar(array $fila): ?Model
    {
        foreach (['sku', 'codigo_barras', 'nombre'] as $campo) {
            if ($valor = $this->texto($fila[$campo] ?? null)) {
                return Producto::query()->where($campo, $valor)->first();
            }
        }

        return null;
    }

    protected function guardar(array $fila, ?Model $actual): Model
    {
        $v = fn (string $columna) => $fila[$columna] ?? null;
        $tipo = $this->opcion($v('tipo'), self::TIPOS, 'Tipo');

        $celdas = [
            'sku' => $this->texto($v('sku')),
            'nombre' => $this->texto($v('nombre')),
            'tipo' => $tipo,
            'unidad' => $this->opcion($v('unidad'), CatalogosSunat::UNIDADES, 'Unidad'),
            'categoria_id' => $this->clasificacion(Categoria::class, $v('categoria'), 'Categoría'),
            'marca_id' => $this->clasificacion(Marca::class, $v('marca'), 'Marca'),
            'codigo_barras' => $this->texto($v('codigo_barras')),
            'precio_venta' => $this->texto($v('precio_venta')),
            'precio_compra' => $this->texto($v('precio_compra')),
            'stock_minimo' => $this->texto($v('stock_minimo')),
            'tip_afe_igv' => $this->opcion($v('tip_afe_igv'), CatalogosSunat::AFECTACIONES, 'Afectación IGV'),
            'cod_producto_sunat' => $this->texto($v('cod_producto_sunat')),
            'detraccion_tasa_id' => $this->detraccion($this->codigo($v('detraccion'), 3)),
            'sujeto_percepcion' => $this->siNo($v('sujeto_percepcion'), 'Sujeto a percepción'),
            'afecto_icbper' => $this->siNo($v('afecto_icbper'), 'Bolsa plástica'),
            'activo' => $this->siNo($v('activo'), 'Activo'),
        ];
        $base = $actual?->only($actual->getFillable()) ?? [
            'tipo' => 'bien', 'unidad' => $tipo === 'servicio' ? 'ZZ' : 'NIU', 'tip_afe_igv' => '10',
            'sujeto_percepcion' => false, 'afecto_icbper' => false, 'activo' => true,
        ];
        $datos = [...$base, ...array_filter($celdas, fn ($x) => $x !== null), 'precios' => []];
        $conCostos = $this->user->can('productos.ver_costos');

        return $actual instanceof Producto
            ? $this->gestor->actualizar($actual, $datos, $conCostos, conPrecios: false)
            : $this->gestor->crear($datos, $conCostos);
    }

    /** @param class-string<Categoria|Marca> $modelo */
    private function clasificacion(string $modelo, string|int|float|bool|null $valor, string $columna): ?int
    {
        $nombre = $this->texto($valor);
        if ($nombre === null) {
            return null;
        }
        if (mb_strlen($nombre) > 100) {
            $this->error("{$columna}: máximo 100 caracteres.");
        }

        return $modelo::firstOrCreate(['nombre' => $nombre])->id;
    }

    private function detraccion(?string $codigo): ?int
    {
        $this->detracciones ??= TasaTributaria::query()->where('tipo', 'detraccion')->pluck('id', 'codigo')->all();

        return $codigo === null ? null : ($this->detracciones[$codigo] ?? $this->error("Código de detracción: \"{$codigo}\" no existe."));
    }
}
