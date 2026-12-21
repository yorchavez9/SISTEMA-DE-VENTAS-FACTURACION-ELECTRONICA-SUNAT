<?php

namespace Tests\Feature\Ventas;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Almacen;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\EmpresaIntegracion;
use App\Models\PlanSaas;
use App\Models\Producto;
use App\Models\Serie;
use App\Models\Stock;
use App\Models\SuscripcionSaas;
use App\Models\TasaTributaria;
use App\Models\Tercero;
use App\Models\User;
use App\Modules\Ventas\Jobs\EmitirComprobante;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class VentasTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://api.facturacion.test/api/v1';

    private Empresa $empresa;

    private User $owner;

    private int $almacen;

    private Serie $factura;

    private Serie $boleta;

    private Producto $producto;

    private Tercero $cliente;

    /** @var array<int, array<string, mixed>> comprobantes que "tiene" la API simulada */
    private array $enApi = [];

    /** @var list<array<string, mixed>> cuerpos recibidos al crear */
    private array $recibidos = [];

    /** Falla del próximo POST: null, 'rechaza' o 'pierde' (crea, pero la respuesta no llega). */
    private ?string $falla = null;

    /** @var list<array<string, mixed>> resúmenes pedidos a la API */
    private array $resumenes = [];

    /** @var array<string, mixed> respuesta de /resumenes/{id}/estado (su formato real aún no se conoce) */
    private array $estadoResumen = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.sunat_api.allowed_hosts' => [], 'services.sunat_api.allow_private_hosts' => true]);
        ['empresa' => $this->empresa, 'owner' => $this->owner] = $this->crearEscenario();
        $this->en(function (): void {
            $almacen = Almacen::query()->where('es_principal', true)->firstOrFail();
            $this->almacen = $almacen->id;
            EmpresaIntegracion::query()->firstOrFail()->update([
                'api_base_url' => self::URL, 'api_key' => 'K', 'api_secret' => 'S', 'estado' => 'verificada',
            ]);
            $serie = fn (string $tipo, string $s, int $n) => Serie::create([
                'sucursal_id' => $almacen->sucursal_id, 'tipo_comprobante' => $tipo, 'serie' => $s, 'correlativo_actual' => $n, 'activo' => true, 'api_serie_id' => 1,
            ]);
            $this->factura = $serie('01', 'F001', 5);
            $this->boleta = $serie('03', 'B001', 0);
            $this->cliente = Tercero::create([
                'tipo_doc' => '6', 'num_doc' => '20100070970', 'razon_social' => 'CLIENTE SAC', 'direccion' => 'AV 1', 'es_cliente' => true, 'activo' => true,
            ]);
        });
        $this->producto = $this->producto('P1');
        $this->stock($this->producto, 10);
        $this->simularApi();
    }

    private function en(callable $f): mixed
    {
        return app(EmpresaContext::class)->run($this->empresa, $f);
    }

    private function producto(string $sku, array $extra = []): Producto
    {
        return $this->en(fn () => Producto::create([
            'tipo' => 'bien', 'sku' => $sku, 'nombre' => "Producto {$sku}", 'unidad' => 'NIU', 'precio_venta' => 11.80, 'tip_afe_igv' => '10', ...$extra,
        ])->refresh());
    }

    private function stock(Producto $p, int $cantidad): void
    {
        $this->llamar('POST', 'inventario/operaciones', [
            'tipo' => 'inicial', 'almacen_id' => $this->almacen, 'items' => [['producto_id' => $p->id, 'cantidad' => $cantidad, 'costo_unitario' => 5]],
        ])->assertCreated();
    }

    private function hay(Producto $p): float
    {
        return (float) Stock::withoutGlobalScopes()->where('producto_id', $p->id)->value('cantidad');
    }

    private function llamar(string $metodo, string $ruta, array $datos = [], ?User $user = null, ?string $clave = null)
    {
        return $this->actingAs($user ?? $this->owner)->json($metodo, '/api/'.$ruta, $datos,
            [...$this->headersEmpresa($this->empresa), 'Idempotency-Key' => $clave ?? (string) Str::uuid()]);
    }

    private function vender(array $extra = [], ?User $user = null, ?string $clave = null)
    {
        return $this->llamar('POST', 'ventas/comprobantes', [
            'serie_id' => $this->factura->id, 'almacen_id' => $this->almacen, 'tercero_id' => $this->cliente->id, 'forma_pago' => 'contado',
            'items' => [['producto_id' => $this->producto->id, 'cantidad' => 2, 'precio_unitario' => 11.80]], ...$extra,
        ], $user, $clave);
    }

    private function procesar(int $id): Comprobante
    {
        EmitirComprobante::dispatchSync($this->empresa->id, $id);

        return $this->en(fn () => Comprobante::findOrFail($id));
    }

    /** Formato comprobado en beta: crea como "enviado" y al consultarlo ya está "aceptado". */
    private function simularApi(): void
    {
        Http::preventStrayRequests();
        Http::fake(function (Request $r) {
            $ruta = Str::after(parse_url($r->url(), PHP_URL_PATH), '/api/v1');
            if ($r->method() === 'POST' && in_array($ruta, ['/facturas', '/boletas'], true)) {
                $d = $r->data();
                $this->recibidos[] = $d;
                if ($this->falla === 'rechaza') {
                    return Http::response(['estado' => 'error', 'mensaje' => 'Datos inválidos', 'errores' => ['items' => ['Unidad inválida']]], 422);
                }
                $id = 100 + count($this->enApi);
                $total = array_sum(array_map(fn ($i) => $i['cantidad'] * $i['precio_unitario'], $d['items']));
                $this->enApi[$id] = [
                    'id' => $id, 'serie' => $d['serie'], 'correlativo' => $d['correlativo'], 'cliente' => $d['cliente'],
                    'totales' => ['total' => round($total, 2)],
                    'fecha' => $d['fecha_emision'],
                    'sunat' => ['estado' => ($d['solo_registro'] ?? false) || ! ($d['enviar_automatico'] ?? true) ? 'pendiente' : 'enviado', 'codigo' => null, 'notas' => []],
                ];
                if ($this->falla === 'pierde') {
                    $this->falla = null;
                    throw new ConnectionException('timeout');
                }

                return Http::response(['estado' => 'exito', 'datos' => $this->enApi[$id]], 201);
            }
            if ($ruta === '/resumenes') { // toma todas las boletas pendientes de la fecha
                $this->resumenes[] = $r->data();
                if ($this->falla === 'rechaza') {
                    return Http::response(['estado' => 'error', 'mensaje' => 'Sin certificado'], 422);
                }
                foreach ($this->enApi as &$b) {
                    if ($b['sunat']['estado'] === 'pendiente' && $b['fecha'] === $r['fecha_resumen']) {
                        $b['sunat']['estado'] = 'enviado';
                    }
                }
                unset($b);
                if ($this->falla === 'pierde') {
                    $this->falla = null;
                    throw new ConnectionException('timeout');
                }

                return Http::response(['estado' => 'exito', 'datos' => ['id' => 900]], 201);
            }
            if (str_ends_with($ruta, '/estado')) {
                return Http::response(['estado' => 'exito', 'datos' => $this->estadoResumen]);
            }
            if ($r->method() === 'POST' && preg_match('#/(\d+)/enviar$#', $ruta, $m)) {
                $this->enApi[(int) $m[1]]['sunat']['estado'] = 'enviado';

                return Http::response(['estado' => 'exito', 'datos' => []]);
            }
            if (preg_match('#/(\d+)/pdf$#', $ruta)) {
                return Http::response('%PDF-1.4', 200, ['Content-Type' => 'application/pdf']);
            }
            if (preg_match('#/(\d+)$#', $ruta, $m)) {
                $c = &$this->enApi[(int) $m[1]];
                if ($c['sunat']['estado'] === 'enviado') {
                    $c['sunat'] = ['estado' => 'aceptado', 'codigo' => '0', 'descripcion' => 'Ha sido aceptada', 'notas' => [], 'hash_cpe' => 'HASH='];
                }

                return Http::response(['estado' => 'exito', 'datos' => $c]);
            }
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

            return Http::response(['estado' => 'exito', 'datos' => ['datos' => array_values(array_filter($this->enApi,
                fn ($c) => $c['serie'] === $q['serie'] && (int) $c['correlativo'] === (int) $q['correlativo'])), 'paginacion' => []]]);
        });
    }

    public function test_emite_factura_descuenta_stock_y_queda_aceptada(): void
    {
        $r = $this->vender(['items' => [['producto_id' => $this->producto->id, 'cantidad' => 2, 'precio_unitario' => 11.80, 'descuento' => 0]]])->assertCreated()
            ->assertJsonPath('data.numero', 'F001-6')->assertJsonPath('data.total', '23.60')->assertJsonPath('data.igv', '3.60')
            ->assertJsonPath('data.gravadas', '20.00')->assertJsonPath('data.sunat_estado', 'enviado')->json('data');

        $this->assertSame(8.0, $this->hay($this->producto));
        $this->assertSame('0101', $this->recibidos[0]['tipo_operacion']);
        $this->assertSame(6, $this->recibidos[0]['correlativo']);
        $this->assertSame(['tipo_doc' => '6', 'num_doc' => '20100070970', 'razon_social' => 'CLIENTE SAC', 'direccion' => 'AV 1'], $this->recibidos[0]['cliente']);
        $this->assertArrayNotHasKey('descuentos', $this->recibidos[0]['items'][0]);

        $c = $this->procesar($r['id']);
        $this->assertSame(['aceptado', '0', 'HASH=', '23.60'], [$c->sunat_estado, $c->sunat_codigo, $c->hash_cpe, $c->api_total]);
        $this->assertCount(1, $this->recibidos);

        $this->llamar('GET', 'ventas/comprobantes?search=F001-6&sunat_estado=aceptado')->assertOk()->assertJsonCount(1, 'data');
        $this->llamar('GET', "inventario/kardex?producto_id={$this->producto->id}&almacen_id={$this->almacen}")->assertOk()
            ->assertJsonPath('data.0.motivo', 'venta')->assertJsonPath('data.0.documento.numero', 'F001-6');
        $this->assertSame('%PDF-1.4', $this->llamar('GET', "ventas/comprobantes/{$r['id']}/pdf?formato=ticket-80")->assertOk()->getContent());
        $this->llamar('POST', "ventas/comprobantes/{$r['id']}/enviar")->assertUnprocessable();
        $this->llamar('POST', "ventas/comprobantes/{$r['id']}/anular")->assertUnprocessable();
    }

    public function test_respuesta_perdida_no_duplica_en_la_api(): void
    {
        $this->falla = 'pierde';
        $id = $this->vender()->assertCreated()->assertJsonPath('data.sunat_estado', 'por_enviar')->json('data.id');

        $c = $this->procesar($id);
        $this->assertSame(100, (int) $c->api_id);
        $this->assertCount(1, $this->recibidos);
        $this->assertSame('aceptado', $this->procesar($id)->sunat_estado);
    }

    public function test_no_adopta_un_numero_ajeno(): void
    {
        $this->enApi[50] = ['id' => 50, 'serie' => 'F001', 'correlativo' => 6, 'cliente' => ['num_doc' => '20999999999'], 'totales' => ['total' => 23.6], 'sunat' => ['estado' => 'aceptado']];

        $this->vender()->assertCreated()->assertJsonPath('data.sunat_estado', 'error')->assertJsonPath('data.api_id', null);
        $this->assertCount(0, $this->recibidos);
    }

    public function test_doble_clic_registra_una_sola_venta(): void
    {
        $clave = (string) Str::uuid();
        $a = $this->vender([], null, $clave)->assertCreated()->json('data.id');
        $this->assertSame($a, $this->vender([], null, $clave)->assertCreated()->json('data.id'));
        $this->assertSame(8.0, $this->hay($this->producto));
        $this->assertCount(1, $this->recibidos);
    }

    public function test_rechazo_de_la_api_permite_anular_y_devuelve_stock(): void
    {
        $this->falla = 'rechaza';
        $id = $this->vender()->assertCreated()->assertJsonPath('data.sunat_estado', 'error')
            ->assertJsonPath('data.envio_error', 'Datos inválidos Unidad inválida')->json('data.id');
        $this->procesar($id);
        $this->assertCount(1, $this->recibidos, 'un error de datos no se reintenta solo');

        $vendedor = $this->crearUsuarioConRol($this->empresa, 'Vendedor');
        $this->llamar('POST', "ventas/comprobantes/{$id}/anular", [], $vendedor)->assertForbidden();
        $this->llamar('POST', "ventas/comprobantes/{$id}/anular")->assertOk()->assertJsonPath('data.estado', 'anulado');
        $this->assertSame(10.0, $this->hay($this->producto));
        $this->llamar('POST', "ventas/comprobantes/{$id}/anular")->assertUnprocessable();
        $this->llamar('POST', "ventas/comprobantes/{$id}/enviar")->assertUnprocessable();
    }

    public function test_reintentar_uno_con_error(): void
    {
        $this->falla = 'rechaza';
        $id = $this->vender()->json('data.id');
        $this->falla = null;
        $this->llamar('POST', "ventas/comprobantes/{$id}/enviar")->assertOk()->assertJsonPath('data.sunat_estado', 'enviado')->assertJsonPath('data.envio_error', null);
    }

    public function test_sin_stock_no_vende_ni_gasta_numero(): void
    {
        $this->vender(['items' => [['producto_id' => $this->producto->id, 'cantidad' => 11, 'precio_unitario' => 11.80]]])
            ->assertJsonValidationErrors('items.0.cantidad');

        $this->assertSame(10.0, $this->hay($this->producto));
        $this->assertSame(5, (int) $this->en(fn () => $this->factura->refresh()->correlativo_actual));
        $this->assertSame(0, Comprobante::withoutGlobalScopes()->count());
        Http::assertNothingSent();
    }

    public function test_un_servicio_no_lleva_stock(): void
    {
        $s = $this->producto('S1', ['tipo' => 'servicio', 'unidad' => 'ZZ']);
        $this->vender(['items' => [['producto_id' => $s->id, 'cantidad' => 3, 'precio_unitario' => 100]]])->assertCreated();
        $this->assertSame(0, Stock::withoutGlobalScopes()->where('producto_id', $s->id)->count());
    }

    public function test_reglas_del_cliente(): void
    {
        $this->vender(['tercero_id' => null])->assertJsonValidationErrors('tercero_id');

        $boleta = ['serie_id' => $this->boleta->id, 'tercero_id' => null];
        $this->vender($boleta)->assertCreated()->assertJsonPath('data.cliente_nombre', 'CONSUMIDOR FINAL')->assertJsonPath('data.numero', 'B001-1');
        $this->assertArrayNotHasKey('tipo_operacion', $this->recibidos[0]);
        $this->assertSame('99999999', $this->recibidos[0]['cliente']['num_doc']);

        $caro = fn (float $p) => [...$boleta, 'items' => [['producto_id' => $this->producto->id, 'cantidad' => 1, 'precio_unitario' => $p]]];
        $this->vender($caro(700))->assertJsonValidationErrors('tercero_id');
        $this->vender($caro(699.99))->assertCreated();
    }

    public function test_credito_exige_cuotas_exactas(): void
    {
        $cuota = fn (string $monto, int $dias = 30) => ['monto' => $monto, 'fecha_pago' => today()->addDays($dias)->toDateString()];
        $this->vender(['forma_pago' => 'credito'])->assertJsonValidationErrors('cuotas');
        $this->vender(['forma_pago' => 'credito', 'cuotas' => [$cuota('23.59')]])->assertJsonValidationErrors('cuotas');
        $this->vender(['forma_pago' => 'credito', 'cuotas' => [$cuota('23.60', 0)]])->assertJsonValidationErrors('cuotas.0.fecha_pago');
        $this->vender(['forma_pago' => 'credito', 'cuotas' => [$cuota('10.00', 60), $cuota('13.60')]])->assertCreated()
            ->assertJsonPath('data.fecha_vencimiento', today()->addDays(60)->toDateString());

        $this->assertSame('Credito', $this->recibidos[0]['forma_pago']);
        $this->assertEquals([13.6, 10], array_map(fn ($c) => $c['monto'], $this->recibidos[0]['cuotas']));
    }

    public function test_detraccion_solo_en_facturas_sobre_el_umbral(): void
    {
        $tasa = TasaTributaria::create(['tipo' => 'detraccion', 'codigo' => '998', 'descripcion' => 'Prueba', 'porcentaje' => 12, 'umbral' => 700, 'activo' => true]);
        $s = $this->producto('S1', ['tipo' => 'servicio', 'unidad' => 'ZZ', 'detraccion_tasa_id' => $tasa->id]);
        $items = fn (float $precio) => ['items' => [['producto_id' => $s->id, 'cantidad' => 1, 'precio_unitario' => $precio]]];

        $this->vender($items(700))->assertCreated()->assertJsonPath('data.detraccion', null);
        $this->vender($items(1001))->assertJsonValidationErrors('items'); // falta la cuenta del Banco de la Nación
        $this->empresa->update(['cuenta_detracciones' => '00-123-456789']);
        $this->vender($items(1001))->assertCreated()->assertJsonPath('data.detraccion.monto', '120.00');
        $this->assertEquals([
            'tipo_operacion' => '1001', 'cod_bien' => '998', 'cod_medio_pago' => '001', 'cta_banco' => '00-123-456789', 'porcentaje' => 12, 'monto' => 120,
        ], end($this->recibidos)['detraccion']);

        $mezcla = $items(1001);
        $mezcla['items'][] = ['producto_id' => $this->producto->id, 'cantidad' => 1, 'precio_unitario' => 10];
        $this->vender($mezcla)->assertJsonValidationErrors('items');
    }

    public function test_vendedor_no_rebaja_ni_ve_costos(): void
    {
        $vendedor = $this->crearUsuarioConRol($this->empresa, 'Vendedor');
        $item = ['producto_id' => $this->producto->id, 'cantidad' => 1, 'precio_unitario' => 11.80];
        $this->vender(['items' => [[...$item, 'precio_unitario' => 11.79]]], $vendedor)->assertJsonValidationErrors('items.0.precio_unitario');
        $this->vender(['items' => [[...$item, 'descuento' => 1]]], $vendedor)->assertJsonValidationErrors('items.0.descuento');
        $this->vender(['items' => [$item]], $vendedor)->assertCreated();

        $fila = $this->llamar('GET', "ventas/productos?almacen_id={$this->almacen}", [], $vendedor)->assertOk()->json('data.0');
        $this->assertEqualsCanonicalizing(['id', 'sku', 'nombre', 'unidad', 'precio_venta', 'precios', 'stock'], array_keys($fila));
        $this->assertSame(9.0, (float) $fila['stock']);
    }

    public function test_envio_diferido_espera_a_que_lo_envien(): void
    {
        $this->empresa->update(['envio_diferido' => true]);
        $id = $this->vender()->assertCreated()->assertJsonPath('data.sunat_estado', 'pendiente')->json('data.id');
        $this->assertFalse($this->recibidos[0]['enviar_automatico']);
        $this->assertSame('pendiente', $this->procesar($id)->sunat_estado);

        $this->llamar('POST', "ventas/comprobantes/{$id}/enviar")->assertOk()->assertJsonPath('data.sunat_estado', 'aceptado');
    }

    public function test_requiere_api_y_serie_sincronizada(): void
    {
        $this->en(fn () => $this->factura->update(['api_serie_id' => null]));
        $this->vender()->assertJsonValidationErrors('serie_id');
        $this->en(fn () => EmpresaIntegracion::query()->firstOrFail()->update(['estado' => 'error']));
        $this->vender()->assertUnprocessable();
        $this->assertSame(0, Comprobante::withoutGlobalScopes()->count());
    }

    private function boletaResumen(array $extra = []): int
    {
        return $this->vender(['serie_id' => $this->boleta->id, 'envio_modo' => 'resumen',
            'items' => [['producto_id' => $this->producto->id, 'cantidad' => 1, 'precio_unitario' => 11.80]], ...$extra])->assertCreated()->json('data.id');
    }

    private function estado(int $id): string
    {
        return $this->en(fn () => Comprobante::findOrFail($id)->sunat_estado);
    }

    public function test_resumen_diario_envia_juntas_las_boletas_del_dia(): void
    {
        $a = $this->boletaResumen();
        $b = $this->boletaResumen();
        $individual = $this->boletaResumen(['envio_modo' => 'individual']);
        $this->assertTrue($this->recibidos[0]['solo_registro']);
        $this->assertArrayNotHasKey('solo_registro', $this->recibidos[2]);
        $this->assertSame(['pendiente', 'pendiente', 'enviado'], array_map($this->estado(...), [$a, $b, $individual]));

        $this->llamar('GET', 'facturacion/resumenes/pendientes')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cantidad', 2)->assertJsonPath('data.0.fecha', today()->toDateString())->assertJsonPath('data.0.vencido', false);
        $id = $this->llamar('POST', 'facturacion/resumenes', ['fecha' => today()->toDateString()])->assertCreated()
            ->assertJsonPath('data.estado', 'enviado')->assertJsonPath('data.cantidad', 2)->assertJsonPath('data.total', '23.60')->json('data.id');
        $this->assertSame([['fecha_resumen' => today()->toDateString()]], $this->resumenes);

        // En proceso: no se puede repetir ni enviar una boleta por separado.
        $this->llamar('POST', 'facturacion/resumenes', ['fecha' => today()->toDateString()])->assertUnprocessable();
        $this->llamar('POST', "ventas/comprobantes/{$a}/enviar")->assertUnprocessable();

        // La respuesta del estado no trae nada reconocible: deciden las boletas.
        $this->llamar('POST', "facturacion/resumenes/{$id}/consultar")->assertOk()->assertJsonPath('data.estado', 'aceptado')
            ->assertJsonPath('data.boletas.0.sunat_estado', 'aceptado')->assertJsonCount(2, 'data.boletas');
        $this->assertCount(1, $this->resumenes);
    }

    public function test_resumen_sin_respuesta_no_se_repite_y_se_resuelve_por_las_boletas(): void
    {
        $a = $this->boletaResumen();
        $this->falla = 'pierde';
        $id = $this->llamar('POST', 'facturacion/resumenes', ['fecha' => today()->toDateString()])->assertCreated()->assertJsonPath('data.estado', 'sin_respuesta')->json('data.id');
        $this->llamar('POST', 'facturacion/resumenes', ['fecha' => today()->toDateString()])->assertUnprocessable();

        $this->travel(11)->minutes();
        $this->artisan('ventas:pendientes')->assertSuccessful();
        $this->assertSame('aceptado', $this->estado($a));
        $this->llamar('GET', "facturacion/resumenes/{$id}")->assertJsonPath('data.estado', 'aceptado');
        $this->assertCount(1, $this->resumenes);
    }

    public function test_resumen_con_error_libera_las_boletas(): void
    {
        $a = $this->boletaResumen();
        $this->falla = 'rechaza';
        $this->llamar('POST', 'facturacion/resumenes', ['fecha' => today()->toDateString()])->assertCreated()
            ->assertJsonPath('data.estado', 'error')->assertJsonPath('data.envio_error', 'Sin certificado');
        $this->falla = null;
        $this->llamar('POST', "ventas/comprobantes/{$a}/enviar")->assertOk()->assertJsonPath('data.envio_modo', 'individual')->assertJsonPath('data.sunat_estado', 'aceptado');
        $this->llamar('POST', 'facturacion/resumenes', ['fecha' => today()->toDateString()])->assertUnprocessable();
    }

    public function test_tarea_nocturna_genera_un_resumen_por_fecha_dentro_del_plazo(): void
    {
        $this->empresa->update(['boleta_envio_default' => 'resumen']);
        $vieja = $this->boletaResumen(['envio_modo' => null]); // usa la preferencia de la empresa
        $this->travel(5)->days();
        $ayer = $this->boletaResumen();
        $this->travel(3)->days();
        $hoy = $this->boletaResumen();

        $this->artisan('ventas:resumenes')->assertSuccessful();
        $this->artisan('ventas:resumenes')->assertSuccessful();
        $this->assertSame([today()->subDays(3)->toDateString(), today()->toDateString()], array_column($this->resumenes, 'fecha_resumen'));
        $this->assertSame('pendiente', $this->estado($vieja));
        $this->llamar('GET', 'facturacion/resumenes/pendientes')->assertJsonPath('data.0.vencido', true);
        $this->llamar('POST', 'facturacion/resumenes', ['fecha' => today()->subDays(8)->toDateString()])->assertUnprocessable();

        $this->travel(11)->minutes();
        $this->artisan('ventas:pendientes')->assertSuccessful();
        $this->assertSame(['aceptado', 'aceptado'], [$this->estado($ayer), $this->estado($hoy)]);
    }

    public function test_resumen_solo_para_boletas_y_con_permiso(): void
    {
        $this->vender(['envio_modo' => 'resumen'])->assertJsonValidationErrors('envio_modo');
        $this->boletaResumen();
        $vendedor = $this->crearUsuarioConRol($this->empresa, 'Vendedor');
        $this->llamar('POST', 'facturacion/resumenes', ['fecha' => today()->toDateString()], $vendedor)->assertForbidden();

        ['empresa' => $otra, 'owner' => $ajeno] = $this->crearEscenario('20100000002');
        $this->empresa = $otra;
        $this->llamar('GET', 'facturacion/resumenes/pendientes', [], $ajeno)->assertOk()->assertJsonCount(0, 'data');
        $this->llamar('POST', 'facturacion/resumenes', ['fecha' => today()->toDateString()], $ajeno)->assertUnprocessable();
        $this->assertSame([], $this->resumenes);
    }

    public function test_limite_mensual_del_plan(): void
    {
        $plan = PlanSaas::query()->create(['slug' => 'mini', 'nombre' => 'Mini', 'precio_mensual' => 1, 'precio_anual' => 1, 'max_comprobantes_mes' => 1, 'activo' => true]);
        SuscripcionSaas::query()->create([
            'cuenta_id' => $this->empresa->cuenta_id, 'plan_id' => $plan->id, 'ciclo' => 'mensual', 'monto' => 1,
            'inicio' => today(), 'fin' => today()->addMonth(), 'estado' => SuscripcionSaas::VIGENTE,
        ]);
        $this->vender()->assertCreated();
        $this->vender()->assertUnprocessable()->assertJsonPath('code', 'limite_plan');
        $this->assertSame(8.0, $this->hay($this->producto));
    }

    public function test_vista_previa_no_guarda(): void
    {
        $this->llamar('POST', 'ventas/calcular', [
            'serie_id' => $this->boleta->id, 'almacen_id' => $this->almacen, 'forma_pago' => 'contado',
            'items' => [['producto_id' => $this->producto->id, 'cantidad' => 3, 'precio_unitario' => 11.80]],
        ])->assertOk()->assertJsonPath('data.total', '35.40')->assertJsonPath('data.lineas', ['35.40']);
        $this->assertSame(0, Comprobante::withoutGlobalScopes()->count());
        Http::assertNothingSent();
    }

    public function test_no_usa_datos_de_otra_empresa(): void
    {
        $id = $this->vender()->json('data.id');
        ['empresa' => $otra, 'owner' => $ajeno] = $this->crearEscenario('20100000002');
        $this->empresa = $otra;
        $this->llamar('GET', "ventas/comprobantes/{$id}", [], $ajeno)->assertNotFound();
        $this->llamar('GET', "ventas/comprobantes/{$id}/pdf", [], $ajeno)->assertNotFound();
        $this->vender([], $ajeno)->assertJsonValidationErrors(['serie_id', 'almacen_id', 'tercero_id', 'items.0.producto_id']);
    }

    public function test_retoma_los_que_quedaron_a_medias(): void
    {
        $id = $this->vender()->json('data.id');
        Queue::fake();
        $this->artisan('ventas:pendientes')->assertSuccessful();
        Queue::assertNothingPushed();
        $this->travel(11)->minutes();
        $this->artisan('ventas:pendientes')->assertSuccessful();
        Queue::assertPushed(EmitirComprobante::class, fn ($j) => $j->comprobanteId === $id && $j->empresaId === $this->empresa->id);
    }

    public function test_no_elimina_lo_que_ya_se_vendio(): void
    {
        $this->vender()->assertCreated();
        foreach (["terceros/{$this->cliente->id}", "productos/{$this->producto->id}", "series/{$this->factura->id}", "almacenes/{$this->almacen}"] as $ruta) {
            $this->llamar('DELETE', $ruta)->assertUnprocessable();
        }
    }
}
