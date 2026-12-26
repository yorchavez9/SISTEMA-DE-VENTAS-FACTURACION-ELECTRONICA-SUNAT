<?php

namespace Database\Seeders;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Almacen;
use App\Models\Categoria;
use App\Models\Empresa;
use App\Models\Marca;
use App\Models\MovimientoInventario;
use App\Models\OperacionInventario;
use App\Models\Producto;
use App\Models\User;
use App\Modules\Catalogo\Services\GestorProducto;
use App\Modules\Inventario\Services\RegistrarOperacion;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Catálogo de demostración para probar ventas: categorías, marcas, productos y stock inicial en el almacén principal.
 *
 * No corre con `migrate --seed`: se ejecuta a mano y solo fuera de producción.
 *
 *   DEMO_RUC=20123456789 php artisan db:seed --class=DemoVentasSeeder
 *
 * Usa los mismos servicios que la aplicación (validación del producto y operación de inventario "inicial"),
 * así que el kardex y el costo promedio quedan como si se hubieran cargado desde la pantalla.
 * Se puede repetir: omite los productos cuyo código de barras ya existe y no duplica el stock inicial.
 */
class DemoVentasSeeder extends Seeder
{
    /**
     * Códigos de barras del rango 200–299 (GS1, uso interno de tienda): no chocan con productos reales.
     *
     * @var list<array{0: string, 1: string, 2: ?string, 3: string, 4: string, 5: string, 6: float, 7: float, 8: float, 9: float}>
     *                                                                                                                             [categoría, nombre, marca, unidad, afectación IGV, código, precio venta, costo, stock, stock mínimo]
     */
    private const PRODUCTOS = [
        ['Abarrotes', 'Arroz extra 5 kg', 'Costeño', 'NIU', '10', '2000000000011', 24.90, 19.50, 40, 8],
        ['Abarrotes', 'Azúcar rubia 1 kg', 'Dulfina', 'KGM', '10', '2000000000028', 4.20, 3.30, 60, 12],
        ['Abarrotes', 'Aceite vegetal 1 L', 'Primor', 'BO', '10', '2000000000035', 10.50, 8.20, 36, 6],
        ['Abarrotes', 'Fideo spaghetti 500 g', 'Don Vittorio', 'PK', '10', '2000000000042', 3.80, 2.70, 80, 15],
        ['Abarrotes', 'Atún en trozos 170 g', 'Florida', 'NIU', '10', '2000000000059', 6.50, 4.90, 48, 10],
        ['Abarrotes', 'Leche evaporada 400 g', 'Gloria', 'NIU', '10', '2000000000066', 4.30, 3.40, 96, 24],
        ['Bebidas', 'Gaseosa 500 ml', 'Inca Kola', 'BO', '10', '2000000000073', 3.00, 2.10, 72, 24],
        ['Bebidas', 'Gaseosa 1.5 L', 'Coca-Cola', 'BO', '10', '2000000000080', 7.50, 5.60, 30, 6],
        ['Bebidas', 'Agua mineral sin gas 625 ml', 'San Luis', 'BO', '10', '2000000000097', 2.00, 1.20, 100, 24],
        ['Bebidas', 'Jugo de naranja 1 L', 'Frugos', 'NIU', '10', '2000000000103', 5.90, 4.30, 24, 6],
        ['Bebidas', 'Café instantáneo 200 g', 'Altomayo', 'NIU', '10', '2000000000110', 22.90, 17.80, 15, 4],
        ['Limpieza', 'Detergente en polvo 2 kg', 'Bolívar', 'BG', '10', '2000000000127', 27.50, 21.40, 20, 5],
        ['Limpieza', 'Lejía 1 L', 'Clorox', 'BO', '10', '2000000000134', 4.50, 3.20, 30, 6],
        ['Limpieza', 'Lavavajilla en pasta 500 g', 'Sapolio', 'NIU', '10', '2000000000141', 6.90, 5.00, 25, 5],
        ['Limpieza', 'Papel higiénico x 4 rollos', 'Elite', 'PK', '10', '2000000000158', 7.80, 5.90, 40, 8],
        ['Cuidado personal', 'Shampoo 400 ml', 'Head & Shoulders', 'BO', '10', '2000000000165', 19.90, 15.10, 18, 4],
        ['Cuidado personal', 'Jabón de tocador 90 g', 'Protex', 'NIU', '10', '2000000000172', 3.50, 2.40, 60, 12],
        ['Cuidado personal', 'Pasta dental 90 g', 'Colgate', 'NIU', '10', '2000000000189', 5.50, 3.90, 45, 10],
        ['Ropa', 'Polo algodón cuello redondo', null, 'NIU', '10', '2000000000196', 35.00, 18.00, 30, 5],
        ['Ropa', 'Jean clásico', null, 'NIU', '10', '2000000000202', 89.90, 52.00, 15, 3],
        ['Ropa', 'Medias deportivas x 3 pares', null, 'PK', '10', '2000000000219', 19.90, 10.50, 25, 5],
        ['Útiles de oficina', 'Papel bond A4 x 500 hojas', 'Atlas', 'PK', '10', '2000000000226', 18.50, 13.80, 30, 6],
        ['Útiles de oficina', 'Lapicero azul x 12', 'Faber-Castell', 'BX', '10', '2000000000233', 12.00, 8.40, 20, 4],
        ['Útiles de oficina', 'Cuaderno A4 cuadriculado 100 hojas', 'Standford', 'NIU', '10', '2000000000240', 8.90, 6.10, 40, 8],
        ['Tecnología', 'Mouse inalámbrico', 'Logitech', 'NIU', '10', '2000000000257', 49.90, 32.00, 12, 3],
        ['Tecnología', 'Memoria USB 64 GB', 'Kingston', 'NIU', '10', '2000000000264', 39.90, 25.50, 15, 3],
        ['Tecnología', 'Cable USB tipo C 1 m', null, 'NIU', '10', '2000000000271', 15.00, 7.80, 25, 5],
        // Exonerado de IGV (libros), para probar ventas con varias afectaciones.
        ['Libros', 'Libro de lectura escolar', null, 'NIU', '20', '2000000000288', 25.00, 16.00, 20, 4],
    ];

    /** Servicios (no controlan stock): [nombre, código, precio]. */
    private const SERVICIOS = [
        ['Servicio de delivery', 'SERV-DELIVERY', 8.00],
        ['Servicio técnico por hora', 'SERV-TECNICO', 60.00],
    ];

    public function run(EmpresaContext $context, GestorProducto $productos, RegistrarOperacion $inventario): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('El catálogo de demostración no se carga en producción.');
        }

        $empresa = $this->empresa();
        $context->run($empresa, function () use ($empresa, $productos, $inventario): void {
            $almacen = Almacen::query()->orderBy('id')->firstOrFail();
            $usuario = $this->administrador($empresa);

            $nuevos = 0;
            $iniciales = [];
            foreach (self::PRODUCTOS as [$categoria, $nombre, $marca, $unidad, $afectacion, $codigo, $precio, $costo, $stock, $minimo]) {
                $producto = Producto::query()->where('codigo_barras', $codigo)->first() ?? $productos->crear([
                    'tipo' => 'bien', 'codigo_barras' => $codigo, 'nombre' => $nombre, 'unidad' => $unidad,
                    'categoria_id' => Categoria::query()->firstOrCreate(['nombre' => $categoria])->id,
                    'marca_id' => $marca === null ? null : Marca::query()->firstOrCreate(['nombre' => $marca])->id,
                    'tip_afe_igv' => $afectacion, 'afecto_icbper' => false, 'sujeto_percepcion' => false,
                    'precio_venta' => $precio, 'precio_compra' => $costo, 'stock_minimo' => $minimo, 'activo' => true, 'precios' => [],
                ], conCostos: true);
                $nuevos += (int) $producto->wasRecentlyCreated;

                // El stock inicial solo entra si el producto aún no tiene movimientos en ese almacén (igual que en la pantalla).
                if (! MovimientoInventario::query()->where(['almacen_id' => $almacen->id, 'producto_id' => $producto->id])->exists()) {
                    $iniciales[] = ['producto_id' => $producto->id, 'cantidad' => $stock, 'costo_unitario' => $costo];
                }
            }

            foreach (self::SERVICIOS as [$nombre, $codigo, $precio]) {
                if (! Producto::query()->where('sku', $codigo)->exists()) {
                    $productos->crear([
                        'tipo' => 'servicio', 'sku' => $codigo, 'nombre' => $nombre, 'unidad' => 'ZZ',
                        'categoria_id' => Categoria::query()->firstOrCreate(['nombre' => 'Servicios'])->id,
                        'tip_afe_igv' => '10', 'afecto_icbper' => false, 'sujeto_percepcion' => false,
                        'precio_venta' => $precio, 'activo' => true, 'precios' => [],
                    ], conCostos: true);
                    $nuevos++;
                }
            }

            if ($iniciales !== []) {
                $inventario->ejecutar([
                    'tipo' => OperacionInventario::INICIAL, 'almacen_id' => $almacen->id,
                    'observacion' => 'Stock inicial del catálogo de demostración', 'items' => $iniciales,
                ], $usuario);
            }

            $this->command?->info("{$empresa->razon_social}: {$nuevos} productos nuevos, stock inicial para ".count($iniciales)." en {$almacen->nombre}.");
        });
    }

    private function empresa(): Empresa
    {
        $ruc = env('DEMO_RUC');
        if ($ruc) {
            return Empresa::query()->where('ruc', $ruc)->firstOr(fn () => throw new RuntimeException("No existe una empresa con RUC {$ruc}."));
        }
        $empresas = Empresa::query()->get(['id', 'ruc', 'razon_social']);
        if ($empresas->count() !== 1) {
            $lista = $empresas->map(fn (Empresa $e) => "{$e->ruc} {$e->razon_social}")->implode(', ');
            throw new RuntimeException("Indique la empresa con DEMO_RUC. Empresas: {$lista}");
        }

        return $empresas->first();
    }

    /** La operación de inventario queda a nombre de un administrador activo de la empresa. */
    private function administrador(Empresa $empresa): User
    {
        $usuario = $empresa->usuarios()->wherePivot('estado', 'activo')->get()
            ->first(fn (User $u) => $u->hasRole(config('permisos.rol_administrador')));

        return $usuario ?? throw new RuntimeException('La empresa no tiene un administrador activo.');
    }
}
