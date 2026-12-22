<?php

namespace Tests\Feature\Inventario;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Almacen;
use App\Models\Empresa;
use App\Models\MovimientoInventario;
use App\Models\Producto;
use App\Models\Stock;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

class InventarioTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private User $owner;

    private int $almacen;

    private int $deposito;

    protected function setUp(): void
    {
        parent::setUp();
        ['empresa' => $this->empresa, 'owner' => $this->owner] = $this->crearEscenario();
        $this->enEmpresa(function (): void {
            $principal = Almacen::query()->where('es_principal', true)->firstOrFail();
            $this->almacen = $principal->id;
            $this->deposito = Almacen::create(['sucursal_id' => $principal->sucursal_id, 'nombre' => 'Depósito'])->id;
        });
    }

    private function enEmpresa(callable $cb): mixed
    {
        return app(EmpresaContext::class)->run($this->empresa, $cb);
    }

    private function producto(string $sku, array $extra = []): Producto
    {
        return $this->enEmpresa(fn () => Producto::create([
            'tipo' => 'bien', 'sku' => $sku, 'nombre' => "Producto {$sku}", 'unidad' => 'NIU', 'precio_venta' => 10, ...$extra,
        ])->refresh());
    }

    private function operar(string $tipo, array $items, array $extra = [], ?User $user = null, ?string $clave = null)
    {
        return $this->actingAs($user ?? $this->owner)->postJson('/api/inventario/operaciones', [
            'tipo' => $tipo, 'almacen_id' => $this->almacen, 'observacion' => 'Prueba', 'items' => $items, ...$extra,
        ], [...$this->headersEmpresa($this->empresa), 'Idempotency-Key' => $clave ?? (string) Str::uuid()]);
    }

    private function ver(string $ruta, ?User $user = null)
    {
        return $this->actingAs($user ?? $this->owner)->getJson("/api/{$ruta}", $this->headersEmpresa($this->empresa));
    }

    /** @return array{0: string, 1: string|null} */
    private function saldo(Producto $p, ?int $almacen = null): array
    {
        $s = Stock::withoutGlobalScopes()->where(['producto_id' => $p->id, 'almacen_id' => $almacen ?? $this->almacen])->first();

        return [$s?->cantidad ?? '0.000000', $s?->costo_promedio];
    }

    public function test_usuario_limitado_a_sus_almacenes(): void
    {
        $p = $this->producto('A');
        $admin = $this->crearUsuarioConRol($this->empresa, 'Administrador', 'adm@test.pe');
        $u = $this->ver("usuarios/{$admin->id}")->assertOk()->assertJsonPath('data.almacenes', [])->json('data');
        $datos = ['name' => $u['name'], 'email' => $u['email'], 'rol_id' => $u['rol']['id'], 'estado' => 'activo'];
        $this->actingAs($this->owner)->putJson("/api/usuarios/{$admin->id}", [...$datos, 'almacenes' => [$this->deposito]], $this->headersEmpresa($this->empresa))
            ->assertOk()->assertJsonPath('data.almacenes', [$this->deposito]);

        // Opera solo desde el suyo; el destino de una transferencia es libre.
        $this->operar('inicial', [['producto_id' => $p->id, 'cantidad' => 5, 'costo_unitario' => 1]], [], $admin)
            ->assertJsonValidationErrors(['almacen_id' => 'No tiene acceso al almacén']);
        $this->operar('inicial', [['producto_id' => $p->id, 'cantidad' => 5, 'costo_unitario' => 1]], ['almacen_id' => $this->deposito], $admin)->assertCreated();
        $this->operar('transferencia', [['producto_id' => $p->id, 'cantidad' => 2]], ['almacen_id' => $this->deposito, 'almacen_destino_id' => $this->almacen], $admin)->assertCreated();
        $this->assertSame('2.000000', $this->saldo($p)[0]);

        $marcas = collect($this->ver('inventario/almacenes', $admin)->assertOk()->json('data'))->pluck('permitido', 'id');
        $this->assertSame([$this->almacen => false, $this->deposito => true], $marcas->all());
        $this->assertSame([$this->deposito], array_column($this->ver('compras/opciones', $admin)->assertOk()->json('data.almacenes'), 'id'));
        $this->assertSame([$this->deposito], array_column($this->ver('ventas/opciones', $admin)->assertOk()->json('data.almacenes'), 'id'));

        // El propietario no se limita, y sin almacenes marcados vuelven todos.
        $this->assertCount(2, $this->ver('compras/opciones')->json('data.almacenes'));
        $this->actingAs($this->owner)->putJson("/api/usuarios/{$admin->id}", [...$datos, 'almacenes' => []], $this->headersEmpresa($this->empresa))
            ->assertOk()->assertJsonPath('data.almacenes', []);
        $this->operar('salida', [['producto_id' => $p->id, 'cantidad' => 1]], [], $admin)->assertCreated();
        // Sin enviar la lista, no cambia.
        $this->actingAs($this->owner)->putJson("/api/usuarios/{$admin->id}", [...$datos, 'almacenes' => [$this->almacen]], $this->headersEmpresa($this->empresa))->assertOk();
        $this->actingAs($this->owner)->putJson("/api/usuarios/{$admin->id}", $datos, $this->headersEmpresa($this->empresa))->assertOk()->assertJsonPath('data.almacenes', [$this->almacen]);
    }

    public function test_formato_13_1_desde_el_kardex(): void
    {
        $p = $this->producto('A');
        $this->travel(-1)->months();
        $this->operar('inicial', [['producto_id' => $p->id, 'cantidad' => 10, 'costo_unitario' => 4]])->assertCreated();
        $this->travelBack();
        $this->operar('entrada', [['producto_id' => $p->id, 'cantidad' => 10, 'costo_unitario' => 6]])->assertCreated();
        $t = $this->operar('transferencia', [['producto_id' => $p->id, 'cantidad' => 5]], ['almacen_destino_id' => $this->deposito])->assertCreated()->json('data.numero');
        $mes = now()->format('Y-m');

        $filas = $this->ver("reportes/kardex-sunat?periodo={$mes}&almacen_id={$this->almacen}")->assertOk()->json('data.filas');
        $this->assertCount(3, $filas);
        $this->assertSame(['Saldo anterior', '10.000000', '4.000000', '40.00'], [$filas[0]['operacion'], $filas[0]['saldo_cantidad'], $filas[0]['saldo_costo_unitario'], $filas[0]['saldo_costo_total']]);
        $this->assertSame(['99', '10.000000', null, '100.00'], [$filas[1]['tipo_operacion'], $filas[1]['entrada_cantidad'], $filas[1]['salida_cantidad'], $filas[1]['saldo_costo_total']]);
        $this->assertSame(['00', (string) $t, '11', '5.000000', '5.000000', '25.000000', '75.00'],
            [$filas[2]['tipo_documento'], $filas[2]['numero'], $filas[2]['tipo_operacion'], $filas[2]['salida_cantidad'], $filas[2]['salida_costo_unitario'], $filas[2]['salida_costo_total'], $filas[2]['saldo_costo_total']]);

        // El mes anterior trae el saldo inicial (16); un mes sin saldo ni movimientos, nada.
        $antes = $this->ver('reportes/kardex-sunat?periodo='.now()->subMonth()->format('Y-m')."&almacen_id={$this->almacen}")->json('data.filas');
        $this->assertSame(['16'], array_column($antes, 'tipo_operacion'));
        $this->assertSame([], $this->ver('reportes/kardex-sunat?periodo='.now()->subMonths(2)->format('Y-m')."&almacen_id={$this->almacen}")->json('data.filas'));
        $this->ver('reportes/kardex-sunat?periodo='.now()->addMonth()->format('Y-m')."&almacen_id={$this->almacen}")->assertJsonValidationErrors('periodo');

        // Sin almacén: solo la lista de almacenes; el Excel sí lo exige.
        $this->ver("reportes/kardex-sunat?periodo={$mes}")->assertOk()->assertJsonCount(0, 'data.filas')->assertJsonCount(2, 'data.almacenes');
        $this->ver("reportes/kardex-sunat/excel?periodo={$mes}")->assertJsonValidationErrors('almacen_id');
        $this->ver("reportes/kardex-sunat/excel?periodo={$mes}&almacen_id={$this->almacen}")->assertOk()->assertDownload("formato-13-1-{$mes}-{$this->almacen}.xlsx");
        $vendedor = $this->crearUsuarioConRol($this->empresa, 'Vendedor', 'v@test.pe');
        $this->ver("reportes/kardex-sunat?periodo={$mes}&almacen_id={$this->almacen}", $vendedor)->assertForbidden();
    }

    public function test_costo_promedio_y_kardex(): void
    {
        $p = $this->producto('A');
        $this->operar('inicial', [['producto_id' => $p->id, 'cantidad' => 10, 'costo_unitario' => 5]])->assertCreated()->assertJsonPath('data.numero', 1);
        $this->operar('entrada', [['producto_id' => $p->id, 'cantidad' => 20, 'costo_unitario' => 6.5]])->assertCreated()->assertJsonPath('data.numero', 2);
        $this->assertSame(['30.000000', '6.000000'], $this->saldo($p));
        $this->operar('salida', [['producto_id' => $p->id, 'cantidad' => 4.5]])->assertCreated();
        $this->assertSame(['25.500000', '6.000000'], $this->saldo($p)); // salir no cambia el promedio
        $this->operar('entrada', [['producto_id' => $p->id, 'cantidad' => 1]])->assertCreated(); // sin costo: al promedio
        $this->assertSame(['26.500000', '6.000000'], $this->saldo($p));

        $k = $this->ver("inventario/kardex?producto_id={$p->id}&almacen_id={$this->almacen}")->assertOk()->json('data');
        $this->assertSame(['26.500000', '25.500000', '30.000000', '10.000000'], array_column($k, 'saldo_cantidad'));
        $this->assertSame(['salida', '4.500000', '6.000000', '27.000000', 3], [$k[1]['tipo'], $k[1]['cantidad'], $k[1]['costo_unitario'], $k[1]['costo_total'], $k[1]['documento']['numero']]);
        $hoy = now()->toDateString();
        $this->ver("inventario/kardex?producto_id={$p->id}&almacen_id={$this->almacen}&desde={$hoy}&hasta={$hoy}")->assertJsonCount(4, 'data');
        $this->ver("inventario/kardex?producto_id={$p->id}&almacen_id={$this->almacen}&desde=".now()->addDay()->toDateString())->assertJsonCount(0, 'data');

        // El inicial es único por almacén, y el promedio se redondea a 6 decimales.
        $this->operar('inicial', [['producto_id' => $p->id, 'cantidad' => 1, 'costo_unitario' => 1]])->assertJsonValidationErrors('items.0.cantidad');
        $q = $this->producto('Q');
        $this->operar('inicial', [['producto_id' => $q->id, 'cantidad' => 2, 'costo_unitario' => 1]]);
        $this->operar('entrada', [['producto_id' => $q->id, 'cantidad' => 1, 'costo_unitario' => 3]]);
        $this->assertSame(['3.000000', '1.666667'], $this->saldo($q));
    }

    public function test_no_permite_stock_negativo_ni_guarda_a_medias(): void
    {
        [$a, $b] = [$this->producto('A'), $this->producto('B')];
        $this->operar('inicial', [['producto_id' => $a->id, 'cantidad' => 5, 'costo_unitario' => 1], ['producto_id' => $b->id, 'cantidad' => 5, 'costo_unitario' => 1]]);

        $this->operar('salida', [['producto_id' => $a->id, 'cantidad' => 2], ['producto_id' => $b->id, 'cantidad' => 5.000001]])
            ->assertJsonValidationErrors(['items.1.cantidad' => 'hay 5.']);
        $this->operar('transferencia', [['producto_id' => $a->id, 'cantidad' => 6]], ['almacen_destino_id' => $this->deposito])->assertJsonValidationErrors('items.0.cantidad');
        $this->assertSame('5.000000', $this->saldo($a)[0]);
        $this->assertSame([2, 1], [DB::table('movimientos_inventario')->count(), DB::table('operaciones_inventario')->count()]);

        $this->operar('salida', [['producto_id' => $a->id, 'cantidad' => 5]])->assertCreated(); // hasta cero sí
    }

    public function test_transferencia_lleva_el_costo(): void
    {
        $p = $this->producto('A');
        $this->operar('inicial', [['producto_id' => $p->id, 'cantidad' => 10, 'costo_unitario' => 4]]);
        $this->operar('inicial', [['producto_id' => $p->id, 'cantidad' => 2, 'costo_unitario' => 10]], ['almacen_id' => $this->deposito])->assertCreated();
        $id = $this->operar('transferencia', [['producto_id' => $p->id, 'cantidad' => 4]], ['almacen_destino_id' => $this->deposito])->assertCreated()->json('data.id');

        $this->assertSame(['6.000000', '4.000000'], $this->saldo($p));
        $this->assertSame(['6.000000', '6.000000'], $this->saldo($p, $this->deposito)); // (2×10 + 4×4) / 6
        $this->ver("inventario/operaciones/{$id}")->assertOk()->assertJsonCount(2, 'data.movimientos')->assertJsonPath('data.destino.nombre', 'Depósito');
        $this->operar('transferencia', [['producto_id' => $p->id, 'cantidad' => 1]], ['almacen_destino_id' => $this->almacen])->assertJsonValidationErrors('almacen_destino_id');
        $this->operar('transferencia', [['producto_id' => $p->id, 'cantidad' => 1]])->assertJsonValidationErrors('almacen_destino_id');
    }

    public function test_conteo_ajusta_la_diferencia(): void
    {
        [$a, $b, $c] = [$this->producto('A'), $this->producto('B'), $this->producto('C')];
        $this->operar('inicial', array_map(fn ($p) => ['producto_id' => $p->id, 'cantidad' => 10, 'costo_unitario' => 3], [$a, $b, $c]));
        $this->operar('conteo', [
            ['producto_id' => $a->id, 'cantidad' => 7, 'cantidad_sistema' => 10],
            ['producto_id' => $b->id, 'cantidad' => 12, 'cantidad_sistema' => 10],
            ['producto_id' => $c->id, 'cantidad' => 10, 'cantidad_sistema' => 10],
        ])->assertCreated();
        $this->assertSame(['7.000000', '12.000000', '10.000000'], [$this->saldo($a)[0], $this->saldo($b)[0], $this->saldo($c)[0]]);
        $this->assertSame(2, DB::table('movimientos_inventario')->where('motivo', 'conteo')->count());

        // El stock cambió desde que se cargó la pantalla.
        $this->operar('conteo', [['producto_id' => $a->id, 'cantidad' => 9, 'cantidad_sistema' => 10]])->assertJsonValidationErrors('items.0.cantidad');
        $this->operar('conteo', [['producto_id' => $a->id, 'cantidad' => 0, 'cantidad_sistema' => 7]])->assertCreated();
        $this->assertSame('0.000000', $this->saldo($a)[0]);
    }

    public function test_costos_segun_permiso(): void
    {
        $p = $this->producto('A');
        $this->operar('inicial', [['producto_id' => $p->id, 'cantidad' => 1]])->assertJsonValidationErrors('items.0.costo_unitario');

        $almacenero = $this->crearUsuarioConRol($this->empresa, 'Almacenero', 'a@test.pe');
        $id = $this->operar('inicial', [['producto_id' => $p->id, 'cantidad' => 10, 'costo_unitario' => 99]], user: $almacenero)->assertCreated()->json('data.id');
        $this->assertSame(['10.000000', null], $this->saldo($p));
        $this->operar('salida', [['producto_id' => $p->id, 'cantidad' => 2]], user: $almacenero)->assertCreated();
        // El primer costo conocido valoriza todo el saldo.
        $this->operar('entrada', [['producto_id' => $p->id, 'cantidad' => 2, 'costo_unitario' => 5]])->assertCreated();
        $this->assertSame(['10.000000', '5.000000'], $this->saldo($p));

        $rutas = ['inventario/stocks', "inventario/kardex?producto_id={$p->id}&almacen_id={$this->almacen}", "inventario/operaciones/{$id}"];
        foreach ($rutas as $ruta) {
            $this->assertStringNotContainsString('costo', $this->ver($ruta, $almacenero)->assertOk()->getContent());
            $this->assertStringContainsString('costo', $this->ver($ruta)->getContent());
        }
        $this->ver('inventario/stocks', $almacenero)->assertJsonMissingPath('valor_total');
        $this->ver('inventario/stocks')->assertJsonPath('valor_total', 50);
    }

    public function test_listado_de_stock(): void
    {
        $a = $this->producto('A', ['stock_minimo' => 10]);
        $b = $this->producto('B');
        $this->producto('C', ['stock_minimo' => 1]);
        $this->producto('S', ['tipo' => 'servicio', 'unidad' => 'ZZ']);
        $this->producto('X', ['activo' => false]);
        $this->operar('inicial', [['producto_id' => $a->id, 'cantidad' => 6, 'costo_unitario' => 1], ['producto_id' => $b->id, 'cantidad' => 3, 'costo_unitario' => 2]]);
        $this->operar('inicial', [['producto_id' => $a->id, 'cantidad' => 5, 'costo_unitario' => 1]], ['almacen_id' => $this->deposito]);

        $skus = fn (string $q) => array_column($this->ver("inventario/stocks?{$q}")->assertOk()->json('data'), 'sku');
        $this->assertSame(['A', 'B', 'C'], $skus(''));
        $this->assertSame(['C'], $skus('estado=bajo')); // A tiene 11 entre ambos almacenes
        $this->assertSame(['C'], $skus('estado=sin'));
        $this->assertSame(['A', 'B'], $skus('estado=con'));
        $this->assertSame(['A'], $skus("almacen_id={$this->deposito}"));
        $this->ver('inventario/stocks?search=A')->assertJsonPath('data.0.total', '11.000000')->assertJsonCount(2, 'data.0.stocks');
    }

    public function test_idempotencia_permisos_y_validacion(): void
    {
        $p = $this->producto('A');
        $item = [['producto_id' => $p->id, 'cantidad' => 5, 'costo_unitario' => 1]];
        $this->operar('entrada', $item, clave: 'k1')->assertCreated();
        $this->operar('entrada', $item, clave: 'k1')->assertCreated()->assertHeader('Idempotent-Replayed');
        $this->assertSame('5.000000', $this->saldo($p)[0]);

        $this->operar('entrada', $item, ['observacion' => null])->assertJsonValidationErrors('observacion');
        $this->operar('entrada', [...$item, ...$item])->assertJsonValidationErrors('items.0.producto_id');
        $this->operar('salida', [['producto_id' => $p->id, 'cantidad' => -1]])->assertJsonValidationErrors('items.0.cantidad');
        $this->operar('venta', $item)->assertJsonValidationErrors('tipo');
        $servicio = $this->producto('S', ['tipo' => 'servicio', 'unidad' => 'ZZ']);
        $this->operar('entrada', [['producto_id' => $servicio->id, 'cantidad' => 1, 'costo_unitario' => 1]])->assertJsonValidationErrors('items.0.producto_id');

        $vendedor = $this->crearUsuarioConRol($this->empresa, 'Vendedor', 'v@test.pe');
        $this->ver('inventario/stocks', $vendedor)->assertOk();
        foreach (['entrada', 'conteo', 'transferencia'] as $tipo) {
            $this->operar($tipo, $item, user: $vendedor)->assertForbidden();
        }
        $this->ver('inventario/stocks', $this->crearUsuarioConRol($this->empresa, 'Cajero', 'c@test.pe'))->assertForbidden();
    }

    public function test_aislamiento_entre_empresas(): void
    {
        $ajeno = $this->producto('A');
        $almacenAjeno = $this->almacen;
        $op = $this->operar('inicial', [['producto_id' => $ajeno->id, 'cantidad' => 5, 'costo_unitario' => 1]])->json('data.id');

        ['empresa' => $this->empresa, 'owner' => $this->owner] = $this->crearEscenario('20100000002');
        $this->almacen = $this->enEmpresa(fn () => Almacen::query()->firstOrFail()->id);
        $propio = $this->producto('A');

        $this->operar('entrada', [['producto_id' => $ajeno->id, 'cantidad' => 1, 'costo_unitario' => 1]])->assertJsonValidationErrors('items.0.producto_id');
        $this->operar('entrada', [['producto_id' => $propio->id, 'cantidad' => 1, 'costo_unitario' => 1]], ['almacen_id' => $almacenAjeno])->assertJsonValidationErrors('almacen_id');
        $this->operar('inicial', [['producto_id' => $propio->id, 'cantidad' => 1, 'costo_unitario' => 1]])->assertCreated()->assertJsonPath('data.numero', 1);
        $this->ver("inventario/operaciones/{$op}")->assertNotFound();
        $this->ver("inventario/kardex?producto_id={$ajeno->id}&almacen_id={$almacenAjeno}")->assertJsonCount(0, 'data');
        $this->ver('inventario/stocks')->assertJsonCount(1, 'data')->assertJsonPath('valor_total', 1);
    }

    public function test_protege_productos_y_almacenes_con_movimientos(): void
    {
        $p = $this->producto('A');
        $this->operar('inicial', [['producto_id' => $p->id, 'cantidad' => 5, 'costo_unitario' => 1]], ['almacen_id' => $this->deposito]);
        $h = $this->headersEmpresa($this->empresa);
        $datos = [...$p->only(['tipo', 'sku', 'nombre', 'unidad', 'tip_afe_igv', 'afecto_icbper', 'sujeto_percepcion', 'precio_venta', 'activo']), 'precios' => []];

        $this->actingAs($this->owner);
        $this->putJson("/api/productos/{$p->id}", [...$datos, 'unidad' => 'KGM'], $h)->assertJsonValidationErrors('unidad');
        $this->putJson("/api/productos/{$p->id}", [...$datos, 'tipo' => 'servicio'], $h)->assertJsonValidationErrors('tipo');
        $this->putJson("/api/productos/{$p->id}", [...$datos, 'nombre' => 'Otro'], $h)->assertOk();
        $this->deleteJson("/api/productos/{$p->id}", [], $h)->assertUnprocessable();

        $sucursal = Almacen::withoutGlobalScopes()->find($this->deposito)->sucursal_id;
        $almacen = ['sucursal_id' => $sucursal, 'nombre' => 'Depósito', 'es_principal' => false, 'activo' => false];
        $this->putJson("/api/almacenes/{$this->deposito}", $almacen, $h)->assertJsonValidationErrors('activo');
        $this->deleteJson("/api/almacenes/{$this->deposito}", [], $h)->assertUnprocessable();
        $this->operar('transferencia', [['producto_id' => $p->id, 'cantidad' => 5]], ['almacen_id' => $this->deposito, 'almacen_destino_id' => $this->almacen])->assertCreated();
        $this->putJson("/api/almacenes/{$this->deposito}", $almacen, $h)->assertOk();
        $this->operar('entrada', [['producto_id' => $p->id, 'cantidad' => 5]], ['almacen_id' => $this->deposito])->assertJsonValidationErrors('almacen_id');

        // Un conteo sin diferencia no impide eliminar.
        $q = $this->producto('Q');
        $this->operar('conteo', [['producto_id' => $q->id, 'cantidad' => 0, 'cantidad_sistema' => 0]])->assertCreated();
        $this->deleteJson("/api/productos/{$q->id}", [], $h)->assertOk();

        $this->expectException(\LogicException::class);
        $this->enEmpresa(fn () => MovimientoInventario::query()->firstOrFail()->update(['cantidad' => 1]));
    }

    public function test_importa_stock_inicial(): void
    {
        $a = $this->producto('A');
        $b = $this->producto('B', ['codigo_barras' => '775123']);
        $this->producto('S', ['tipo' => 'servicio', 'unidad' => 'ZZ']);
        $importar = function (array $filas, bool $actualizar = false) {
            $ruta = tempnam(sys_get_temp_dir(), 'stk');
            $w = new Writer;
            $w->openToFile($ruta);
            foreach ([['Código interno', 'Almacén', 'Cantidad', 'Costo unitario'], ...$filas] as $f) {
                $w->addRow(Row::fromValues($f));
            }
            $w->close();
            $r = $this->actingAs($this->owner)->post('/api/importaciones/stock', [
                'archivo' => new UploadedFile($ruta, 's.xlsx', null, null, true), 'simular' => '0', 'actualizar' => $actualizar ? '1' : '0',
            ], $this->headersEmpresa($this->empresa));
            @unlink($ruta);

            return $r;
        };

        $filas = [['A', null, 10, 2.5], [775123, 'deposito', 4.5, 3], ['A', 'Depósito', 1, 2]];
        $importar($filas)->assertOk()->assertJsonPath('data.creados', 3)->assertJsonPath('data.aplicado', true);
        $this->assertSame(['10.000000', '2.500000'], $this->saldo($a));
        $this->assertSame(['4.500000', '3.000000'], $this->saldo($b, $this->deposito));
        $this->assertSame(2, DB::table('operaciones_inventario')->count()); // una por almacén
        $importar($filas)->assertJsonPath('data.omitidos', 3)->assertJsonPath('data.creados', 0);
        $importar($filas, actualizar: true)->assertUnprocessable();

        $r = $importar([['B', null, 5, 1], ['B', null, 5, 1], ['NO', null, 1, 1], ['S', null, 1, 1], ['B', 'Otro', 1, 1], ['B', null, 0, 1]]);
        $this->assertSame([3, 4, 5, 6, 7], array_column($r->json('data.errores'), 'fila'));
        $this->assertSame('0.000000', $this->saldo($b)[0]);
    }
}
