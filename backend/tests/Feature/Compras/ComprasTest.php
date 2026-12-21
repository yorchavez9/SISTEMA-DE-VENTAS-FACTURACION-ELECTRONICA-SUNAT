<?php

namespace Tests\Feature\Compras;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Almacen;
use App\Models\Caja;
use App\Models\Compra;
use App\Models\Empresa;
use App\Models\Producto;
use App\Models\Stock;
use App\Models\Tercero;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ComprasTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private User $owner;

    private Almacen $almacen;

    private Tercero $proveedor;

    private Producto $producto;

    protected function setUp(): void
    {
        parent::setUp();
        ['empresa' => $this->empresa, 'owner' => $this->owner] = $this->crearEscenario();
        $this->en(function (): void {
            $this->almacen = Almacen::query()->where('es_principal', true)->firstOrFail();
            $this->proveedor = Tercero::create(['tipo_doc' => '6', 'num_doc' => '20100070970', 'razon_social' => 'PROVEEDOR SAC', 'es_proveedor' => true, 'activo' => true]);
        });
        $this->producto = $this->producto('P1');
    }

    private function en(callable $f): mixed
    {
        return app(EmpresaContext::class)->run($this->empresa, $f);
    }

    private function producto(string $sku, array $extra = []): Producto
    {
        return $this->en(fn () => Producto::create(['tipo' => 'bien', 'sku' => $sku, 'nombre' => "Producto {$sku}", 'unidad' => 'NIU', 'precio_venta' => 20, 'tip_afe_igv' => '10', ...$extra])->refresh());
    }

    private function llamar(string $metodo, string $ruta, array $datos = [], ?User $user = null, ?string $clave = null)
    {
        return $this->actingAs($user ?? $this->owner)->json($metodo, '/api/'.$ruta, $datos,
            [...$this->headersEmpresa($this->empresa), 'Idempotency-Key' => $clave ?? (string) Str::uuid()]);
    }

    /** 10 unidades a 11.80 con IGV = 118.00 */
    private function comprar(array $extra = [], ?User $user = null, ?string $clave = null)
    {
        return $this->llamar('POST', 'compras', [
            'almacen_id' => $this->almacen->id, 'tercero_id' => $this->proveedor->id, 'tipo_comprobante' => '01', 'serie' => 'f001', 'correlativo' => '00000123',
            'fecha_emision' => today()->toDateString(), 'forma_pago' => 'contado', 'credito_fiscal' => true, 'tasa_igv' => 18, 'precios_con_igv' => true, 'total_documento' => 118,
            'items' => [['producto_id' => $this->producto->id, 'cantidad' => 10, 'precio' => 11.80, 'gravado' => true]], ...$extra,
        ], $user, $clave);
    }

    private function abrirCaja(float $monto = 0): int
    {
        $caja = $this->en(fn () => Caja::query()->first() ?? Caja::create(['sucursal_id' => $this->almacen->sucursal_id, 'nombre' => 'Caja 1', 'activo' => true]));

        return $this->llamar('POST', 'caja/turnos', ['caja_id' => $caja->id, 'monto_apertura' => $monto])->assertCreated()->json('data.id');
    }

    /** @return array{0: float, 1: float} cantidad y costo promedio */
    private function saldo(?Producto $p = null): array
    {
        $s = Stock::withoutGlobalScopes()->where('producto_id', ($p ?? $this->producto)->id)->first();

        return [(float) $s?->cantidad, (float) $s?->costo_promedio];
    }

    public function test_factura_con_credito_fiscal_entra_al_kardex_sin_igv(): void
    {
        $id = $this->comprar([], null, 'c1')->assertCreated()->assertJsonPath('data.numero', 'F001-123')->assertJsonPath('data.gravadas', '100.00')
            ->assertJsonPath('data.igv', '18.00')->assertJsonPath('data.total', '118.00')->assertJsonPath('data.saldo', '118.00')->json('data.id');
        $this->comprar([], null, 'c1')->assertCreated()->assertJsonPath('data.id', $id); // doble clic
        $this->assertSame([10.0, 10.0], $this->saldo());
        $this->assertSame('11.800000', $this->producto->fresh()->precio_compra);
        $this->llamar('GET', "inventario/kardex?producto_id={$this->producto->id}&almacen_id={$this->almacen->id}")->assertJsonPath('data.0.motivo', 'compra')
            ->assertJsonPath('data.0.documento.numero', 'F001-123')->assertJsonPath('data.0.documento.observacion', 'PROVEEDOR SAC');
        $this->llamar('GET', 'compras?search=proveedor')->assertJsonCount(1, 'data');

        $this->comprar(['correlativo' => '123'])->assertJsonValidationErrors(['correlativo' => 'ya está registrado']);
        $this->assertSame([10.0, 10.0], $this->saldo());
        $this->llamar('DELETE', "terceros/{$this->proveedor->id}")->assertUnprocessable();
    }

    public function test_costo_con_igv_precios_sin_igv_no_gravados_y_servicios(): void
    {
        // Una boleta nunca da crédito fiscal, aunque se pida.
        $this->comprar(['tipo_comprobante' => '03', 'serie' => 'B001'])->assertCreated()->assertJsonPath('data.credito_fiscal', false);
        $this->assertSame([10.0, 11.8], $this->saldo());

        $exonerado = $this->producto('P2', ['tip_afe_igv' => '20']);
        $flete = $this->producto('S1', ['tipo' => 'servicio']);
        $this->comprar(['precios_con_igv' => false, 'total_documento' => 170.05, 'items' => [
            ['producto_id' => $exonerado->id, 'cantidad' => 4, 'precio' => 13, 'gravado' => false],
            ['producto_id' => $flete->id, 'cantidad' => 1, 'precio' => 100, 'gravado' => true],
        ]])->assertCreated()->assertJsonPath('data.gravadas', '100.00')->assertJsonPath('data.no_gravadas', '52.00')->assertJsonPath('data.igv', '18.00')
            ->assertJsonPath('data.redondeo', '0.05')->assertJsonPath('data.total', '170.05');
        $this->assertSame([4.0, 13.0], $this->saldo($exonerado));
        $this->assertNull(Stock::withoutGlobalScopes()->where('producto_id', $flete->id)->first());
    }

    public function test_empresa_del_nrus_no_usa_credito_fiscal(): void
    {
        $this->empresa->forceFill(['tax_regime' => 'rus'])->save();
        $this->comprar()->assertCreated()->assertJsonPath('data.credito_fiscal', false);
        $this->assertSame([10.0, 11.8], $this->saldo());
    }

    public function test_validaciones(): void
    {
        $this->comprar(['total_documento' => 200])->assertJsonValidationErrors(['total_documento' => 'suman S/ 118.00']);
        $this->comprar(['fecha_emision' => today()->addDay()->toDateString()])->assertJsonValidationErrors('fecha_emision');
        $this->comprar(['forma_pago' => 'credito'])->assertJsonValidationErrors('fecha_vencimiento');
        $this->comprar(['correlativo' => '000'])->assertJsonValidationErrors('correlativo');
        $this->en(fn () => $this->proveedor->update(['tipo_doc' => '1', 'num_doc' => '45678912']));
        $this->comprar()->assertJsonValidationErrors(['tercero_id' => 'RUC']);
        $this->en(fn () => $this->proveedor->update(['es_proveedor' => false]));
        $this->comprar()->assertJsonValidationErrors('tercero_id');
        $this->assertSame(0, Compra::withoutGlobalScopes()->count());
    }

    public function test_anular_retira_el_stock_a_su_costo_y_devuelve_lo_pagado(): void
    {
        $turno = $this->abrirCaja(500);
        $this->comprar()->assertCreated();
        $id = $this->comprar(['correlativo' => '124', 'total_documento' => 1180, 'pago' => ['metodo' => 'efectivo'],
            'items' => [['producto_id' => $this->producto->id, 'cantidad' => 10, 'precio' => 118, 'gravado' => true]]]);
        $id->assertJsonValidationErrors(['pago.metodo' => 'solo hay S/ 500.00']);
        $this->assertSame([10.0, 10.0], $this->saldo(), 'sin efectivo no queda nada a medias');

        $id = $this->comprar(['correlativo' => '124', 'total_documento' => 354, 'pago' => ['metodo' => 'efectivo'],
            'items' => [['producto_id' => $this->producto->id, 'cantidad' => 10, 'precio' => 35.40, 'gravado' => true]]])->assertCreated()->assertJsonPath('data.saldo', '0.00')->json('data.id');
        $this->assertSame([20.0, 20.0], $this->saldo());
        $this->llamar('GET', "caja/turnos/{$turno}")->assertJsonPath('data.resumen.efectivo', '146.00');

        $this->llamar('POST', "compras/{$id}/anular", ['motivo' => 'Error'], $this->crearUsuarioConRol($this->empresa, 'Almacenero'))->assertForbidden();
        $this->llamar('POST', "compras/{$id}/anular", ['motivo' => 'Precio equivocado'])->assertOk()->assertJsonPath('data.estado', 'anulada')->assertJsonPath('data.saldo', '0.00');
        $this->assertSame([10.0, 10.0], $this->saldo(), 'el promedio vuelve al de antes');
        $this->llamar('GET', "caja/turnos/{$turno}")->assertJsonPath('data.resumen.efectivo', '500.00');
        $this->llamar('POST', "compras/{$id}/anular", ['motivo' => 'Otra vez'])->assertUnprocessable();
        $this->comprar(['correlativo' => '124'])->assertCreated(); // el mismo número, corregido

        $salida = ['tipo' => 'salida', 'almacen_id' => $this->almacen->id, 'observacion' => 'Merma', 'items' => [['producto_id' => $this->producto->id, 'cantidad' => 15]]];
        $this->llamar('POST', 'inventario/operaciones', $salida)->assertCreated();
        $primera = $this->en(fn () => Compra::query()->where('numero', 'F001-123')->value('id'));
        $this->llamar('POST', "compras/{$primera}/anular", ['motivo' => 'Ya se usó'])->assertUnprocessable();
    }

    public function test_cuentas_por_pagar(): void
    {
        $vence = fn (int $dias) => ['forma_pago' => 'credito', 'fecha_vencimiento' => today()->addDays($dias)->toDateString()];
        $id = $this->comprar($vence(10))->assertCreated()->json('data.id');
        $this->comprar(['correlativo' => '200', ...$vence(60)])->assertCreated();
        $pagar = fn (float $monto, ?string $clave = null, ?User $u = null, string $metodo = 'transferencia') => $this->llamar('POST', "cuentas/pagar/{$id}/pagos", ['metodo' => $metodo, 'monto' => $monto], $u, $clave);
        $pagar(18)->assertJsonValidationErrors(['pagos' => 'turno']);
        $this->abrirCaja();
        $pagar(118.01)->assertJsonValidationErrors(['monto' => '118.00']);
        $pagar(18, null, null, 'efectivo')->assertJsonValidationErrors('metodo');
        $pagar(18, 'p1')->assertCreated();
        $pagar(18, 'p1')->assertCreated(); // doble clic
        $pagar(1, null, $this->crearUsuarioConRol($this->empresa, 'Cajero'))->assertForbidden();

        $this->travel(45)->days();
        $this->llamar('GET', 'cuentas/pagar/resumen')->assertOk()->assertExactJson(['data' => ['total' => '218.00', 'vencido' => '100.00', 'documentos' => 2, 'proveedores' => 1,
            'tramos' => ['por_vencer' => '118.00', '1_30' => '0.00', '31_60' => '100.00', 'mas_60' => '0.00']]]);
        $this->llamar('GET', 'cuentas/pagar?estado=vencido')->assertJsonCount(1, 'data')->assertJsonPath('data.0.saldo', '100.00')->assertJsonPath('data.0.dias_atraso', 35);
        $this->llamar('GET', 'cuentas/pagar?estado=por_vencer')->assertJsonCount(1, 'data')->assertJsonPath('data.0.numero', 'F001-200');
        $pagar(100)->assertCreated();
        $this->llamar('GET', "compras/{$id}")->assertJsonPath('data.saldo', '0.00')->assertJsonCount(2, 'data.pagos');
    }

    public function test_permisos_costos_y_aislamiento(): void
    {
        $id = $this->comprar()->assertCreated()->json('data.id');
        $almacenero = $this->crearUsuarioConRol($this->empresa, 'Almacenero');
        $this->comprar(['correlativo' => '9'], $almacenero)->assertForbidden();
        $this->llamar('GET', "compras/{$id}", [], $almacenero)->assertOk()->assertJsonMissingPath('data.total')->assertJsonMissingPath('data.items.0.costo_unitario')
            ->assertJsonPath('data.items.0.cantidad', '10.000000');
        $this->llamar('GET', 'compras', [], $almacenero)->assertOk()->assertJsonMissingPath('data.0.total');

        ['empresa' => $ajena, 'owner' => $otro] = $this->crearEscenario('20100000002');
        $this->actingAs($otro)->getJson("/api/compras/{$id}", $this->headersEmpresa($ajena))->assertNotFound();
        $this->actingAs($otro)->getJson('/api/cuentas/pagar', $this->headersEmpresa($ajena))->assertJsonCount(0, 'data');
    }

    public function test_orden_de_compra_se_cierra_con_la_compra_que_la_atiende(): void
    {
        $orden = fn (array $extra = []) => ['tercero_id' => $this->proveedor->id, 'almacen_id' => $this->almacen->id, 'fecha_entrega' => today()->addDays(5)->toDateString(),
            'condiciones' => 'Pago a 30 días', 'items' => [['producto_id' => $this->producto->id, 'cantidad' => 10, 'precio' => 11.80]], ...$extra];
        $this->llamar('POST', 'compras/ordenes', $orden(), $this->crearUsuarioConRol($this->empresa, 'Almacenero', 'al@test.pe'))->assertForbidden();
        $this->llamar('POST', 'compras/ordenes', $orden(['fecha_entrega' => today()->subDay()->toDateString()]))->assertJsonValidationErrors('fecha_entrega');

        $id = $this->llamar('POST', 'compras/ordenes', $orden())->assertCreated()->assertJsonPath('data.codigo', 'OC-000001')
            ->assertJsonPath('data.total', '118.00')->assertJsonPath('data.estado', 'emitida')->json('data.id');
        $this->assertSame(0.0, $this->saldo()[0], 'la orden no mueve stock');
        $this->llamar('PUT', "compras/ordenes/{$id}", $orden(['items' => [['producto_id' => $this->producto->id, 'cantidad' => 5, 'precio' => 11.80]]]))
            ->assertOk()->assertJsonPath('data.total', '59.00');
        $this->llamar('POST', 'compras/ordenes', $orden())->assertCreated()->assertJsonPath('data.codigo', 'OC-000002');
        $this->llamar('GET', 'compras/ordenes?search=OC-000001')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
        $this->llamar('GET', 'compras/ordenes?estado=emitida&search=PROVEEDOR')->assertJsonCount(2, 'data');

        // Otro proveedor no la atiende; la compra del proveedor la cierra, y al anularla vuelve a quedar pendiente.
        $otro = $this->en(fn () => Tercero::create(['tipo_doc' => '6', 'num_doc' => '20100070971', 'razon_social' => 'OTRO SAC', 'es_proveedor' => true, 'activo' => true]));
        $this->comprar(['orden_compra_id' => $id, 'tercero_id' => $otro->id])->assertJsonValidationErrors(['orden_compra_id' => 'otro proveedor']);
        $compra = $this->comprar(['orden_compra_id' => $id])->assertCreated()->assertJsonPath('data.orden.codigo', 'OC-000001')->json('data.id');
        $this->llamar('GET', "compras/ordenes/{$id}")->assertJsonPath('data.estado', 'recibida')->assertJsonPath('data.compra.id', $compra)
            ->assertJsonPath('data.empresa.ruc', $this->empresa->ruc)->assertJsonPath('data.items.0.gravado', true);
        $this->comprar(['orden_compra_id' => $id, 'correlativo' => '124'])->assertJsonValidationErrors(['orden_compra_id' => 'recibida']);
        $this->llamar('PUT', "compras/ordenes/{$id}", $orden())->assertStatus(422);
        $this->llamar('POST', "compras/{$compra}/anular", ['motivo' => 'Error'])->assertOk();
        $this->llamar('GET', "compras/ordenes/{$id}")->assertJsonPath('data.estado', 'emitida')->assertJsonPath('data.compra_id', null);

        $this->llamar('POST', "compras/ordenes/{$id}/anular", ['motivo' => 'Proveedor sin stock'])->assertOk()->assertJsonPath('data.estado', 'anulada');
        $this->llamar('POST', "compras/ordenes/{$id}/anular", ['motivo' => 'Otra vez'])->assertStatus(422);

        ['empresa' => $ajena, 'owner' => $otroDueno] = $this->crearEscenario('20100000002');
        $this->actingAs($otroDueno)->getJson("/api/compras/ordenes/{$id}", $this->headersEmpresa($ajena))->assertNotFound();
    }
}
