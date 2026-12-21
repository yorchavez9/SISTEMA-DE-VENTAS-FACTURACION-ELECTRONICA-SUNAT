<?php

namespace Database\Seeders;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Categoria;
use App\Models\Empresa;
use App\Models\ListaPrecio;
use App\Models\Marca;
use App\Models\Producto;
use App\Models\TasaTributaria;
use Illuminate\Database\Seeder;

/**
 * Categorías, marcas, listas de precio y productos de la empresa demo.
 * Repetible: solo agrega lo que falta, sin pisar cambios hechos a mano.
 */
class CatalogoDemoSeeder extends Seeder
{
    // sku, código de barras, nombre, categoría, marca, unidad, compra, venta, stock mínimo, [extra], [lista => [desde => precio]]
    private const PRODUCTOS = [
        ['LAP-001', '2000000000015', 'Laptop 15.6" 16 GB RAM 512 GB SSD', 'Cómputo', 'TecnoAndes', 'NIU', 2100, 2799, 3, [], ['Mayorista' => [3 => 2650]]],
        ['MON-001', '2000000000022', 'Monitor LED 24" Full HD', 'Cómputo', 'TecnoAndes', 'NIU', 380, 529, 5, [], ['Mayorista' => [5 => 489]]],
        ['TEC-001', '2000000000039', 'Teclado USB en español', 'Accesorios', 'Kusi', 'NIU', 22, 39.90, 10, [], ['Mayorista' => [6 => 34.90, 24 => 31.50], 'Distribuidor' => [50 => 28]]],
        ['MOU-001', '2000000000046', 'Mouse inalámbrico', 'Accesorios', 'Kusi', 'NIU', 18, 35, 10, [], ['Mayorista' => [6 => 29.90], 'Distribuidor' => [50 => 24.50]]],
        ['CAB-001', '2000000000053', 'Cable de red Cat 6', 'Accesorios', 'Kusi', 'MTR', 1.20, 2.50, 100, [], ['Mayorista' => [100 => 1.95]]],
        ['PAP-001', '2000000000060', 'Papel bond A4 75 g, paquete de 500 hojas', 'Oficina', 'Papelera Sur', 'PK', 11.50, 16.90, 20, [], ['Mayorista' => [10 => 14.90], 'Distribuidor' => [100 => 13.50]]],
        ['LAP-AZ1', '2000000000077', 'Lapicero azul, caja de 50', 'Oficina', 'Papelera Sur', 'BX', 18, 28, 10, [], []],
        ['ARR-001', '2000000000084', 'Arroz extra, bolsa de 5 kg', 'Abarrotes', 'Valle Norte', 'BG', 17, 22.50, 20, [], ['Mayorista' => [12 => 20.90]]],
        ['PAPA-01', null, 'Papa blanca', 'Abarrotes', null, 'KGM', 1.80, 3.20, 50, ['tip_afe_igv' => '20'], []],
        ['LIB-001', '2000000000091', 'Libro de contabilidad básica', 'Oficina', null, 'NIU', 35, 55, 2, ['tip_afe_igv' => '20'], []],
        ['BOL-001', null, 'Bolsa plástica mediana', 'Accesorios', null, 'NIU', 0.05, 0.20, 200, ['afecto_icbper' => true], []],
        ['SRV-MAN', null, 'Mantenimiento preventivo de computadora', 'Servicios', null, 'ZZ', null, 120, 0, ['tipo' => 'servicio', 'detraccion' => '020'], []],
        ['SRV-CON', null, 'Consultoría en sistemas', 'Servicios', null, 'HUR', null, 180, 0, ['tipo' => 'servicio', 'detraccion' => '022'], ['Distribuidor' => [20 => 150]]],
    ];

    public function run(EmpresaContext $context): void
    {
        $empresa = Empresa::query()->where('ruc', DemoSeeder::RUC)
            ->whereRelation('cuenta', 'email', DemoSeeder::CUENTA)->firstOrFail();

        $context->run($empresa, function (): void {
            $listas = [];
            foreach (['Mayorista', 'Distribuidor'] as $nombre) {
                $listas[$nombre] = ListaPrecio::firstOrCreate(['nombre' => $nombre])->id;
            }
            foreach (self::PRODUCTOS as $fila) {
                $this->producto($fila, $listas);
            }
        });
    }

    /**
     * @param  array<int, mixed>  $fila
     * @param  array<string, int>  $listas
     */
    private function producto(array $fila, array $listas): void
    {
        [$sku, $barras, $nombre, $categoria, $marca, $unidad, $compra, $venta, $minimo, $extra, $precios] = $fila;
        $detraccion = $extra['detraccion'] ?? null;
        unset($extra['detraccion']);

        $producto = Producto::firstOrCreate(['sku' => $sku], [
            'tipo' => 'bien', 'codigo_barras' => $barras, 'nombre' => $nombre, 'unidad' => $unidad,
            'categoria_id' => Categoria::firstOrCreate(['nombre' => $categoria])->id,
            'marca_id' => $marca ? Marca::firstOrCreate(['nombre' => $marca])->id : null,
            'detraccion_tasa_id' => $detraccion
                ? TasaTributaria::query()->where(['tipo' => 'detraccion', 'codigo' => $detraccion])->value('id') : null,
            'precio_compra' => $compra, 'precio_venta' => $venta, 'stock_minimo' => $minimo, ...$extra,
        ]);
        if (! $producto->wasRecentlyCreated) {
            return;
        }

        foreach ($precios as $lista => $tramos) {
            foreach ($tramos as $desde => $precio) {
                $producto->precios()->create(['lista_precio_id' => $listas[$lista], 'cantidad_minima' => $desde, 'precio' => $precio]);
            }
        }
    }
}
