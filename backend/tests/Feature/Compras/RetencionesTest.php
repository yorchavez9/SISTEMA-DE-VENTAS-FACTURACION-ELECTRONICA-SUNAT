<?php

namespace Tests\Feature\Compras;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Almacen;
use App\Models\Caja;
use App\Models\CajaMovimiento;
use App\Models\Empresa;
use App\Models\EmpresaIntegracion;
use App\Models\Producto;
use App\Models\Retencion;
use App\Models\Reversion;
use App\Models\Serie;
use App\Models\TasaTributaria;
use App\Models\Tercero;
use App\Models\User;
use App\Modules\Cuentas\Jobs\ProcesarReversion;
use App\Modules\Cuentas\Services\EmisorRetencion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class RetencionesTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://api.facturacion.test/api/v1';

    private Empresa $empresa;

    private User $owner;

    private Almacen $almacen;

    private Tercero $proveedor;

    private Producto $producto;

    /** @var list<array<string, mixed>> */
    private array $recibidos = [];

    /** @var list<array{string, ?string}> */
    private array $archivos = [];

    /** @var array<int, array<string, mixed>> */
    private array $enApi = [];

    private ?string $falla = null;

    private int $numero = 0;

    /** @var array<int, array<string, mixed>> reversiones en la API, como las comunicaciones de baja */
    private array $reversiones = [];

    private string $estadoReversion = 'enviado';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.sunat_api.allowed_hosts' => [], 'services.sunat_api.allow_private_hosts' => true]);
        ['empresa' => $this->empresa, 'owner' => $this->owner] = $this->crearEscenario();
        $this->en(function (): void {
            $this->almacen = Almacen::query()->where('es_principal', true)->firstOrFail();
            $this->proveedor = Tercero::create(['tipo_doc' => '6', 'num_doc' => '20100070970', 'razon_social' => 'PROVEEDOR SAC', 'es_proveedor' => true, 'activo' => true]);
            $this->producto = Producto::create(['tipo' => 'bien', 'sku' => 'P1', 'nombre' => 'Producto P1', 'unidad' => 'NIU', 'precio_venta' => 20, 'tip_afe_igv' => '10']);
            EmpresaIntegracion::query()->firstOrFail()->update(['api_base_url' => self::URL, 'api_key' => 'K', 'api_secret' => 'S', 'estado' => 'verificada']);
        });
        TasaTributaria::create(['tipo' => 'retencion', 'codigo' => '01', 'descripcion' => 'Tasa 3%', 'porcentaje' => 3, 'umbral' => 700, 'activo' => true]);
        $this->empresa->update(['es_agente_retencion' => true]);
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

    /** Factura al crédito por $total, con IGV. */
    private function comprar(float $total, string $correlativo, array $extra = []): int
    {
        return $this->llamar('POST', 'compras', [
            'almacen_id' => $this->almacen->id, 'tercero_id' => $this->proveedor->id, 'tipo_comprobante' => '01', 'serie' => 'F001', 'correlativo' => $correlativo,
            'fecha_emision' => today()->toDateString(), 'forma_pago' => 'credito', 'fecha_vencimiento' => today()->addDays(30)->toDateString(),
            'credito_fiscal' => true, 'tasa_igv' => 18, 'precios_con_igv' => true, 'total_documento' => $total,
            'items' => [['producto_id' => $this->producto->id, 'cantidad' => 1, 'precio' => $total, 'gravado' => true]], ...$extra,
        ])->assertCreated()->json('data.id');
    }

    private function pagar(int $id, float $monto, array $extra = [])
    {
        return $this->llamar('POST', "cuentas/pagar/{$id}/pagos", ['metodo' => 'transferencia', 'monto' => $monto, ...$extra]);
    }

    private function crearSerie(): void
    {
        $this->en(fn () => Serie::create([
            'sucursal_id' => $this->almacen->sucursal_id, 'tipo_comprobante' => '20', 'serie' => 'R001', 'correlativo_actual' => 0, 'activo' => true, 'api_serie_id' => 9,
        ]));
    }

    private function abrirCaja(): void
    {
        $caja = $this->en(fn () => Caja::query()->firstOrFail());
        $this->llamar('POST', 'caja/turnos', ['caja_id' => $caja->id, 'monto_apertura' => 0])->assertCreated();
    }

    private function simularApi(): void
    {
        Http::preventStrayRequests();
        Http::fake(function (Request $r) {
            $ruta = Str::after(parse_url($r->url(), PHP_URL_PATH), '/api/v1');
            if ($r->method() === 'POST' && $ruta === '/retenciones') {
                $this->recibidos[] = $r->data();
                if ($this->falla === 'rechaza') {
                    $this->falla = null;

                    return Http::response(['estado' => 'error', 'mensaje' => 'Datos inválidos', 'errores' => ['proveedor' => ['RUC inválido']]], 422);
                }
                $id = 50 + count($this->enApi);
                $this->enApi[$id] = ['id' => $id, 'serie' => $r->data()['serie'], 'correlativo' => ++$this->numero, 'creado_en' => now()->toIso8601String(),
                    'sunat_status' => 'enviado', 'sunat_code' => null];
                if ($this->falla === 'pierde') {
                    $this->falla = null;
                    throw new ConnectionException('timeout');
                }

                return Http::response(['estado' => 'exito', 'datos' => $this->enApi[$id]], 201);
            }
            if ($r->method() === 'GET' && $ruta === '/retenciones') {
                return Http::response(['estado' => 'exito', 'datos' => ['datos' => array_values($this->enApi)]]);
            }
            if ($r->method() === 'GET' && preg_match('#^/retenciones/(\d+)/(pdf|xml|cdr)$#', $ruta, $m)) {
                $this->archivos[] = [$m[2], $r->data()['format'] ?? null];

                return Http::response("contenido-{$m[2]}", 200, ['Content-Type' => $m[2] === 'pdf' ? 'application/pdf' : 'application/octet-stream']);
            }
            if ($r->method() === 'GET' && preg_match('#^/retenciones/(\d+)$#', $ruta, $m)) {
                $this->enApi[$m[1]] = [...$this->enApi[$m[1]], 'sunat_status' => 'aceptado', 'sunat_code' => '0'];

                return Http::response(['estado' => 'exito', 'datos' => $this->enApi[$m[1]]]);
            }

            if ($r->method() === 'POST' && $ruta === '/reversiones') {
                $id = 300 + count($this->reversiones);
                $this->reversiones[$id] = ['id' => $id, 'detalles' => $r['detalles'], 'recibido' => $r->data()];
                if ($this->falla === 'pierde') {
                    $this->falla = null;
                    throw new ConnectionException('timeout');
                }

                return Http::response(['estado' => 'exito', 'datos' => ['id_anulacion' => $id, 'identifier' => "RR-{$id}", 'estado_sunat' => 'enviado']], 201);
            }
            if ($r->method() === 'GET' && $ruta === '/anulaciones') {
                return Http::response(['estado' => 'exito', 'datos' => array_values(array_reverse($this->reversiones))]);
            }
            if ($r->method() === 'GET' && preg_match('#^/anulaciones/(\d+)/estado$#', $ruta)) {
                return Http::response(['estado' => 'exito', 'datos' => ['estado_sunat' => $this->estadoReversion, 'codigo_sunat' => '0', 'descripcion_sunat' => 'Reversión procesada']]);
            }

            return Http::response(['estado' => 'error', 'mensaje' => "No simulado: {$r->method()} {$ruta}"], 500);
        });
    }

    public function test_pago_con_retencion_emite_el_comprobante_20(): void
    {
        $id = $this->comprar(1180, '10');
        $this->abrirCaja();
        $this->llamar('GET', "compras/{$id}")->assertJsonPath('data.retencion', '3.0000');

        // Sin serie R sincronizada no se paga: la retención no tendría comprobante.
        $this->pagar($id, 500)->assertJsonValidationErrors(['metodo' => 'serie de comprobante de retención']);
        $this->crearSerie();

        // Pago parcial: cancela 500, se entregan 485 y se retienen 15.
        $this->pagar($id, 500)->assertCreated()->assertJsonPath('data.monto', '485.00');
        $this->assertEquals([
            'serie' => 'R001', 'fecha_emision' => today()->toDateString(), 'regimen' => '01', 'tasa' => 3,
            'proveedor' => ['tipo_doc' => '6', 'num_doc' => '20100070970', 'razon_social' => 'PROVEEDOR SAC'],
            'documentos' => [[
                'tipo_doc' => '01', 'num_doc' => 'F001-10', 'fecha_emision' => today()->toDateString(), 'moneda' => 'PEN', 'imp_total' => 1180,
                'fecha_retencion' => today()->toDateString(), 'imp_retenido' => 15, 'imp_pagar' => 485,
                'pagos' => [['moneda' => 'PEN', 'importe' => 500, 'fecha' => today()->toDateString()]],
            ]],
        ], $this->recibidos[0]);

        $r = $this->en(fn () => Retencion::query()->firstOrFail());
        $this->assertSame(['R001', 1, Retencion::ENVIADO, '15.00'], [$r->serie, $r->correlativo, $r->sunat_estado, $r->monto]);
        $this->en(fn () => app(EmisorRetencion::class)->procesar($r->load('compra')));
        $this->assertSame(Retencion::ACEPTADO, $r->refresh()->sunat_estado);
        $this->assertSame(1, $this->en(fn () => Serie::query()->where('serie', 'R001')->value('correlativo_actual')));

        // Saldo: 1180 − 485 − 15. Pagar más de lo que se debe no se permite.
        $this->llamar('GET', "compras/{$id}")->assertJsonPath('data.saldo', '680.00')->assertJsonCount(1, 'data.retenciones');
        $this->llamar('GET', 'cuentas/pagar')->assertJsonPath('data.0.saldo', '680.00');
        $this->pagar($id, 680.01)->assertJsonValidationErrors('monto');
        $this->pagar($id, 680)->assertCreated()->assertJsonPath('data.monto', '659.60');
        $this->llamar('GET', "compras/{$id}")->assertJsonPath('data.saldo', '0.00');
        $this->llamar('GET', 'cuentas/pagar/resumen')->assertJsonPath('data.total', '0.00');

        // Con retención emitida la compra no se anula: haría falta revertirla.
        $this->llamar('POST', "compras/{$id}/anular", ['motivo' => 'Error'])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'R001-1'));

        // Listado de Facturación SUNAT > Retenciones, con filtros y búsqueda por proveedor.
        $this->llamar('GET', 'cuentas/pagar/retenciones')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.numero', 'R001-2')->assertJsonPath('data.1.compra.proveedor_nombre', 'PROVEEDOR SAC');
        $this->llamar('GET', 'cuentas/pagar/retenciones?estado=aceptado')->assertJsonCount(1, 'data')->assertJsonPath('data.0.numero', 'R001-1');
        $this->llamar('GET', 'cuentas/pagar/retenciones?search=20100070970')->assertJsonCount(2, 'data');
        $this->llamar('GET', 'cuentas/pagar/retenciones?search=otro')->assertJsonCount(0, 'data');
        $this->llamar('GET', 'cuentas/pagar/retenciones?hasta='.today()->subDay()->toDateString())->assertJsonCount(0, 'data');
    }

    public function test_pdf_en_el_tamano_pedido_xml_y_cdr_de_la_retencion(): void
    {
        $id = $this->comprar(1180, '11');
        $this->abrirCaja();
        $this->crearSerie();
        $this->pagar($id, 500)->assertCreated();
        $r = $this->en(fn () => Retencion::query()->firstOrFail());

        $this->get("/api/cuentas/pagar/retenciones/{$r->id}/pdf?formato=ticket-80", $this->headersEmpresa($this->empresa))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Content-Disposition', 'inline; filename="R001-1.pdf"');
        $this->get("/api/cuentas/pagar/retenciones/{$r->id}/pdf", $this->headersEmpresa($this->empresa))->assertOk();
        $this->get("/api/cuentas/pagar/retenciones/{$r->id}/xml", $this->headersEmpresa($this->empresa))
            ->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="R001-1.xml"');
        $this->get("/api/cuentas/pagar/retenciones/{$r->id}/cdr", $this->headersEmpresa($this->empresa))
            ->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="R001-1.zip"');
        $this->assertSame([['pdf', 'ticket-80'], ['pdf', 'a4'], ['xml', null], ['cdr', null]], $this->archivos);

        // Solo los tamaños que documenta la colección.
        $this->llamar('GET', "cuentas/pagar/retenciones/{$r->id}/pdf?formato=carta")->assertJsonValidationErrors('formato');
    }

    public function test_reversion_de_retencion(): void
    {
        $id = $this->comprar(1180, '10');
        $this->abrirCaja();
        $this->crearSerie();
        $this->pagar($id, 500)->assertCreated();
        $r = $this->en(fn () => Retencion::query()->firstOrFail());
        $revertir = fn (int $rid, array $datos = ['motivo' => 'Error en datos del proveedor']) => $this->llamar('POST', "cuentas/pagar/retenciones/{$rid}/revertir", $datos);
        $revertir($r->id)->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'aceptado'));
        $this->en(fn () => app(EmisorRetencion::class)->procesar($r->load('compra')));
        $revertir($r->id, [])->assertJsonValidationErrors('motivo');

        $revertir($r->id)->assertCreated()->assertJsonPath('data.estado', 'enviado')->assertJsonPath('data.identificador', 'RR-300');
        $this->assertSame([
            'fecha_generacion' => today()->toDateString(), 'fecha_comunicacion' => today()->toDateString(),
            'detalles' => [['tipo_documento' => '20', 'serie' => 'R001', 'correlativo' => '1', 'motivo' => 'Error en datos del proveedor']],
        ], $this->reversiones[300]['recibido']);
        $revertir($r->id)->assertStatus(422);
        $this->llamar('GET', "compras/{$id}")->assertJsonPath('data.saldo', '680.00', 'nada cambia hasta que SUNAT acepte');

        // Aceptada: lo retenido vuelve a deberse al proveedor.
        $this->estadoReversion = 'aceptado';
        $rev = $this->en(fn () => Reversion::query()->firstOrFail());
        ProcesarReversion::dispatchSync($this->empresa->id, $rev->id);
        $this->assertSame(Retencion::ANULADO, $r->refresh()->sunat_estado);
        $this->llamar('GET', "compras/{$id}")->assertJsonPath('data.saldo', '695.00');
        $this->llamar('GET', 'cuentas/pagar/retenciones')->assertJsonPath('data.0.sunat_estado', 'anulado')->assertJsonPath('data.0.reversion.estado', 'aceptado');
        $revertir($r->id)->assertStatus(422);

        // Respuesta perdida: se busca en la lista de comunicaciones de la API por serie y número.
        $this->pagar($id, 100)->assertCreated();
        $r2 = $this->en(fn () => Retencion::query()->latest('id')->firstOrFail());
        $this->en(fn () => app(EmisorRetencion::class)->procesar($r2->load('compra')));
        $this->falla = 'pierde';
        $this->estadoReversion = 'enviado';
        $revertir($r2->id)->assertCreated()->assertJsonPath('data.estado', 'sin_respuesta');
        $rev2 = $this->en(fn () => Reversion::query()->latest('id')->firstOrFail());
        ProcesarReversion::dispatchSync($this->empresa->id, $rev2->id);
        $this->assertSame([301, 'enviado'], [$rev2->refresh()->api_id, $rev2->estado]);
        $this->assertCount(2, $this->reversiones, 'no se repite el envío');

        $this->llamar('POST', "cuentas/pagar/retenciones/{$r2->id}/revertir", ['motivo' => 'Otro'], $this->crearUsuarioConRol($this->empresa, 'Vendedor'))->assertForbidden();
    }

    public function test_cuando_no_se_retiene(): void
    {
        $this->crearSerie();
        $this->abrirCaja();
        $pagado = fn (int $id) => (string) $this->en(fn () => CajaMovimiento::query()->where('compra_id', $id)->latest('id')->value('monto'));

        // Hasta S/ 700 no se retiene.
        $id = $this->comprar(700, '1');
        $this->llamar('GET', "compras/{$id}")->assertJsonPath('data.retencion', null);
        $this->pagar($id, 700)->assertCreated()->assertJsonPath('data.monto', '700.00');

        // Operación con detracción indicada por el usuario: queda en el registro de actividad.
        $id = $this->comprar(1000, '2');
        $this->pagar($id, 1000, ['sin_retencion' => 'otra'])->assertJsonValidationErrors('sin_retencion');
        $this->pagar($id, 1000, ['sin_retencion' => 'detraccion'])->assertCreated();
        $this->assertSame('1000.00', $pagado($id));

        // Proveedor buen contribuyente (o agente de retención), boletas y empresa que no es agente.
        $this->en(fn () => $this->proveedor->update(['es_buen_contribuyente' => true]));
        $this->pagar($this->comprar(1000, '3'), 1000)->assertCreated()->assertJsonPath('data.monto', '1000.00');
        $this->en(fn () => $this->proveedor->update(['es_buen_contribuyente' => false]));
        $this->empresa->update(['es_agente_retencion' => false]);
        $this->pagar($this->comprar(1000, '4'), 1000)->assertCreated()->assertJsonPath('data.monto', '1000.00');

        $this->assertSame([], $this->recibidos);
        $this->assertSame(0, $this->en(fn () => Retencion::query()->count()));
    }

    public function test_compra_al_contado_retiene_al_registrarse(): void
    {
        $this->crearSerie();
        $this->abrirCaja();
        $id = $this->comprar(1180, '7', ['forma_pago' => 'contado', 'fecha_vencimiento' => null, 'pago' => ['metodo' => 'transferencia']]);
        $this->llamar('GET', "compras/{$id}")->assertJsonPath('data.saldo', '0.00')->assertJsonPath('data.pagos.0.monto', '1144.60')
            ->assertJsonPath('data.retenciones.0.monto', '35.40');
        $this->assertCount(1, $this->recibidos);
    }

    public function test_respuesta_perdida_y_rechazo(): void
    {
        $this->crearSerie();
        $this->abrirCaja();
        $emisor = fn () => $this->en(fn () => app(EmisorRetencion::class)->procesar(Retencion::query()->with('compra')->latest('id')->firstOrFail()));

        // Se pierde la respuesta: al reintentar se adopta la que ya está en la API, sin crearla dos veces.
        $this->falla = 'pierde';
        $this->pagar($this->comprar(1180, '20'), 1180)->assertCreated();
        $r = $this->en(fn () => Retencion::query()->firstOrFail());
        $this->assertSame([Retencion::POR_ENVIAR, null], [$r->sunat_estado, $r->api_id]);
        $emisor();
        $this->assertCount(1, $this->recibidos);
        $this->assertSame([50, 1], [$r->refresh()->api_id, $r->correlativo]);

        // La API rechaza los datos: queda para corregir y se puede reintentar.
        $this->falla = 'rechaza';
        $this->pagar($this->comprar(1180, '21'), 1180)->assertCreated();
        $r = $this->en(fn () => Retencion::query()->latest('id')->firstOrFail());
        $this->assertSame(Retencion::ERROR, $r->sunat_estado);
        $this->assertNull($r->enviado_at);
        $this->assertStringContainsString('RUC inválido', $r->envio_error);
        $this->llamar('POST', "cuentas/pagar/retenciones/{$r->id}/reintentar")->assertOk();
        $this->assertSame([Retencion::ENVIADO, 2], [$r->refresh()->sunat_estado, $r->correlativo]);
        $this->llamar('POST', "cuentas/pagar/retenciones/{$r->id}/reintentar")->assertStatus(422);

        // Una retención que nunca llegó a la API no impide anular la compra; queda anulada con ella.
        $this->falla = 'rechaza';
        $id = $this->comprar(1180, '22');
        $this->pagar($id, 1180)->assertCreated();
        $this->llamar('POST', "compras/{$id}/anular", ['motivo' => 'Error de registro'])->assertOk();
        $this->assertSame(Retencion::ANULADO, $this->en(fn () => Retencion::query()->latest('id')->value('sunat_estado')));
    }

    public function test_un_comprobante_de_retencion_para_varias_facturas(): void
    {
        $this->crearSerie();
        $this->abrirCaja();
        $a = $this->comprar(1180, '20');
        $b = $this->comprar(944, '21');
        $c = $this->comprar(500, '22'); // no supera S/ 700: no se le retiene
        $otro = $this->en(fn () => Tercero::create(['tipo_doc' => '6', 'num_doc' => '20100070971', 'razon_social' => 'OTRO SAC', 'es_proveedor' => true, 'activo' => true]));
        $deOtro = $this->comprar(800, '1', ['tercero_id' => $otro->id]);
        $lote = fn (array $compras) => $this->llamar('POST', 'cuentas/pagar/pagos', ['metodo' => 'transferencia', 'compras' => $compras]);

        $lote([['id' => $a, 'importe' => 1180], ['id' => $deOtro, 'importe' => 800]])->assertJsonValidationErrors(['compras.1.id' => 'mismo proveedor']);
        $lote([['id' => $a, 'importe' => 1180.01]])->assertJsonValidationErrors('compras.0.importe');
        $this->llamar('GET', "cuentas/pagar?tercero_id={$this->proveedor->id}")->assertJsonCount(3, 'data');

        // Se entrega lo cancelado menos el 3 % en las dos que superan el umbral; la de S/ 500 se paga completa.
        $lote([['id' => $a, 'importe' => 1180], ['id' => $b, 'importe' => 944], ['id' => $c, 'importe' => 500]])->assertCreated()
            ->assertJsonPath('data.0.monto', '1144.60')->assertJsonPath('data.1.monto', '915.68')->assertJsonPath('data.2.monto', '500.00');

        $this->assertCount(1, $this->recibidos, 'un solo comprobante de retención');
        $documentos = $this->recibidos[0]['documentos'];
        $this->assertSame(['F001-20', 'F001-21'], array_column($documentos, 'num_doc'));
        $this->assertEquals([35.4, 28.32], array_column($documentos, 'imp_retenido'));
        $this->assertEquals([1144.6, 915.68], array_column($documentos, 'imp_pagar'));
        $this->assertEquals([[['moneda' => 'PEN', 'importe' => 944, 'fecha' => today()->toDateString()]]], [$documentos[1]['pagos']]);

        $r = $this->en(fn () => Retencion::query()->firstOrFail());
        $this->assertSame(['2124.00', '63.72', $a], [$r->importe, $r->monto, $r->compra_id]);
        foreach ([$a, $b, $c] as $id) {
            $this->llamar('GET', "compras/{$id}")->assertJsonPath('data.saldo', '0.00');
        }
        $this->llamar('GET', "compras/{$b}")->assertJsonPath('data.retenciones.0.numero', 'R001-1');
        $this->llamar('GET', 'cuentas/pagar/retenciones?search=F001-21')->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.documentos.1.numero', 'F001-21')->assertJsonPath('data.0.documentos.1.monto', '28.32');
        $this->llamar('POST', "compras/{$b}/anular", ['motivo' => 'Error'])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'R001-1'));

        // Revertida la retención, las dos facturas vuelven a deber lo retenido.
        $this->en(fn () => $r->update(['sunat_estado' => Retencion::ANULADO]));
        $this->llamar('GET', "compras/{$a}")->assertJsonPath('data.saldo', '35.40');
        $this->llamar('GET', "compras/{$b}")->assertJsonPath('data.saldo', '28.32');
    }
}
