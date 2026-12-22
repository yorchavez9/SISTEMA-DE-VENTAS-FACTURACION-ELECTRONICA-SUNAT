<?php

namespace Tests\Feature\Guias;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Almacen;
use App\Models\Empresa;
use App\Models\EmpresaIntegracion;
use App\Models\Guia;
use App\Models\Producto;
use App\Models\Serie;
use App\Models\Sucursal;
use App\Models\Tercero;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class GuiasTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://api.facturacion.test/api/v1';

    private Empresa $empresa;

    private User $owner;

    private Almacen $almacen;

    private Tercero $cliente;

    private Producto $producto;

    private Serie $serie;

    /** @var list<array<string, mixed>> guías recibidas por la API */
    private array $recibidas = [];

    /** @var array<int, array<string, mixed>> */
    private array $enApi = [];

    /** Falla del próximo POST de guía: null, 'rechaza' o 'pierde' (la crea, pero la respuesta no llega). */
    private ?string $falla = null;

    /** Si SUNAT rechaza la guía al consultar su ticket. */
    private bool $sunatRechaza = false;

    /** @var list<array<string, mixed>> correcciones recibidas por la API (PUT) */
    private array $correcciones = [];

    /** @var list<array<string, mixed>> facturas recibidas por la API */
    private array $facturas = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.sunat_api.allowed_hosts' => [], 'services.sunat_api.allow_private_hosts' => true]);
        ['empresa' => $this->empresa, 'owner' => $this->owner] = $this->crearEscenario();
        $this->en(function (): void {
            $this->almacen = Almacen::query()->where('es_principal', true)->firstOrFail();
            $this->almacen->sucursal->update(['direccion' => 'AV ITALIA 123, RIMAC', 'ubigeo' => '150203', 'cod_local' => '0000']);
            EmpresaIntegracion::query()->firstOrFail()->update(['api_base_url' => self::URL, 'api_key' => 'K', 'api_secret' => 'S', 'estado' => 'verificada', 'gre_configurado' => true]);
            $serie = fn (string $tipo, string $s) => Serie::create([
                'sucursal_id' => $this->almacen->sucursal_id, 'tipo_comprobante' => $tipo, 'serie' => $s, 'correlativo_actual' => 0, 'activo' => true, 'api_serie_id' => 1,
            ]);
            $serie('01', 'F001');
            $this->serie = $serie('09', 'T001');
            $this->cliente = Tercero::create(['tipo_doc' => '6', 'num_doc' => '20100070970', 'razon_social' => 'CLIENTE SAC', 'direccion' => 'AV LIMA 456', 'ubigeo' => '150101', 'es_cliente' => true, 'activo' => true]);
            $this->producto = Producto::create(['tipo' => 'bien', 'sku' => 'P1', 'nombre' => 'Producto P1', 'unidad' => 'NIU', 'precio_venta' => 11.80, 'tip_afe_igv' => '10']);
        });
        $this->llamar('POST', 'inventario/operaciones', [
            'tipo' => 'inicial', 'almacen_id' => $this->almacen->id, 'items' => [['producto_id' => $this->producto->id, 'cantidad' => 10, 'costo_unitario' => 5]],
        ])->assertCreated();
        $this->simularApi();
    }

    private function en(callable $f): mixed
    {
        return app(EmpresaContext::class)->run($this->empresa, $f);
    }

    private function llamar(string $metodo, string $ruta, array $datos = [], ?User $user = null)
    {
        return $this->actingAs($user ?? $this->owner)->json($metodo, '/api/'.$ruta, $datos,
            [...$this->headersEmpresa($this->empresa), 'Idempotency-Key' => (string) Str::uuid()]);
    }

    private function vender(int $cantidad, array $extra = []): int
    {
        return $this->venta($cantidad, $extra)->assertCreated()->json('data.id');
    }

    private function venta(int $cantidad, array $extra = [])
    {
        return $this->llamar('POST', 'ventas/comprobantes', [
            'serie_id' => $this->en(fn () => Serie::query()->where('serie', 'F001')->value('id')), 'almacen_id' => $this->almacen->id,
            'tercero_id' => $this->cliente->id, 'forma_pago' => 'contado',
            'items' => [['producto_id' => $this->producto->id, 'cantidad' => $cantidad, 'precio_unitario' => 11.80]], ...$extra,
        ]);
    }

    /** Por venta, con vehículo y conductor propios («GRR - Transporte privado»). */
    private function guia(array $extra = [])
    {
        return $this->llamar('POST', 'guias', $this->datosGuia($extra));
    }

    private function datosGuia(array $extra = []): array
    {
        return [
            'serie_id' => $this->serie->id, 'cod_traslado' => '01', 'mod_traslado' => '02', 'fecha_traslado' => today()->toDateString(),
            'tercero_id' => $this->cliente->id, 'almacen_id' => $this->almacen->id, 'llegada_ubigeo' => '150101', 'llegada_direccion' => 'AV LIMA 456, CERCADO',
            'peso_total' => 12.5, 'und_peso_total' => 'KGM', 'num_bultos' => 2,
            'vehiculo' => ['placa' => 'abc-123'],
            'conductores' => [['tipo_doc' => '1', 'num_doc' => '44004400', 'nombres' => 'Roberto', 'apellidos' => 'Rodriguez', 'licencia' => 'q44004400']],
            'items' => [['producto_id' => $this->producto->id, 'cantidad' => 2]], ...$extra,
        ];
    }

    private function simularApi(): void
    {
        Http::preventStrayRequests();
        Http::fake(function (Request $r) {
            $ruta = Str::after(parse_url($r->url(), PHP_URL_PATH), '/api/v1');
            if ($r->method() === 'POST' && $ruta === '/facturas') {
                $this->facturas[] = $r->data();

                return Http::response(['estado' => 'exito', 'datos' => ['id' => 500, 'serie' => 'F001', 'correlativo' => $r['correlativo'],
                    'cliente' => $r['cliente'], 'totales' => ['total' => 0], 'sunat' => ['estado' => 'aceptado', 'codigo' => '0']]], 201);
            }
            if ($r->method() === 'GET' && $ruta === '/facturas') {
                return Http::response(['estado' => 'exito', 'datos' => ['datos' => []]]);
            }
            if ($r->method() === 'POST' && $ruta === '/guias-remision') {
                $this->recibidas[] = $r->data();
                if ($this->falla === 'rechaza') {
                    $this->falla = null;

                    return Http::response(['estado' => 'error', 'mensaje' => 'Datos inválidos', 'errores' => ['vehiculo.placa' => ['Placa inválida']]], 422);
                }
                $id = 70 + count($this->enApi);
                $this->enApi[$id] = ['id' => $id, 'serie' => $r['serie'], 'correlativo' => count($this->enApi) + 1, 'destinatario' => $r['destinatario'],
                    'created_at' => now()->toIso8601String(), 'sunat' => ['estado' => 'enviado', 'codigo' => null]];
                if ($this->falla === 'pierde') {
                    $this->falla = null;
                    throw new ConnectionException('timeout');
                }

                return Http::response(['estado' => 'exito', 'datos' => $this->enApi[$id]], 201);
            }
            if ($r->method() === 'GET' && $ruta === '/guias-remision') {
                return Http::response(['estado' => 'exito', 'datos' => ['datos' => array_values($this->enApi)]]);
            }
            if ($r->method() === 'PUT' && preg_match('#^/guias-remision/(\d+)$#', $ruta)) {
                $this->correcciones[] = $r->data();

                return Http::response(['estado' => 'exito', 'datos' => ['id' => 70]]);
            }
            if ($r->method() === 'GET' && preg_match('#^/guias-remision/(\d+)/estado$#', $ruta, $m) && $this->sunatRechaza) {
                return Http::response(['estado' => 'exito', 'datos' => [...$this->enApi[$m[1]], 'sunat' => ['estado' => 'rechazado', 'codigo' => '2554', 'descripcion' => 'Placa no registrada']]]);
            }
            if ($r->method() === 'GET' && preg_match('#^/guias-remision/(\d+)/estado$#', $ruta, $m)) {
                return Http::response(['estado' => 'exito', 'datos' => [...$this->enApi[$m[1]], 'sunat' => ['estado' => 'aceptado', 'codigo' => '0', 'descripcion' => 'La Guia ha sido aceptada']]]);
            }
            if ($r->method() === 'GET' && preg_match('#^/guias-remision/(\d+)/pdf$#', $ruta)) {
                return Http::response('%PDF-1.4', 200, ['Content-Type' => 'application/pdf']);
            }

            return Http::response(['estado' => 'error', 'mensaje' => "No simulado: {$r->method()} {$ruta}"], 500);
        });
    }

    public function test_guia_por_venta_se_envia_como_el_ejemplo_y_queda_aceptada(): void
    {
        $venta = $this->vender(3);
        $this->llamar('GET', "guias/venta/{$venta}")->assertOk()
            ->assertJsonPath('data.tercero.id', $this->cliente->id)->assertJsonPath('data.items.0.pendiente', '3');

        $id = $this->guia(['comprobante_id' => $venta])->assertCreated()
            ->assertJsonPath('data.numero', 'T001-1')->assertJsonPath('data.sunat_estado', 'enviado')->json('data.id');

        $p = $this->recibidas[0];
        $this->assertSame(['serie' => 'T001', 'cod_traslado' => '01', 'mod_traslado' => '02', 'partida_ubigeo' => '150203', 'llegada_ubigeo' => '150101'],
            array_intersect_key($p, array_flip(['serie', 'cod_traslado', 'mod_traslado', 'partida_ubigeo', 'llegada_ubigeo'])));
        $this->assertSame(['tipo_doc' => '6', 'num_doc' => '20100070970', 'razon_social' => 'CLIENTE SAC'], $p['destinatario']);
        $this->assertSame(['placa' => 'ABC123'], $p['vehiculo']);
        $this->assertSame(['tipo' => 'Principal', 'tipo_doc' => '1', 'num_doc' => '44004400', 'nombres' => 'ROBERTO', 'apellidos' => 'RODRIGUEZ', 'licencia' => 'Q44004400'], $p['conductor']);
        $this->assertEquals([['codigo' => 'P1', 'descripcion' => 'Producto P1', 'cantidad' => 2, 'unidad' => 'NIU']], $p['items']);
        $this->assertArrayNotHasKey('transportista', $p);
        $this->assertArrayNotHasKey('partida_ruc', $p);

        // Al abrirla se consulta el ticket.
        $this->llamar('GET', "guias/{$id}")->assertOk()->assertJsonPath('data.sunat_estado', 'aceptado')
            ->assertJsonPath('data.sunat_codigo', '0')->assertJsonPath('data.comprobante.id', $venta);
        $this->assertSame('%PDF-1.4', $this->llamar('GET', "guias/{$id}/pdf")->assertOk()->getContent());

        // Lo que queda de la venta.
        $this->llamar('GET', "guias/venta/{$venta}")->assertOk()->assertJsonPath('data.items.0.pendiente', '1');
        $this->guia(['comprobante_id' => $venta])->assertUnprocessable()->assertJsonValidationErrors('items.0.cantidad');
        $this->assertCount(1, $this->recibidas);
        $this->assertSame(1, $this->en(fn () => Serie::query()->find($this->serie->id)->correlativo_actual));
    }

    public function test_entre_establecimientos_propios_con_transportista(): void
    {
        $otro = $this->en(function () {
            $s = Sucursal::create(['nombre' => 'Sucursal Lima', 'cod_local' => '0001', 'direccion' => 'AV LIMA 456, CERCADO', 'ubigeo' => '150101', 'activo' => true]);

            return Almacen::create(['sucursal_id' => $s->id, 'nombre' => 'Almacén Lima', 'activo' => true]);
        });
        $mismo = $this->en(fn () => Almacen::create(['sucursal_id' => $this->almacen->sucursal_id, 'nombre' => 'Depósito', 'activo' => true]));
        $base = ['cod_traslado' => '04', 'mod_traslado' => '01', 'tercero_id' => null, 'llegada_ubigeo' => null, 'llegada_direccion' => null, 'vehiculo' => null, 'conductores' => [],
            'transportista' => ['num_doc' => '20000000002', 'razon_social' => 'TRANSPORTES SAC', 'nro_mtc' => '0001']];

        $this->guia([...$base, 'llegada_almacen_id' => $mismo->id])->assertUnprocessable()->assertJsonValidationErrors('llegada_almacen_id');
        $this->guia([...$base, 'llegada_almacen_id' => $otro->id, 'transportista' => ['num_doc' => '20100000001', 'razon_social' => 'YO']])
            ->assertUnprocessable()->assertJsonValidationErrors('transportista.num_doc');
        $this->guia([...$base, 'llegada_almacen_id' => $otro->id])->assertCreated();

        $p = $this->recibidas[0];
        $this->assertSame(['tipo_doc' => '6', 'num_doc' => '20100000001'], array_intersect_key($p['destinatario'], array_flip(['tipo_doc', 'num_doc'])));
        $this->assertSame(['20100000001', '0000', '20100000001', '0001', '150101', 'AV LIMA 456, CERCADO'],
            [$p['partida_ruc'], $p['partida_cod_local'], $p['llegada_ruc'], $p['llegada_cod_local'], $p['llegada_ubigeo'], $p['llegada_direccion']]);
        $this->assertSame(['tipo_doc' => '6', 'num_doc' => '20000000002', 'razon_social' => 'TRANSPORTES SAC', 'nro_mtc' => '0001'], $p['transportista']);
        $this->assertSame(today()->toDateString(), $p['fecha_de_entrega_al_transportista']);
        $this->assertArrayNotHasKey('vehiculo', $p);
    }

    public function test_guia_de_una_transferencia_lleva_solo_lo_transferido(): void
    {
        $otro = $this->en(function () {
            $s = Sucursal::create(['nombre' => 'Sucursal Lima', 'cod_local' => '0001', 'direccion' => 'AV LIMA 456', 'ubigeo' => '150101', 'activo' => true]);

            return Almacen::create(['sucursal_id' => $s->id, 'nombre' => 'Almacén Lima', 'activo' => true]);
        });
        $op = $this->llamar('POST', 'inventario/operaciones', [
            'tipo' => 'transferencia', 'almacen_id' => $this->almacen->id, 'almacen_destino_id' => $otro->id,
            'items' => [['producto_id' => $this->producto->id, 'cantidad' => 4]],
        ])->assertCreated()->json('data.id');
        $this->llamar('GET', "guias/transferencia/{$op}")->assertOk()
            ->assertJsonPath('data.almacen_destino_id', $otro->id)->assertJsonPath('data.items.0.pendiente', '4');

        $base = ['cod_traslado' => '04', 'tercero_id' => null, 'llegada_ubigeo' => null, 'llegada_direccion' => null, 'operacion_id' => $op, 'llegada_almacen_id' => $otro->id];
        $this->guia([...$base, 'items' => [['producto_id' => $this->producto->id, 'cantidad' => 5]]])->assertUnprocessable()->assertJsonValidationErrors('items.0.cantidad');
        $this->guia([...$base, 'llegada_almacen_id' => null])->assertUnprocessable();
        $this->guia([...$base, 'items' => [['producto_id' => $this->producto->id, 'cantidad' => 4]]])->assertCreated()->assertJsonPath('data.operacion_id', $op);
        $this->llamar('GET', "guias/transferencia/{$op}")->assertOk()->assertJsonCount(0, 'data.items');
        $this->guia([...$base, 'operacion_id' => null, 'cod_traslado' => '01', 'tercero_id' => $this->cliente->id, 'llegada_ubigeo' => '150101',
            'llegada_direccion' => 'AV LIMA 456', 'llegada_almacen_id' => null, 'comprobante_id' => null])->assertCreated();
        $this->guia([...$base, 'cod_traslado' => '01', 'tercero_id' => $this->cliente->id, 'llegada_ubigeo' => '150101', 'llegada_direccion' => 'AV LIMA'])
            ->assertUnprocessable()->assertJsonValidationErrors('operacion_id');
    }

    public function test_la_factura_declara_una_guia_emitida_antes(): void
    {
        $id = $this->guia()->assertCreated()->json('data.id');
        $this->llamar('GET', "guias/{$id}")->assertJsonPath('data.sunat_estado', 'aceptado');
        $this->llamar('GET', "ventas/guias?tercero_id={$this->cliente->id}")->assertOk()->assertJsonPath('data.0.numero', 'T001-1');

        $venta = $this->vender(2, ['guias' => [$id]]);
        $this->assertSame([['tipo_doc' => '09', 'nro_doc' => 'T001-1']], $this->facturas[0]['guias']);
        $this->llamar('GET', "ventas/comprobantes/{$venta}")->assertOk()->assertJsonPath('data.guias.0.numero', 'T001-1')->assertJsonPath('data.guias.0.en_factura', true);
        $this->llamar('GET', "ventas/guias?tercero_id={$this->cliente->id}")->assertOk()->assertJsonCount(0, 'data');

        // Ya declarada: otra factura no la puede usar.
        $this->venta(1, ['guias' => [$id]])->assertUnprocessable()->assertJsonValidationErrors('guias.0');
        $this->assertArrayNotHasKey('guias', $this->facturas[1] ?? []);
        $this->assertCount(1, $this->facturas);
    }

    public function test_reglas_de_emision(): void
    {
        $servicio = $this->en(fn () => Producto::create(['tipo' => 'servicio', 'sku' => 'S1', 'nombre' => 'Flete', 'unidad' => 'ZZ', 'precio_venta' => 10, 'tip_afe_igv' => '10']));
        $this->guia(['items' => [['producto_id' => $servicio->id, 'cantidad' => 1]]])->assertUnprocessable()->assertJsonValidationErrors('items.0.producto_id');
        $this->guia(['vehiculo' => null])->assertUnprocessable()->assertJsonValidationErrors('vehiculo.placa');
        $this->guia(['conductores' => []])->assertUnprocessable()->assertJsonValidationErrors('conductores');
        $this->guia(['fecha_traslado' => today()->subDay()->toDateString()])->assertUnprocessable()->assertJsonValidationErrors('fecha_traslado');
        $varios = $this->en(fn () => Tercero::create(['tipo_doc' => '0', 'num_doc' => '00000000', 'razon_social' => 'VARIOS', 'es_cliente' => true, 'activo' => true]));
        $this->guia(['tercero_id' => $varios->id])->assertUnprocessable()->assertJsonValidationErrors('tercero_id');

        // Vehículo menor M1/L: sin placa ni conductor.
        $this->guia(['vehiculo_m1l' => true, 'vehiculo' => null, 'conductores' => []])->assertCreated();
        $this->assertSame(['SUNAT_Envio_IndicadorTrasladoVehiculoM1L'], $this->recibidas[0]['indicadores']);
        $this->assertArrayNotHasKey('vehiculo', $this->recibidas[0]);

        $this->en(fn () => EmpresaIntegracion::query()->firstOrFail()->update(['gre_configurado' => false]));
        $this->guia()->assertUnprocessable()->assertJsonPath('message', 'Registre las credenciales de guías de remisión en Configuración > SUNAT y certificado.');
        $this->assertCount(1, $this->recibidas);
    }

    public function test_respuesta_perdida_se_adopta_sin_duplicar(): void
    {
        $this->falla = 'pierde';
        $id = $this->guia()->assertCreated()->assertJsonPath('data.sunat_estado', 'por_enviar')->json('data.id');

        $this->llamar('POST', "guias/{$id}/reintentar")->assertOk();
        $g = $this->en(fn () => Guia::query()->findOrFail($id));
        // Adoptada, se consulta su ticket en el mismo paso.
        $this->assertSame([70, 1, 'aceptado'], [$g->api_id, $g->correlativo, $g->sunat_estado]);
        $this->assertCount(1, $this->recibidas);
    }

    public function test_rechazo_de_datos_se_corrige_o_se_descarta(): void
    {
        $venta = $this->vender(2);
        $this->falla = 'rechaza';
        $id = $this->guia(['comprobante_id' => $venta])->assertCreated()->assertJsonPath('data.sunat_estado', 'error')
            ->assertJsonPath('data.envio_error', 'Datos inválidos Placa inválida')->json('data.id');
        $this->llamar('GET', "guias/{$id}/pdf")->assertUnprocessable();

        $this->llamar('POST', "guias/{$id}/descartar")->assertOk()->assertJsonPath('data.sunat_estado', 'descartado');
        $this->llamar('POST', "guias/{$id}/reintentar")->assertUnprocessable();
        // Lo descartado vuelve a estar por despachar.
        $this->llamar('GET', "guias/venta/{$venta}")->assertOk()->assertJsonPath('data.items.0.pendiente', '2');

        $aceptada = $this->guia()->assertCreated()->json('data.id');
        $this->llamar('POST', "guias/{$aceptada}/descartar")->assertUnprocessable();
    }

    public function test_corregir_una_guia_con_datos_rechazados_la_envia_de_nuevo(): void
    {
        $this->falla = 'rechaza';
        $id = $this->guia()->assertCreated()->assertJsonPath('data.sunat_estado', 'error')->json('data.id');

        $this->llamar('PUT', "guias/{$id}", $this->datosGuia(['vehiculo' => ['placa' => 'XYZ-789']]))->assertOk()
            ->assertJsonPath('data.sunat_estado', 'enviado')->assertJsonPath('data.numero', 'T001-1');
        $this->assertCount(2, $this->recibidas);
        $this->assertSame(['placa' => 'XYZ789'], $this->recibidas[1]['vehiculo']);
        $this->assertSame([], $this->correcciones);
    }

    public function test_guia_rechazada_por_sunat_se_corrige_en_la_api(): void
    {
        $venta = $this->vender(3);
        $this->sunatRechaza = true;
        $id = $this->guia(['comprobante_id' => $venta])->assertCreated()->json('data.id');
        $this->llamar('GET', "guias/{$id}")->assertJsonPath('data.sunat_estado', 'rechazado')->assertJsonPath('data.sunat_mensaje', 'Placa no registrada');
        // Rechazada, lo suyo vuelve a estar por despachar.
        $this->llamar('GET', "guias/venta/{$venta}")->assertJsonPath('data.items.0.pendiente', '3');

        $this->sunatRechaza = false;
        $this->llamar('PUT', "guias/{$id}", $this->datosGuia(['comprobante_id' => $venta, 'mod_traslado' => '01', 'vehiculo' => null, 'conductores' => [],
            'transportista' => ['num_doc' => '20000000002', 'razon_social' => 'TRANSPORTES SAC'], 'items' => [['producto_id' => $this->producto->id, 'cantidad' => 3]]]))
            ->assertOk()->assertJsonPath('data.sunat_estado', 'enviado')->assertJsonPath('data.sunat_mensaje', null);
        $this->assertCount(1, $this->recibidas);
        $this->assertCount(1, $this->correcciones);
        $this->assertSame('T001', $this->correcciones[0]['serie']);
        $this->assertArrayNotHasKey('vehiculo', $this->correcciones[0]);
        $this->assertSame('20000000002', $this->correcciones[0]['transportista']['num_doc']);

        $this->llamar('GET', "guias/{$id}")->assertJsonPath('data.sunat_estado', 'aceptado')->assertJsonPath('data.comprobante_id', $venta);
        $this->llamar('GET', "guias/venta/{$venta}")->assertJsonCount(0, 'data.items');
        $this->llamar('PUT', "guias/{$id}", $this->datosGuia())->assertUnprocessable();
    }

    public function test_permisos_y_aislamiento(): void
    {
        $vendedor = $this->crearUsuarioConRol($this->empresa, 'Vendedor');
        $this->llamar('GET', 'guias', [], $vendedor)->assertOk();
        $this->guia()->assertCreated();
        $this->llamar('POST', 'guias', [], $vendedor)->assertForbidden();
        $this->llamar('GET', 'guias/opciones', [], $vendedor)->assertForbidden();

        ['empresa' => $otra, 'owner' => $ajeno] = $this->crearEscenario('20100000002');
        $id = $this->en(fn () => Guia::query()->value('id'));
        $this->actingAs($ajeno)->getJson("/api/guias/{$id}", $this->headersEmpresa($otra))->assertNotFound();
    }
}
