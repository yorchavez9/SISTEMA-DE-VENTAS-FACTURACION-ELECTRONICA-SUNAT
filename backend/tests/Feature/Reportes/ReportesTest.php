<?php

namespace Tests\Feature\Reportes;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Almacen;
use App\Models\Caja;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\Producto;
use App\Models\Stock;
use App\Models\Tercero;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ReportesTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private User $owner;

    private Almacen $almacen;

    private Producto $producto;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        ['empresa' => $this->empresa, 'owner' => $this->owner] = $this->crearEscenario();
        $this->en(function (): void {
            $this->almacen = Almacen::query()->where('es_principal', true)->firstOrFail();
            $this->producto = Producto::create(['tipo' => 'bien', 'sku' => 'P1', 'nombre' => 'Cable', 'unidad' => 'NIU', 'precio_venta' => 11.80, 'tip_afe_igv' => '10', 'stock_minimo' => 5])->refresh();
        });
    }

    private function en(callable $f): mixed
    {
        return app(EmpresaContext::class)->run($this->empresa, $f);
    }

    private function llamar(string $ruta, ?User $user = null)
    {
        return $this->actingAs($user ?? $this->owner)->getJson('/api/'.$ruta, $this->headersEmpresa($this->empresa));
    }

    /** Venta de $cantidad a 11.80 con IGV y costo 5 por unidad en el kardex. */
    private function venta(string $tipo, int $cantidad, array $extra = [], ?float $costo = 5): int
    {
        $this->n++;
        $total = round(11.80 * $cantidad, 2);
        $igv = round($total - $total / 1.18, 2);
        $id = DB::table('comprobantes')->insertGetId([
            'empresa_id' => $this->empresa->id, 'sucursal_id' => $this->almacen->sucursal_id, 'almacen_id' => $this->almacen->id,
            'tipo_comprobante' => $tipo, 'serie' => $tipo === 'NV' ? 'NV' : 'X001', 'correlativo' => $this->n, 'numero' => "X-{$this->n}",
            'fecha_emision' => today()->toDateString(), 'forma_pago' => 'contado', 'cliente_tipo_doc' => '6', 'cliente_num_doc' => '20100070970',
            'cliente_nombre' => 'CLIENTE SAC', 'gravadas' => $total - $igv, 'igv' => $igv, 'total' => $total, 'tasa_igv' => 18,
            'estado' => 'emitido', 'envio_modo' => 'individual', 'sunat_estado' => 'aceptado', 'user_id' => $this->owner->id,
            'created_at' => now(), 'updated_at' => now(), ...$extra,
        ]);
        DB::table('comprobante_items')->insert([
            'comprobante_id' => $id, 'producto_id' => $this->producto->id, 'codigo' => 'P1', 'descripcion' => 'Cable', 'unidad' => 'NIU',
            'cantidad' => $cantidad, 'precio_unitario' => 11.80, 'tip_afe_igv' => '10', 'valor_venta' => $total - $igv, 'isc' => 0, 'igv' => $igv, 'icbper' => 0, 'total' => $total,
        ]);
        DB::table('movimientos_inventario')->insert([
            'empresa_id' => $this->empresa->id, 'almacen_id' => $this->almacen->id, 'producto_id' => $this->producto->id,
            'tipo' => $tipo === '07' ? 'entrada' : 'salida', 'motivo' => 'venta', 'cantidad' => $cantidad, 'costo_unitario' => $costo,
            'costo_total' => $costo === null ? null : $costo * $cantidad, 'saldo_cantidad' => 0, 'documento_type' => (new Comprobante)->getMorphClass(), 'documento_id' => $id,
        ]);

        return $id;
    }

    public function test_reporte_de_ventas_resta_notas_de_credito_y_excluye_lo_que_no_cuenta(): void
    {
        $this->venta('01', 2);           // 23.60
        $this->venta('NV', 1);           // 11.80, nota de venta interna
        $this->venta('07', 1);           // nota de crédito aceptada: -11.80 y devuelve 1 unidad al costo
        $this->venta('07', 1, ['sunat_estado' => 'pendiente']);  // aún no aceptada: no cuenta
        $this->venta('03', 3, ['estado' => 'anulado']);          // anulada: no cuenta
        $this->venta('03', 1, ['fecha_emision' => today()->subMonths(2)->toDateString()]); // fuera del rango

        $q = 'desde='.today()->startOfMonth()->toDateString().'&hasta='.today()->toDateString();
        $this->llamar("reportes/ventas?{$q}&agrupar=dia")->assertOk()
            ->assertJsonPath('data.totales.documentos', 2)->assertJsonPath('data.totales.total', '23.60')
            ->assertJsonPath('data.totales.base', '20.00')->assertJsonPath('data.totales.costo', '10.00')->assertJsonPath('data.totales.utilidad', '10.00')
            ->assertJsonPath('data.filas.0.total', '23.60')->assertJsonCount(1, 'data.filas');
        $this->llamar("reportes/ventas?{$q}&agrupar=producto")->assertOk()
            ->assertJsonPath('data.filas.0.nombre', 'Cable')->assertJsonPath('data.filas.0.cantidad', '2.000000')->assertJsonPath('data.filas.0.costo', '10.00');
        $this->llamar("reportes/ventas?{$q}&agrupar=cliente")->assertJsonPath('data.filas.0.clave', '20100070970')->assertJsonPath('data.filas.0.total', '23.60');
        $this->llamar("reportes/ventas?{$q}&agrupar=comprobante")->assertJsonCount(3, 'data.filas');
        foreach (['vendedor', 'sucursal', 'mes'] as $g) {
            $this->llamar("reportes/ventas?{$q}&agrupar={$g}")->assertOk()->assertJsonPath('data.filas.0.total', '23.60');
        }

        $excel = $this->llamar("reportes/ventas/excel?{$q}&agrupar=producto")->assertOk();
        $this->assertStringStartsWith('PK', $excel->streamedContent());

        $this->llamar('reportes/ventas?desde=2026-01-01&hasta=2027-01-01&agrupar=dia')->assertJsonValidationErrors('hasta');
        $this->llamar("reportes/ventas?{$q}&agrupar=otro")->assertJsonValidationErrors('agrupar');
    }

    public function test_costos_solo_con_permiso_y_costo_desconocido(): void
    {
        $this->venta('01', 1, [], null);
        $q = 'desde='.today()->toDateString().'&hasta='.today()->toDateString().'&agrupar=producto';
        $this->llamar("reportes/ventas?{$q}")->assertJsonPath('data.filas.0.sin_costo', true);

        $contador = $this->crearUsuarioConRol($this->empresa, 'Contador');
        $this->en(fn () => $contador->roles()->firstOrFail()->revokePermissionTo('productos.ver_costos'));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $r = $this->llamar("reportes/ventas?{$q}", $contador->refresh())->assertOk()->assertJsonPath('data.con_costos', false)->json('data');
        $this->assertArrayNotHasKey('costo', $r['filas'][0]);
        $this->assertArrayNotHasKey('utilidad', $r['totales']);

        $this->llamar("reportes/ventas?{$q}", $this->crearUsuarioConRol($this->empresa, 'Vendedor', 'v@test.pe'))->assertForbidden();
    }

    /** 10 unidades a 11.80 con IGV: entran al kardex a 10.00 */
    private function comprar(string $correlativo, int $cantidad = 10)
    {
        $proveedor = $this->en(fn () => Tercero::query()->firstOrCreate(['num_doc' => '20100070970'], ['tipo_doc' => '6', 'razon_social' => 'PROVEEDOR SAC', 'es_proveedor' => true, 'activo' => true]));
        $total = round(11.80 * $cantidad, 2);

        return $this->actingAs($this->owner)->postJson('/api/compras', [
            'almacen_id' => $this->almacen->id, 'tercero_id' => $proveedor->id, 'tipo_comprobante' => '01', 'serie' => 'F001', 'correlativo' => $correlativo,
            'fecha_emision' => today()->toDateString(), 'forma_pago' => 'contado', 'credito_fiscal' => true, 'tasa_igv' => 18, 'precios_con_igv' => true, 'total_documento' => $total,
            'items' => [['producto_id' => $this->producto->id, 'cantidad' => $cantidad, 'precio' => 11.80, 'gravado' => true]],
        ], [...$this->headersEmpresa($this->empresa), 'Idempotency-Key' => "compra-{$correlativo}"])->assertCreated();
    }

    public function test_reporte_de_compras_e_inventario_valorizado_a_una_fecha(): void
    {
        $this->comprar('1');
        $anulada = $this->comprar('2', 2)->json('data.id');
        $this->actingAs($this->owner)->postJson("/api/compras/{$anulada}/anular", ['motivo' => 'Error de digitación'], $this->headersEmpresa($this->empresa))->assertOk();
        $q = 'desde='.today()->toDateString().'&hasta='.today()->toDateString();

        $this->llamar("reportes/compras?{$q}&agrupar=proveedor")->assertOk()
            ->assertJsonPath('data.totales.documentos', 1)->assertJsonPath('data.totales.base', '100.00')->assertJsonPath('data.totales.total', '118.00')
            ->assertJsonPath('data.filas.0.nombre', 'PROVEEDOR SAC');
        $this->llamar("reportes/compras?{$q}&agrupar=producto")->assertJsonPath('data.filas.0.cantidad', '10.000000')->assertJsonPath('data.filas.0.costo', '100.00');
        foreach (['dia', 'mes', 'comprobante'] as $g) {
            $this->llamar("reportes/compras?{$q}&agrupar={$g}")->assertOk()->assertJsonPath('data.filas.0.total', '118.00');
        }
        $this->assertStringStartsWith('PK', $this->llamar("reportes/compras/excel?{$q}&agrupar=producto")->assertOk()->streamedContent());

        $ayer = today()->toDateString();
        $this->travel(1)->days();
        $this->comprar('3', 5);
        $this->llamar("reportes/inventario?fecha={$ayer}&agrupar=producto")->assertOk()
            ->assertJsonPath('data.filas.0.cantidad', '10.000000')->assertJsonPath('data.filas.0.costo_promedio', '10.000000')->assertJsonPath('data.totales.valor', '100.00');
        $this->llamar('reportes/inventario?fecha='.today()->toDateString().'&agrupar=almacen')->assertJsonPath('data.totales.valor', '150.00')
            ->assertJsonPath('data.filas.0.existencias', 1);
        $this->llamar('reportes/inventario?fecha='.today()->toDateString().'&agrupar=categoria')->assertJsonPath('data.filas.0.nombre', 'Sin categoría');
        $this->llamar('reportes/inventario?fecha='.today()->addDay()->toDateString().'&agrupar=producto')->assertJsonValidationErrors('fecha');
        $this->assertStringStartsWith('PK', $this->llamar("reportes/inventario/excel?fecha={$ayer}&agrupar=producto")->assertOk()->streamedContent());

        // Sin permiso de costos no hay inventario valorizado; sin compras no hay reporte de compras.
        $contador = $this->crearUsuarioConRol($this->empresa, 'Contador');
        $this->en(fn () => $contador->roles()->firstOrFail()->revokePermissionTo(['productos.ver_costos', 'compras.ver']));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->llamar("reportes/inventario?fecha={$ayer}&agrupar=producto", $contador->refresh())->assertForbidden();
        $this->llamar("reportes/compras?{$q}&agrupar=dia", $contador)->assertForbidden();
    }

    public function test_reporte_de_caja_por_turno_metodo_y_dia(): void
    {
        $h = fn (string $clave) => [...$this->headersEmpresa($this->empresa), 'Idempotency-Key' => $clave];
        $caja = $this->en(fn () => Caja::query()->firstOrFail());
        $turno = $this->actingAs($this->owner)->postJson('/api/caja/turnos', ['caja_id' => $caja->id, 'monto_apertura' => 100], $h('t'))->assertCreated()->json('data.id');
        $mover = fn (string $tipo, string $metodo, float $monto, string $clave) => $this->actingAs($this->owner)
            ->postJson('/api/caja/movimientos', ['tipo' => $tipo, 'metodo' => $metodo, 'monto' => $monto, 'concepto' => 'Prueba', 'referencia' => $metodo === 'efectivo' ? null : '123'], $h($clave))->assertCreated();
        $mover('ingreso', 'efectivo', 50, 'a');
        $mover('egreso', 'efectivo', 10, 'b');
        $mover('ingreso', 'yape', 30, 'c');
        $this->actingAs($this->owner)->postJson("/api/caja/turnos/{$turno}/cerrar", ['monto_declarado' => 139, 'observacion' => 'Faltó un sol'], $h('x'))->assertOk();
        $q = 'desde='.today()->toDateString().'&hasta='.today()->toDateString();

        $this->llamar("reportes/caja?{$q}&agrupar=turno")->assertOk()
            ->assertJsonPath('data.filas.0.nombre', $caja->nombre)->assertJsonPath('data.filas.0.ingresos', '80.00')->assertJsonPath('data.filas.0.egresos', '10.00')
            ->assertJsonPath('data.filas.0.efectivo', '40.00')->assertJsonPath('data.filas.0.monto_esperado', '140.00')->assertJsonPath('data.filas.0.diferencia', '-1.00')
            ->assertJsonPath('data.totales.documentos', 1)->assertJsonPath('data.totales.neto', '70.00');
        $this->llamar("reportes/caja?{$q}&agrupar=metodo")->assertJsonPath('data.filas.0.nombre', 'efectivo')->assertJsonPath('data.filas.0.neto', '40.00')
            ->assertJsonPath('data.filas.1.nombre', 'yape')->assertJsonPath('data.filas.1.ingresos', '30.00');
        $this->llamar("reportes/caja?{$q}&agrupar=dia")->assertJsonPath('data.filas.0.documentos', 3)->assertJsonPath('data.filas.0.neto', '70.00');
        $this->assertStringStartsWith('PK', $this->llamar("reportes/caja/excel?{$q}&agrupar=turno")->assertOk()->streamedContent());
        $this->llamar('reportes/caja?desde=2020-01-01&hasta=2020-01-31&agrupar=turno')->assertJsonCount(0, 'data.filas')->assertJsonPath('data.totales.neto', '0.00');
    }

    public function test_dashboard_por_permisos_y_alcance(): void
    {
        $this->venta('03', 2);
        $this->en(fn () => Stock::create(['almacen_id' => $this->almacen->id, 'producto_id' => $this->producto->id, 'cantidad' => 3]));

        $dias = today()->day;
        $this->llamar('dashboard')->assertOk()->assertJsonPath('data.alcance', 'empresa')
            ->assertJsonPath('data.periodo.desde', today()->startOfMonth()->toDateString())
            ->assertJsonPath('data.ventas.actual.total', '23.60')->assertJsonPath('data.ventas.actual.ticket', '23.60')->assertJsonPath('data.ventas.anterior.total', '0.00')
            ->assertJsonPath('data.acumulados.hoy.total', '23.60')->assertJsonPath('data.acumulados.mes.documentos', 1)->assertJsonPath('data.acumulados.anio.total', '23.60')
            ->assertJsonPath('data.serie.granularidad', 'dia')->assertJsonCount($dias, 'data.serie.puntos')->assertJsonPath('data.serie.puntos.'.($dias - 1).'.ventas', '23.60')
            ->assertJsonPath('data.serie.puntos.0.compras', '0.00')
            ->assertJsonPath('data.por_tipo.0.tipo', '03')->assertJsonPath('data.por_tipo.0.total', '23.60')
            ->assertJsonPath('data.top_productos.0.nombre', 'Cable')->assertJsonPath('data.top_clientes.0.total', '23.60')
            ->assertJsonPath('data.categorias.0.nombre', 'Sin categoría')->assertJsonPath('data.por_sucursal.0.total', '23.60')
            ->assertJsonPath('data.stock_bajo.cantidad', 1)->assertJsonPath('data.stock_bajo.productos.0.stock', '3.000000')
            ->assertJsonPath('data.sunat.aceptados', 1)->assertJsonPath('data.sunat.por_atender', 0)->assertJsonPath('data.por_cobrar.total', '0.00')
            ->assertJsonPath('data.recientes.0.numero', 'X-1')->assertJsonPath('data.ventas.actual.utilidad', '10.00');

        // Los filtros afectan a todo el tablero; el rango largo se agrupa por mes.
        $this->llamar('dashboard?tipo=01')->assertJsonPath('data.ventas.actual.total', '0.00')->assertJsonPath('data.sunat.aceptados', 0);
        $this->llamar('dashboard?moneda=USD')->assertJsonPath('data.ventas.actual.total', '0.00');
        $this->llamar('dashboard?sucursal_id='.$this->almacen->sucursal_id)->assertJsonPath('data.ventas.actual.total', '23.60');
        $this->llamar('dashboard?desde='.today()->subMonths(5)->startOfMonth()->toDateString())
            ->assertJsonPath('data.serie.granularidad', 'mes')->assertJsonCount(6, 'data.serie.puntos')->assertJsonPath('data.serie.puntos.5.ventas', '23.60');
        $this->llamar('dashboard?desde='.today()->subYears(2)->toDateString())->assertJsonValidationErrors('hasta');
        $this->llamar('dashboard?sucursal_id=999999')->assertJsonValidationErrors('sucursal_id');
        $this->llamar('dashboard?hasta='.today()->addDay()->toDateString())->assertJsonValidationErrors('hasta');

        // El cajero no tiene reportes: solo ve lo que él vendió, y nada de inventario, SUNAT ni sucursales.
        $cajero = $this->crearUsuarioConRol($this->empresa, 'Cajero', 'c@test.pe');
        $this->llamar('dashboard', $cajero)->assertOk()->assertJsonPath('data.alcance', 'propias')
            ->assertJsonPath('data.acumulados.hoy.total', '0.00')->assertJsonPath('data.stock_bajo', null)->assertJsonPath('data.sunat', null)->assertJsonPath('data.por_sucursal', null)
            ->assertJsonPath('data.con_costos', false)->assertJsonMissingPath('data.ventas.actual.utilidad');
        $this->llamar('dashboard', $this->crearUsuarioConRol($this->empresa, 'Almacenero', 'a@test.pe'))->assertForbidden();
    }

    public function test_alertas_por_permisos(): void
    {
        $this->venta('01', 1, ['sunat_estado' => 'rechazado']);
        $this->en(fn () => Stock::create(['almacen_id' => $this->almacen->id, 'producto_id' => $this->producto->id, 'cantidad' => 3]));

        $this->llamar('alertas')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.clave', 'sunat_observados')->assertJsonPath('data.0.nivel', 'critica')->assertJsonPath('data.0.cantidad', 1)
            ->assertJsonPath('data.1.clave', 'stock_bajo')->assertJsonPath('data.1.cantidad', 1);

        // El almacenero no ve SUNAT ni cuentas: solo el stock.
        $this->llamar('alertas', $this->crearUsuarioConRol($this->empresa, 'Almacenero', 'a@test.pe'))->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.clave', 'stock_bajo');
    }
}
