<?php

namespace Database\Seeders;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Almacen;
use App\Models\Empresa;
use App\Models\MovimientoInventario;
use App\Models\OperacionInventario;
use App\Models\Producto;
use App\Modules\Inventario\Services\RegistrarOperacion;
use Illuminate\Database\Seeder;

/** Stock inicial de la empresa demo. Repetible: solo productos de CatalogoDemoSeeder que nunca tuvieron movimientos. */
class InventarioDemoSeeder extends Seeder
{
    // sku => cantidad. LIB-001 queda bajo el mínimo y BOL-001 sin stock, para ver las alertas.
    private const STOCK = [
        'LAP-001' => 8, 'MON-001' => 15, 'TEC-001' => 60, 'MOU-001' => 75, 'CAB-001' => 500, 'PAP-001' => 120,
        'LAP-AZ1' => 40, 'ARR-001' => 90, 'PAPA-01' => 180.5, 'LIB-001' => 1,
    ];

    public function run(EmpresaContext $context, RegistrarOperacion $registrar): void
    {
        $empresa = Empresa::query()->where('ruc', DemoSeeder::RUC)
            ->whereRelation('cuenta', 'email', DemoSeeder::CUENTA)->with('cuenta')->firstOrFail();

        $context->run($empresa, function (Empresa $empresa) use ($registrar): void {
            $almacen = Almacen::query()->where('es_principal', true)->whereRelation('sucursal', 'es_principal', true)->firstOrFail();
            $items = Producto::query()->whereIn('sku', array_keys(self::STOCK))->where('tipo', 'bien')
                ->whereNotIn('id', MovimientoInventario::query()->select('producto_id'))->get()
                ->map(fn (Producto $p) => [
                    'producto_id' => $p->id, 'cantidad' => self::STOCK[$p->sku],
                    // Precio de compra sin IGV (18 %) si el producto está gravado.
                    'costo_unitario' => round((float) $p->precio_compra / ($p->tip_afe_igv === '10' ? 1.18 : 1), 6),
                ])->values()->all();
            if ($items !== []) {
                $registrar->ejecutar([
                    'tipo' => OperacionInventario::INICIAL, 'almacen_id' => $almacen->id, 'observacion' => 'Datos de demostración', 'items' => $items,
                ], $empresa->cuenta->owner()->firstOrFail());
            }
        });
    }
}
