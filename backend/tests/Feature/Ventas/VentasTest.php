<?php

namespace Tests\Feature\Ventas;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Almacen;
use App\Models\Baja;
use App\Models\Caja;
use App\Models\CajaMovimiento;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\EmpresaIntegracion;
use App\Models\Percepcion;
use App\Models\PlanSaas;
use App\Models\Producto;
use App\Models\Serie;
use App\Models\Stock;
use App\Models\SuscripcionSaas;
use App\Models\TasaTributaria;
use App\Models\Tercero;
use App\Models\User;
use App\Modules\Cuentas\Jobs\ProcesarPercepcion;
use App\Modules\Cuentas\Services\Cobranzas;
use App\Modules\Cuentas\Services\EmisorPercepcion;
use App\Modules\Ventas\Jobs\EmitirComprobante;
use App\Modules\Ventas\Jobs\ProcesarBaja;
use App\Modules\Ventas\Mail\ComprobanteMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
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

    /** @var array{cotizaciones: array<int, array<string, mixed>>, notas-venta: array<int, array<string, mixed>>} documentos internos en la API simulada */
    private array $internos = ['cotizaciones' => [], 'notas-venta' => []];

    /** @var array<int, array<int, array<string, mixed>>> pagos por nota de venta en la API simulada */
    private array $pagosNv = [];

    /** @var list<string> formatos pedidos al PDF interno */
    private array $pdfInternos = [];

    /** La API beta respondió 500 al crear documentos internos. */
    private bool $internosCaidos = false;

    /** @var list<array<string, mixed>> comprobantes de percepción recibidos */
    private array $percepciones = [];

    /** @var array<int, float> lo percibido según la API simulada, por id */
    private array $percibidoApi = [];

    /** @var list<array<string, mixed>> cuerpos recibidos al crear */
    private array $recibidos = [];

    /** @var list<array<string, mixed>> */
    private array $reversiones = [];

    /** Falla del próximo POST: null, 'rechaza' o 'pierde' (crea, pero la respuesta no llega). */
    private ?string $falla = null;

    /** @var list<array<string, mixed>> resúmenes pedidos a la API */
    private array $resumenes = [];

    /** @var array<int, list<array<string, mixed>>> documentos de cada resumen de la API */
    private array $documentos = [];

    private int $maximoPorResumen = 500;

    /** Si SUNAT rechaza lo que se le envía. */
    private bool $sunatRechaza = false;

    /** @var list<array<string, mixed>> bajas pedidas a la API */
    private array $bajas = [];

    private string $estadoBaja = 'aceptado';

    /** @var list<array<string, mixed>> cuerpos recibidos al corregir */
    private array $correcciones = [];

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
            if (preg_match('#^/(cotizaciones|notas-venta)(?:/(\d+))?(/estado|/pdf|/pagos)?(?:/(\d+))?$#', $ruta, $m)) {
                return $this->internoSimulado($r, $m[1], isset($m[2]) && $m[2] !== '' ? (int) $m[2] : null, $m[3] ?? '', isset($m[4]) ? (int) $m[4] : null);
            }
            if ($r->method() === 'POST' && in_array($ruta, ['/facturas', '/boletas', '/notas-credito', '/notas-debito'], true)) {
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
            if ($r->method() === 'POST' && $ruta === '/percepciones') {
                $this->percepciones[] = $r->data();
                $id = 900 + count($this->percepciones);
                // Como la API real: calcula lo percibido sobre el total del documento, no sobre lo cobrado.
                $percibido = $this->percibidoApi[$id] = round($r['documentos'][0]['imp_total'] * $r['tasa'] / 100, 2);

                return Http::response(['estado' => 'exito', 'datos' => ['id' => $id, 'serie' => $r['serie'], 'correlativo' => count($this->percepciones),
                    'imp_percibido' => $percibido, 'sunat_status' => 'enviado', 'sunat_code' => null]], 201);
            }
            if ($r->method() === 'GET' && preg_match('#^/percepciones/(\d+)$#', $ruta, $m)) {
                return Http::response(['estado' => 'exito', 'datos' => ['id' => (int) $m[1], 'serie' => 'P001', 'correlativo' => (int) $m[1] - 900,
                    'imp_percibido' => $this->percibidoApi[(int) $m[1]] ?? null, 'sunat_status' => 'aceptado', 'sunat_code' => '0']]);
            }
            if ($r->method() === 'POST' && $ruta === '/reversiones') {
                $this->reversiones[] = $r->data();

                return Http::response(['estado' => 'exito', 'datos' => ['id_anulacion' => 800, 'identifier' => 'RR-800', 'estado_sunat' => 'aceptado']], 201);
            }
            if ($r->method() === 'GET' && $ruta === '/anulaciones/800/estado') {
                return Http::response(['estado' => 'exito', 'datos' => ['estado_sunat' => 'aceptado', 'codigo_sunat' => '0']]);
            }
            if ($ruta === '/sunat/estado') {
                return Http::response(['estado' => 'exito', 'sunat' => ['disponible' => false, 'circuit' => 'open', 'fallas' => 5, 'entorno' => 'beta']]);
            }
            if ($ruta === '/suscripcion/uso') {
                return Http::response(['estado' => 'exito', 'datos' => ['usage' => ['documents_month' => ['current' => 18, 'limit' => 30, 'unlimited' => false]]]]);
            }
            if ($r->method() === 'POST' && ($ruta === '/anulaciones' || isset($r['anular']))) {
                $this->bajas[] = $r->data();
                if ($this->falla === 'rechaza') {
                    return Http::response(['estado' => 'error', 'mensaje' => 'Fuera de plazo'], 422);
                }
                $ids = isset($r['anular']) ? array_column($r['anular'], 'id') : array_keys(array_filter($this->enApi,
                    fn ($c) => $c['serie'] === $r['detalles'][0]['serie'] && (string) $c['correlativo'] === $r['detalles'][0]['correlativo']));
                $this->documentos[700] = array_map(fn ($id) => ['id' => $id], $ids);
                $this->enApi[$ids[0]]['sunat']['estado'] = 'anulado'; // la API lo marca antes de que SUNAT responda
                if ($this->falla === 'pierde') {
                    $this->falla = null;
                    throw new ConnectionException('timeout');
                }

                return Http::response(['estado' => 'exito', 'datos' => [isset($r['anular']) ? 'id_resumen' : 'id_anulacion' => 700, 'identifier' => 'RA-700', 'estado_sunat' => 'enviado']], 201);
            }
            if (preg_match('#/700/estado$#', $ruta)) {
                return Http::response(['estado' => 'exito', 'datos' => ['estado_sunat' => $this->estadoBaja, 'documentos' => $this->documentos[700], 'codigo_sunat' => '0', 'descripcion_sunat' => 'Baja procesada']]);
            }
            if ($r->method() === 'GET' && in_array($ruta, ['/anulaciones', '/resumenes'], true)) {
                return Http::response(['estado' => 'exito', 'datos' => array_map(fn ($b) => [
                    'id' => 700, 'fecha_referencia' => $b['fecha_resumen'] ?? null, 'detalles' => $b['detalles'] ?? null,
                ], $this->bajas)]);
            }
            if ($ruta === '/resumenes') { // toma todas las boletas pendientes de la fecha
                $this->resumenes[] = $r->data();
                if ($this->falla === 'rechaza') {
                    return Http::response(['estado' => 'error', 'mensaje' => 'Sin certificado'], 422);
                }
                $docs = [];
                foreach ($this->enApi as &$b) {
                    if ($b['sunat']['estado'] === 'pendiente' && $b['fecha'] === $r['fecha_resumen'] && count($docs) < $this->maximoPorResumen) {
                        $b['sunat']['estado'] = 'enviado';
                        $docs[] = ['id' => $b['id'], 'estado_sunat' => 'pendiente'];
                    }
                }
                unset($b);
                if ($this->falla === 'pierde') {
                    $this->falla = null;
                    throw new ConnectionException('timeout');
                }

                $id = 899 + count($this->resumenes);
                $this->documentos[$id] = $docs;

                return Http::response(['estado' => 'exito', 'datos' => ['id_resumen' => $id, 'identifier' => "RC-{$id}", 'estado_sunat' => 'enviado', 'documentos' => $docs]], 201);
            }
            if (preg_match('#/resumenes/(\d+)/estado$#', $ruta, $m)) {
                return Http::response(['estado' => 'exito', 'datos' => [
                    'id_resumen' => (int) $m[1], 'identifier' => "RC-{$m[1]}", 'estado_sunat' => 'aceptado', 'codigo_sunat' => '0', 'descripcion_sunat' => 'Resumen aceptado',
                    'documentos' => array_map(fn ($d) => [...$d, 'estado_sunat' => 'aceptado'], $this->documentos[(int) $m[1]]),
                ]]);
            }
            if ($r->method() === 'POST' && preg_match('#/(\d+)/enviar$#', $ruta, $m)) {
                $this->enApi[(int) $m[1]]['sunat']['estado'] = 'enviado';

                return Http::response(['estado' => 'exito', 'datos' => []]);
            }
            if (preg_match('#/(\d+)/pdf$#', $ruta)) {
                return Http::response('%PDF-1.4', 200, ['Content-Type' => 'application/pdf']);
            }
            if (preg_match('#/(\d+)/xml$#', $ruta)) {
                return Http::response('<Invoice/>', 200, ['Content-Type' => 'application/xml']);
            }
            if (preg_match('#/(\d+)/cdr$#', $ruta)) {
                return Http::response(['estado' => 'error', 'mensaje' => 'Sin CDR.'], 404);
            }
            if (preg_match('#/(\d+)$#', $ruta, $m)) {
                $c = &$this->enApi[(int) $m[1]];
                if ($c === null) {
                    return Http::response(['estado' => 'error', 'mensaje' => 'Recurso no encontrado.'], 404);
                }
                if ($r->method() === 'DELETE') {
                    unset($this->enApi[(int) $m[1]]);

                    return Http::response(['estado' => 'exito']);
                }
                if ($r->method() === 'PUT') {
                    $d = $r->data();
                    $this->correcciones[] = $d;
                    $c['cliente'] = $d['cliente'];
                    $c['totales']['total'] = round(array_sum(array_map(fn ($i) => $i['cantidad'] * $i['precio_unitario'], $d['items'])), 2);
                    $c['sunat'] = ['estado' => 'enviado'];
                    if ($this->falla === 'pierde') {
                        $this->falla = null;
                        throw new ConnectionException('timeout');
                    }

                    return Http::response(['estado' => 'exito', 'datos' => $c]);
                }
                if ($c['sunat']['estado'] === 'enviado' && $this->sunatRechaza) {
                    $c['sunat'] = ['estado' => 'rechazado', 'codigo' => '2017', 'descripcion' => 'RUC del receptor inválido'];
                } elseif ($c['sunat']['estado'] === 'enviado') {
                    $c['sunat'] = ['estado' => 'aceptado', 'codigo' => '0', 'descripcion' => 'Ha sido aceptada', 'notas' => [], 'hash_cpe' => 'HASH='];
                }

                return Http::response(['estado' => 'exito', 'datos' => $c]);
            }
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

            return Http::response(['estado' => 'exito', 'datos' => ['datos' => array_values(array_filter($this->enApi,
                fn ($c) => $c['serie'] === $q['serie'] && ($q['serie'][1] === 'C' || (int) $c['correlativo'] === (int) $q['correlativo']))), 'paginacion' => []]]);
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

        // Por correo: PDF y XML de la API; el CDR que no hay se omite.
        Mail::fake();
        $this->llamar('POST', "ventas/comprobantes/{$r['id']}/correo", ['email' => 'no-es-correo'])->assertJsonValidationErrors('email');
        $this->llamar('POST', "ventas/comprobantes/{$r['id']}/correo", ['email' => 'cliente@correo.pe'])->assertOk();
        Mail::assertSent(ComprobanteMail::class, fn (ComprobanteMail $m) => $m->hasTo('cliente@correo.pe')
            && array_map(fn ($a) => $a->as, $m->attachments()) === ['F001-6.pdf', 'F001-6.xml'] && $m->envelope()->subject === 'F001-6 - '.$this->empresa->razon_social && str_contains($m->render(), 'le envía su comprobante electrónico'));
        // El servidor de correo rechaza la conexión: mensaje claro, no un error 500.
        $this->travel(2)->minutes(); // límite de 3 correos por minuto
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);
        $this->app->forgetInstance('mail.manager');
        Mail::clearResolvedInstances();
        $this->llamar('POST', "ventas/comprobantes/{$r['id']}/correo", ['email' => 'cliente@correo.pe'])
            ->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'no aceptó el envío'));
        config(['mail.default' => 'log']);
        $this->llamar('POST', "ventas/comprobantes/{$r['id']}/correo", ['email' => 'cliente@correo.pe'])->assertUnprocessable();
    }

    public function test_ver_un_enviado_consulta_su_estado_como_mucho_cada_5_segundos(): void
    {
        $id = $this->vender()->assertCreated()->assertJsonPath('data.sunat_estado', 'enviado')->json('data.id');
        $consultas = fn () => count(Http::recorded(fn (Request $r) => $r->method() === 'GET' && str_ends_with(parse_url($r->url(), PHP_URL_PATH), '/'.$this->en(fn () => Comprobante::findOrFail($id))->api_id)));
        $antes = $consultas();

        $this->llamar('GET', "ventas/comprobantes/{$id}")->assertOk()->assertJsonPath('data.sunat_estado', 'aceptado');
        $this->assertSame($antes + 1, $consultas());

        // Ya aceptado: no se vuelve a consultar.
        $this->travel(10)->seconds();
        $this->llamar('GET', "ventas/comprobantes/{$id}")->assertOk();
        $this->assertSame($antes + 1, $consultas());
        $this->assertCount(1, $this->recibidos);
    }

    public function test_ver_un_enviado_no_consulta_dos_veces_seguidas(): void
    {
        $id = $this->vender()->assertCreated()->json('data.id');
        Cache::add("sunat-estado:{$id}", true, 5); // otra pestaña acaba de consultarlo

        $this->llamar('GET', "ventas/comprobantes/{$id}")->assertOk()->assertJsonPath('data.sunat_estado', 'enviado');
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

    public function test_percepcion_en_facturas_de_un_agente(): void
    {
        foreach ([['01', 2], ['03', 0.5]] as [$codigo, $porcentaje]) {
            TasaTributaria::create(['tipo' => 'percepcion', 'codigo' => $codigo, 'descripcion' => "Régimen {$codigo}", 'porcentaje' => $porcentaje, 'activo' => true]);
        }
        $sujeto = $this->producto('PS', ['sujeto_percepcion' => true]);
        $this->stock($sujeto, 10);
        $items = ['items' => [
            ['producto_id' => $sujeto->id, 'cantidad' => 2, 'precio_unitario' => 118],      // 236.00 sujeto
            ['producto_id' => $this->producto->id, 'cantidad' => 1, 'precio_unitario' => 11.80], // no sujeto
        ]];

        // La empresa todavía no es agente: no hay percepción.
        $this->vender($items)->assertCreated()->assertJsonPath('data.percepcion', null);
        $this->empresa->update(['es_agente_percepcion' => true]);

        // Vista previa y venta: 2 % sobre 236.00; el cliente paga 247.80 + 4.72.
        $this->llamar('POST', 'ventas/calcular', ['serie_id' => $this->factura->id, 'almacen_id' => $this->almacen, 'forma_pago' => 'contado', 'tercero_id' => $this->cliente->id, ...$items])
            ->assertOk()->assertJsonPath('data.percepcion.monto', '4.72')->assertJsonPath('data.percepcion.base', '236.00');
        $this->abrirCaja();
        $this->vender([...$items, ...self::pagos(['efectivo' => 247.80])])->assertJsonValidationErrors('pagos');
        $id = $this->vender([...$items, ...self::pagos(['efectivo' => 252.52])])->assertCreated()
            ->assertJsonPath('data.percepcion.cod_regimen', '01')->assertJsonPath('data.total', '247.80')->json('data.id');
        $this->assertEquals(['tipo_operacion' => '2001', 'cod_regimen' => '01', 'porcentaje' => 2, 'base' => 236, 'monto' => 4.72], end($this->recibidos)['percepcion']);
        $this->assertSame('0.00', (string) $this->en(fn () => app(Cobranzas::class)->saldo(Comprobante::findOrFail($id))->toScale(2)));

        // Cliente agente de percepción: 0.5 %. Al crédito no se mezclan productos que no están sujetos.
        $this->en(fn () => $this->cliente->update(['es_agente_percepcion' => true]));
        $this->vender([...$items, ...self::pagos(['efectivo' => 248.98])])->assertCreated()->assertJsonPath('data.percepcion.monto', '1.18');
        $this->vender([...$items, 'forma_pago' => 'credito', 'cuotas' => [['monto' => 248.98, 'fecha_pago' => today()->addDays(30)->toDateString()]]])->assertJsonValidationErrors(['items' => 'en otra factura']);

        // Boletas y notas de venta no la aplican: los productos sujetos solo se venden con factura. Tampoco va junto con detracción.
        $this->vender(['serie_id' => $this->boleta->id, 'tercero_id' => null, 'items' => [$items['items'][0]], ...self::pagos(['efectivo' => 236])])->assertJsonValidationErrors(['items' => 'solo se venden con factura']);
        $this->llamar('POST', 'ventas/notas-venta', ['almacen_id' => $this->almacen, 'forma_pago' => 'contado', 'items' => [$items['items'][0]], ...self::pagos(['efectivo' => 236])])->assertJsonValidationErrors('items');
        $tasa = TasaTributaria::create(['tipo' => 'detraccion', 'codigo' => '998', 'descripcion' => 'Prueba', 'porcentaje' => 12, 'umbral' => 0, 'activo' => true]);
        $this->empresa->update(['cuenta_detracciones' => '00-123-456789']);
        $s = $this->producto('S1', ['tipo' => 'servicio', 'unidad' => 'ZZ', 'detraccion_tasa_id' => $tasa->id, 'sujeto_percepcion' => true]);
        $this->vender(['items' => [['producto_id' => $s->id, 'cantidad' => 1, 'precio_unitario' => 1000]]])->assertJsonValidationErrors(['items' => 'detracción y percepción']);
    }

    public function test_percepcion_revertida_se_devuelve_al_cliente(): void
    {
        TasaTributaria::create(['tipo' => 'percepcion', 'codigo' => '01', 'descripcion' => 'Venta interna', 'porcentaje' => 2, 'activo' => true]);
        $this->empresa->update(['es_agente_percepcion' => true]);
        $sujeto = $this->producto('PS', ['sujeto_percepcion' => true]);
        $this->stock($sujeto, 10);
        $id = $this->vender(['forma_pago' => 'credito', 'items' => [['producto_id' => $sujeto->id, 'cantidad' => 2, 'precio_unitario' => 118]],
            'cuotas' => [['monto' => 236, 'fecha_pago' => today()->addDays(30)->toDateString()]]])->assertCreated()->json('data.id');
        $turno = $this->abrirCaja();
        $this->en(fn () => Serie::create(['sucursal_id' => $this->factura->sucursal_id, 'tipo_comprobante' => '40', 'serie' => 'P001', 'correlativo_actual' => 0, 'activo' => true, 'api_serie_id' => 7]));
        $this->cobrar($id, 236)->assertCreated();
        $p = $this->en(fn () => Percepcion::query()->firstOrFail());
        ProcesarPercepcion::dispatchSync($this->empresa->id, $p->id);
        $devolver = fn (string $metodo = 'yape') => $this->llamar('POST', "cuentas/cobrar/percepciones/{$p->id}/devolver", ['metodo' => $metodo]);
        $devolver()->assertStatus(422);

        $this->llamar('POST', "cuentas/cobrar/percepciones/{$p->id}/revertir", ['motivo' => 'Cliente solicita anulación'])->assertCreated()->assertJsonPath('data.estado', 'aceptado');
        $this->assertSame([['tipo_documento' => '40', 'serie' => 'P001', 'correlativo' => '1', 'motivo' => 'Cliente solicita anulación']], $this->reversiones[0]['detalles']);
        $this->assertSame(Percepcion::ANULADO, $p->refresh()->sunat_estado);
        $this->llamar('GET', 'cuentas/cobrar/percepciones')->assertJsonPath('data.0.por_devolver', '4.72')->assertJsonPath('data.0.reversion.identificador', 'RR-800');

        // Lo percibido sale de la caja de quien lo devuelve, una sola vez.
        $devolver('efectivo')->assertJsonValidationErrors('metodo');
        $devolver()->assertOk();
        $devolver()->assertStatus(422);
        $this->llamar('GET', "caja/turnos/{$turno}")->assertJsonPath('data.resumen.metodos.yape', ['ingresos' => '240.72', 'egresos' => '4.72']);
        $this->llamar('GET', 'cuentas/cobrar/percepciones')->assertJsonPath('data.0.por_devolver', null);
        // Ya sin percepciones vigentes, la factura se puede dar de baja.
        $this->procesar($id);
        $this->llamar('POST', "ventas/comprobantes/{$id}/baja", ['motivo' => 'Error'])->assertCreated();
    }

    public function test_percepcion_al_credito_se_emite_al_cobrar(): void
    {
        TasaTributaria::create(['tipo' => 'percepcion', 'codigo' => '01', 'descripcion' => 'Venta interna', 'porcentaje' => 2, 'activo' => true]);
        $this->empresa->update(['es_agente_percepcion' => true]);
        $sujeto = $this->producto('PS', ['sujeto_percepcion' => true]);
        $this->stock($sujeto, 10);
        $credito = ['forma_pago' => 'credito', 'items' => [['producto_id' => $sujeto->id, 'cantidad' => 2, 'precio_unitario' => 118]],
            'cuotas' => [['monto' => 236, 'fecha_pago' => today()->addDays(30)->toDateString()]]];

        // La factura no lleva la percepción: las cuotas suman el total y la percepción se cobra con cada una.
        $id = $this->vender($credito)->assertCreated()->assertJsonPath('data.percepcion.en_cobro', true)->assertJsonPath('data.percepcion.monto', '4.72')->json('data.id');
        $this->assertArrayNotHasKey('percepcion', end($this->recibidos));
        $this->assertSame('0101', end($this->recibidos)['tipo_operacion']);

        // Sin serie P sincronizada no se cobra: la percepción no tendría comprobante.
        $turno = $this->abrirCaja();
        $this->cobrar($id, 236)->assertJsonValidationErrors(['metodo' => 'P001']);
        $this->en(fn () => Serie::create(['sucursal_id' => $this->factura->sucursal_id, 'tipo_comprobante' => '40', 'serie' => 'P001', 'correlativo_actual' => 0, 'activo' => true, 'api_serie_id' => 7]));

        // Se cobra completa en un solo pago (la API calcula sobre el total): 236 y se perciben 4.72, que entran a caja sin abonar la factura.
        $this->cobrar($id, 100)->assertJsonValidationErrors(['monto' => 'un solo pago de S/ 236.00']);
        $this->cobrar($id, 236)->assertCreated()->assertJsonPath('data.monto', '236.00');
        $this->assertEquals([
            'serie' => 'P001', 'fecha_emision' => today()->toDateString(), 'cod_local' => '0000', 'regimen' => '01', 'tasa' => 2,
            'cliente' => ['tipo_doc' => '6', 'num_doc' => $this->cliente->num_doc, 'razon_social' => $this->cliente->razon_social, ...($this->cliente->direccion ? ['direccion' => $this->cliente->direccion] : [])],
            'documentos' => [[
                'tipo_doc' => '01', 'num_doc' => 'F001-'.$this->en(fn () => Comprobante::findOrFail($id)->correlativo), 'fecha_emision' => today()->toDateString(),
                'imp_total' => 236, 'moneda' => 'PEN', 'fecha_percepcion' => today()->toDateString(), 'cobros' => [['fecha' => today()->toDateString(), 'importe' => 236]],
            ]],
        ], $this->percepciones[0]);
        $this->assertSame([['percepcion', '4.72', null]], $this->en(fn () => CajaMovimiento::query()->where('caja_turno_id', $turno)->where('origen', 'percepcion')
            ->get()->map(fn ($m) => [$m->origen, $m->monto, $m->comprobante_id])->all()));
        $this->llamar('GET', "cuentas/cobrar/{$id}")->assertJsonPath('data.saldo', '0.00')
            ->assertJsonPath('data.percepciones.0.numero', 'P001-1')->assertJsonPath('data.percepciones.0.monto', '4.72');
        // Coincide con lo que calcula la API: sin diferencias que revisar.
        $this->llamar('GET', 'cuentas/cobrar/percepciones?search='.$this->cliente->num_doc)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.comprobante.id', $id)->assertJsonPath('data.0.sunat_estado', 'enviado')->assertJsonPath('data.0.envio_error', null);

        // Con comprobantes de percepción la factura ya no se da de baja. Al crédito con percepción hay una sola cuota.
        $this->llamar('POST', "ventas/comprobantes/{$id}/baja", ['motivo' => 'Error'])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'percepción'));
        $this->vender([...$credito, 'cuotas' => [['monto' => 118, 'fecha_pago' => today()->addDays(15)->toDateString()], ['monto' => 118, 'fecha_pago' => today()->addDays(30)->toDateString()]]])
            ->assertJsonValidationErrors(['cuotas' => 'una sola cuota']);

        // Si la API informa otro monto que el de caja, queda a la vista para revisar.
        $this->en(fn () => Comprobante::findOrFail($id)->percepciones()->update(['monto' => '2.00', 'sunat_estado' => 'enviado']));
        $p = $this->en(fn () => Comprobante::findOrFail($id)->percepciones()->firstOrFail());
        $this->en(fn () => app(EmisorPercepcion::class)->procesar($p));
        $this->assertStringContainsString('S/ 2.00', (string) $p->refresh()->envio_error);
    }

    public function test_factura_de_exportacion(): void
    {
        $exp = $this->producto('EX', ['tip_afe_igv' => '40']);
        $this->stock($exp, 20);
        $extranjero = $this->en(fn () => Tercero::create([
            'tipo_doc' => '0', 'num_doc' => 'US-998877', 'razon_social' => 'FOREIGN CLIENT INC', 'direccion' => '5TH AVENUE 1000, NEW YORK', 'es_cliente' => true, 'activo' => true,
        ]));
        $linea = ['producto_id' => $exp->id, 'cantidad' => 12, 'precio_unitario' => 50];

        // Solo con factura, sin mezclar con productos internos y a un cliente del exterior.
        $this->vender(['serie_id' => $this->boleta->id, 'tercero_id' => null, 'items' => [$linea]])->assertJsonValidationErrors(['items' => 'solo se venden con factura']);
        $this->vender(['tercero_id' => $extranjero->id, 'items' => [$linea, ['producto_id' => $this->producto->id, 'cantidad' => 1, 'precio_unitario' => 11.80]]])
            ->assertJsonValidationErrors(['items' => 'solo lleva productos de exportación']);
        $this->vender(['items' => [$linea]])->assertJsonValidationErrors(['tercero_id' => 'exterior']);

        // Sin IGV, ni detracción ni percepción. Se informa como operación 0200.
        $this->empresa->update(['es_agente_percepcion' => true]);
        $this->vender(['tercero_id' => $extranjero->id, 'items' => [$linea]])->assertCreated()
            ->assertJsonPath('data.exportacion', '600.00')->assertJsonPath('data.igv', '0.00')->assertJsonPath('data.total', '600.00')->assertJsonPath('data.percepcion', null);
        $enviado = end($this->recibidos);
        $this->assertSame(['0200', '40'], [$enviado['tipo_operacion'], $enviado['items'][0]['tip_afe_igv']]);
        $this->assertSame(['tipo_doc' => '0', 'num_doc' => 'US-998877', 'razon_social' => 'FOREIGN CLIENT INC', 'direccion' => '5TH AVENUE 1000, NEW YORK'], $enviado['cliente']);

        // Las facturas internas siguen en 0101; las exportaciones todavía no se cotizan.
        $this->vender()->assertCreated();
        $this->assertSame('0101', end($this->recibidos)['tipo_operacion']);
        $this->llamar('POST', 'cotizaciones', ['tercero_id' => $extranjero->id, 'valida_hasta' => today()->toDateString(), 'items' => [$linea]])
            ->assertJsonValidationErrors(['items' => 'no se cotizan']);
    }

    public function test_vendedor_no_rebaja_ni_ve_costos(): void
    {
        $vendedor = $this->crearUsuarioConRol($this->empresa, 'Vendedor');
        $item = ['producto_id' => $this->producto->id, 'cantidad' => 1, 'precio_unitario' => 11.80];
        $this->vender(['items' => [[...$item, 'precio_unitario' => 11.79]]], $vendedor)->assertJsonValidationErrors('items.0.precio_unitario');
        $this->vender(['items' => [[...$item, 'descuento' => 1]]], $vendedor)->assertJsonValidationErrors('items.0.descuento');
        $this->vender(['items' => [$item]], $vendedor)->assertCreated();

        $fila = $this->llamar('GET', "ventas/productos?almacen_id={$this->almacen}", [], $vendedor)->assertOk()->json('data.0');
        $this->assertEqualsCanonicalizing(['id', 'sku', 'codigo_barras', 'nombre', 'categoria_id', 'imagen_url', 'unidad', 'precio_venta', 'precios', 'stock'], array_keys($fila));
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

    private function rechazada(array $extra = []): int
    {
        $this->sunatRechaza = true;
        $id = $this->vender($extra)->assertCreated()->json('data.id');
        $this->assertSame('rechazado', $this->procesar($id)->sunat_estado);
        $this->sunatRechaza = false;

        return $id;
    }

    private function correccion(array $items, array $extra = []): array
    {
        return ['tercero_id' => $this->cliente->id, 'forma_pago' => 'contado', 'items' => $items, ...$extra];
    }

    public function test_corrige_una_rechazada_y_mueve_solo_la_diferencia_de_stock(): void
    {
        $otro = $this->producto('P2');
        $this->stock($otro, 5);
        $id = $this->rechazada();
        $this->llamar('PUT', "ventas/comprobantes/{$id}", $this->correccion([['producto_id' => $this->producto->id, 'cantidad' => 99, 'precio_unitario' => 11.80]]))
            ->assertJsonValidationErrors('items.0.cantidad');
        $this->assertSame(8.0, $this->hay($this->producto));

        $nuevo = $this->en(fn () => Tercero::create(['tipo_doc' => '6', 'num_doc' => '20131312955', 'razon_social' => 'OTRO SAC', 'es_cliente' => true, 'activo' => true]));
        $this->llamar('PUT', "ventas/comprobantes/{$id}", $this->correccion([
            ['producto_id' => $this->producto->id, 'cantidad' => 1, 'precio_unitario' => 11.80],
            ['producto_id' => $otro->id, 'cantidad' => 3, 'precio_unitario' => 10],
        ], ['tercero_id' => $nuevo->id]))->assertOk()->assertJsonPath('data.numero', 'F001-6')->assertJsonPath('data.total', '41.80')
            ->assertJsonPath('data.sunat_estado', 'enviado')->assertJsonPath('data.cliente_num_doc', '20131312955')->assertJsonCount(2, 'data.items');

        $this->assertSame([9.0, 2.0], [$this->hay($this->producto), $this->hay($otro)]);
        $this->assertCount(1, $this->recibidos);
        $this->assertArrayNotHasKey('correlativo', $this->correcciones[0]);
        $c = $this->procesar($id);
        $this->assertSame(['aceptado', '41.80'], [$c->sunat_estado, $c->api_total]);
        $this->llamar('PUT', "ventas/comprobantes/{$id}", $this->correccion([['producto_id' => $otro->id, 'cantidad' => 1, 'precio_unitario' => 10]]))->assertUnprocessable();
    }

    public function test_correccion_con_respuesta_perdida_no_se_repite(): void
    {
        $id = $this->rechazada();
        $this->falla = 'pierde';
        $this->llamar('PUT', "ventas/comprobantes/{$id}", $this->correccion([['producto_id' => $this->producto->id, 'cantidad' => 3, 'precio_unitario' => 11.80]]))
            ->assertOk()->assertJsonPath('data.sunat_estado', 'por_enviar');
        $this->assertSame('aceptado', $this->procesar($id)->sunat_estado);
        $this->assertCount(1, $this->correcciones);
        $this->assertSame(7.0, $this->hay($this->producto));
    }

    public function test_corrige_una_que_no_llego_a_la_api_y_luego_la_anula(): void
    {
        $this->falla = 'rechaza';
        $id = $this->vender()->json('data.id');
        $this->llamar('PUT', "ventas/comprobantes/{$id}", $this->correccion([['producto_id' => $this->producto->id, 'cantidad' => 5, 'precio_unitario' => 11.80]]))
            ->assertOk()->assertJsonPath('data.sunat_estado', 'error');
        $this->assertSame([6, 6], array_column($this->recibidos, 'correlativo'));
        $this->assertSame(5.0, $this->hay($this->producto));

        $this->llamar('POST', "ventas/comprobantes/{$id}/anular")->assertOk();
        $this->assertSame(10.0, $this->hay($this->producto));
        $this->assertSame('5.000000', Stock::withoutGlobalScopes()->where('producto_id', $this->producto->id)->firstOrFail()->costo_promedio);
    }

    public function test_anula_rechazadas_y_boletas_sin_enviar_pero_no_lo_que_sigue_su_curso(): void
    {
        $factura = $this->rechazada();
        $this->llamar('POST', "ventas/comprobantes/{$factura}/anular")->assertOk()->assertJsonPath('data.sunat_estado', 'anulado');

        $boleta = $this->boletaResumen();
        $this->assertCount(2, $this->enApi);
        $this->llamar('POST', "ventas/comprobantes/{$boleta}/anular")->assertOk();
        $this->assertCount(1, $this->enApi, 'la boleta se elimina de la API y no entrará en un resumen');
        $this->assertSame(10.0, $this->hay($this->producto));

        $aceptada = $this->rechazada();
        $apiId = $this->en(fn () => (int) Comprobante::findOrFail($aceptada)->api_id);
        $this->enApi[$apiId]['sunat']['estado'] = 'aceptado'; // cambió fuera del sistema
        $this->llamar('POST', "ventas/comprobantes/{$aceptada}/anular")->assertUnprocessable();
        $this->assertSame(8.0, $this->hay($this->producto));
    }

    public function test_monitor_resume_lo_no_aceptado_y_reenvia_lo_pendiente(): void
    {
        $rechazada = $this->rechazada();
        $aceptada = $this->vender()->json('data.id');
        $this->procesar($aceptada);
        $deResumen = $this->boletaResumen();
        $this->empresa->update(['envio_diferido' => true]);
        $diferida = $this->vender(['items' => [['producto_id' => $this->producto->id, 'cantidad' => 1, 'precio_unitario' => 11.80]]])->json('data.id');

        $this->llamar('GET', 'facturacion/monitor')->assertOk()->assertJsonPath('data.conteos', ['pendiente' => 2, 'rechazado' => 1])
            ->assertJsonPath('data.por_reenviar', 1)->assertJsonPath('data.mas_antiguo', today()->toDateString())->assertJsonPath('data.cola_detenida', false);
        $this->llamar('GET', 'ventas/comprobantes?sin_aceptar=1')->assertJsonCount(3, 'data');

        $this->llamar('POST', 'facturacion/monitor/reenviar')->assertOk()->assertJsonPath('data.cantidad', 1);
        $this->assertSame(['enviado', 'pendiente', 'rechazado'], array_map($this->estado(...), [$diferida, $deResumen, $rechazada]));
        $this->assertSame('aceptado', $this->procesar($diferida)->sunat_estado);

        $this->llamar('GET', 'facturacion/monitor/api')->assertOk()->assertJsonPath('data.sunat.disponible', false)->assertJsonPath('data.documentos_mes.current', 18);
    }

    public function test_monitor_avisa_si_la_cola_esta_detenida(): void
    {
        config(['queue.default' => 'database']);
        $id = $this->vender()->assertCreated()->json('data.id');
        $this->assertSame('por_enviar', $this->estado($id));
        $this->llamar('GET', 'facturacion/monitor')->assertJsonPath('data.cola_detenida', false);
        $this->travel(6)->minutes();
        $this->llamar('GET', 'facturacion/monitor')->assertJsonPath('data.cola_detenida', true);

        $vendedor = $this->crearUsuarioConRol($this->empresa, 'Vendedor');
        $this->llamar('GET', 'facturacion/monitor', [], $vendedor)->assertForbidden();
        $this->llamar('POST', 'facturacion/monitor/reenviar', [], $vendedor)->assertForbidden();
    }

    public function test_descuento_global_se_envia_repartido_en_las_lineas(): void
    {
        $this->vender(['descuento_global' => ['tipo' => 'porcentaje', 'valor' => 10]])->assertCreated()
            ->assertJsonPath('data.descuentos', '2.00')->assertJsonPath('data.gravadas', '18.00')->assertJsonPath('data.igv', '3.24')->assertJsonPath('data.total', '21.24');
        $this->assertEquals([['cod_tipo' => '00', 'monto' => 2]], $this->recibidos[0]['items'][0]['descuentos']);

        $this->vender(['descuento_global' => ['tipo' => 'monto', 'valor' => 23.60]])->assertJsonValidationErrors('descuento_global.valor');
        $this->vender(['descuento_global' => ['tipo' => 'monto']])->assertJsonValidationErrors('descuento_global.valor');
        $vendedor = $this->crearUsuarioConRol($this->empresa, 'Vendedor');
        $this->vender(['descuento_global' => ['tipo' => 'monto', 'valor' => 1]], $vendedor)->assertJsonValidationErrors('descuento_global.valor');
    }

    private function abrirCaja(float $monto = 0, ?User $user = null): int
    {
        return $this->llamar('POST', 'caja/turnos', ['caja_id' => $this->en(fn () => Caja::query()->value('id')), 'monto_apertura' => $monto], $user)
            ->assertCreated()->json('data.id');
    }

    /** @param array<string, float> $montos */
    private static function pagos(array $montos): array
    {
        return ['pagos' => array_map(fn ($m, $v) => ['metodo' => $m, 'monto' => $v], array_keys($montos), $montos)];
    }

    public function test_cobros_que_no_son_efectivo_van_a_su_cuenta_bancaria(): void
    {
        $cuenta = fn (array $d) => $this->llamar('POST', 'caja/cuentas-bancarias', ['banco' => 'BCP', 'moneda' => 'PEN', 'metodos' => [], 'activo' => true, ...$d]);
        $bcp = $cuenta(['numero' => '191-1234567-0-11', 'cci' => '00219100123456701155', 'metodos' => ['yape', 'tarjeta']])->assertCreated()->json('data.id');
        $cuenta(['numero' => '191-1234567-0-11'])->assertJsonValidationErrors('numero');
        $cuenta(['numero' => '1', 'cci' => '123'])->assertJsonValidationErrors('cci');
        $cuenta(['banco' => 'BBVA', 'numero' => '0011-0100', 'moneda' => 'USD', 'metodos' => ['plin']])->assertJsonValidationErrors('metodos');
        // Tarjeta pasa a la nueva cuenta: cada medio va a una sola.
        $ibk = $cuenta(['banco' => 'Interbank', 'numero' => '200-300', 'metodos' => ['tarjeta']])->assertCreated()->json('data.id');

        $this->abrirCaja();
        $this->vender(self::pagos(['efectivo' => 3.60, 'yape' => 10, 'tarjeta' => 5, 'plin' => 5]))->assertCreated();

        $cuentas = collect($this->llamar('GET', 'caja/cuentas-bancarias')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame([['yape'], '10.00'], [$cuentas[$bcp]['metodos'], $cuentas[$bcp]['saldo']]);
        $this->assertSame([['tarjeta'], '5.00'], [$cuentas[$ibk]['metodos'], $cuentas[$ibk]['saldo']]);
        $this->llamar('GET', "caja/cuentas-bancarias/{$bcp}/movimientos")->assertJsonCount(1, 'data')->assertJsonPath('data.0.metodo', 'yape');
        // Plin no tiene cuenta y el efectivo nunca va a una.
        $this->assertSame(2, $this->en(fn () => CajaMovimiento::query()->whereNull('cuenta_bancaria_id')->count()));

        $this->llamar('DELETE', "caja/cuentas-bancarias/{$bcp}")->assertUnprocessable();
        $this->llamar('PUT', "caja/cuentas-bancarias/{$bcp}", ['banco' => 'BCP', 'numero' => '191-1234567-0-11', 'moneda' => 'PEN', 'metodos' => ['yape'], 'activo' => false])
            ->assertOk()->assertJsonPath('data.metodos', []);
        $vendedor = $this->crearUsuarioConRol($this->empresa, 'Vendedor', 'v@test.pe');
        $this->llamar('POST', 'caja/cuentas-bancarias', ['banco' => 'X', 'numero' => '1', 'moneda' => 'PEN', 'metodos' => [], 'activo' => true], $vendedor)->assertForbidden();
    }

    public function test_turno_de_caja_con_varios_medios_de_pago_y_arqueo(): void
    {
        $turno = $this->abrirCaja(100);
        $this->vender()->assertJsonValidationErrors('pagos'); // con la caja abierta hay que decir cómo se cobró
        $this->vender(self::pagos(['efectivo' => 20]))->assertJsonValidationErrors('pagos');
        $this->vender([...self::pagos(['efectivo' => 23.60]), 'forma_pago' => 'credito', 'cuotas' => [['monto' => 23.60, 'fecha_pago' => today()->addMonth()->toDateString()]]])
            ->assertJsonValidationErrors('pagos');
        $this->assertSame(10.0, $this->hay($this->producto));

        $id = $this->vender(self::pagos(['efectivo' => 13.60, 'yape' => 10]))->assertCreated()->json('data.id');
        $this->llamar('GET', "ventas/comprobantes/{$id}")->assertJsonCount(2, 'data.cobros');
        $this->llamar('GET', 'ventas/opciones')->assertJsonPath('data.turno.id', $turno);

        $mover = fn (string $tipo, float $monto, ?string $clave = null) => $this->llamar('POST', 'caja/movimientos',
            ['tipo' => $tipo, 'metodo' => 'efectivo', 'monto' => $monto, 'concepto' => 'Movilidad'], null, $clave);
        $mover('egreso', 113.61)->assertJsonValidationErrors('monto');
        $mover('egreso', 13.60, 'misma')->assertCreated();
        $mover('egreso', 13.60, 'misma')->assertCreated(); // doble clic: no se repite
        $mover('ingreso', 5)->assertCreated();

        $this->llamar('GET', "caja/turnos/{$turno}")->assertOk()->assertJsonPath('data.resumen.efectivo', '105.00')
            ->assertJsonPath('data.resumen.metodos.yape', ['ingresos' => '10.00', 'egresos' => '0.00']);
        $this->llamar('GET', "caja/turnos/{$turno}/movimientos")->assertJsonCount(4, 'data');

        $cerrar = fn (array $d) => $this->llamar('POST', "caja/turnos/{$turno}/cerrar", $d);
        $cerrar(['monto_declarado' => 104])->assertJsonValidationErrors('observacion');
        $cerrar(['monto_declarado' => 104, 'observacion' => 'Faltó sencillo'])->assertOk()->assertJsonPath('data.diferencia', '-1.00')->assertJsonPath('data.monto_esperado', '105.00');
        $cerrar(['monto_declarado' => 104, 'observacion' => 'x'])->assertUnprocessable();
        $mover('ingreso', 1)->assertUnprocessable();
        $this->assertDatabaseHas('activity_log', ['log_name' => 'caja', 'description' => 'Cierre de Caja 1']);

        $this->vender(self::pagos(['efectivo' => 23.60]))->assertJsonValidationErrors('pagos'); // sin turno no se cobra
        $this->assertSame(8.0, $this->hay($this->producto));
        $this->vender()->assertCreated(); // la venta normal sigue funcionando sin caja
    }

    public function test_un_turno_abierto_por_caja_y_por_usuario(): void
    {
        $cajero = $this->crearUsuarioConRol($this->empresa, 'Cajero');
        $turno = $this->abrirCaja(50);
        $caja = $this->en(fn () => Caja::query()->firstOrFail());
        $this->llamar('POST', 'caja/turnos', ['caja_id' => $caja->id, 'monto_apertura' => 0], $cajero)->assertJsonValidationErrors(['caja_id' => 'otro usuario']);
        $otra = $this->en(fn () => Caja::create(['sucursal_id' => $caja->sucursal_id, 'nombre' => 'Caja 2']));
        $this->llamar('POST', 'caja/turnos', ['caja_id' => $otra->id, 'monto_apertura' => 0])->assertJsonValidationErrors(['caja_id' => 'Ya tiene']);

        $this->llamar('POST', "caja/turnos/{$turno}/cerrar", ['monto_declarado' => 50], $cajero)->assertForbidden();
        $suyo = $this->llamar('POST', 'caja/turnos', ['caja_id' => $otra->id, 'monto_apertura' => 0], $cajero)->assertCreated()->json('data.id');
        $this->llamar('GET', 'caja/actual', [], $cajero)->assertJsonPath('data.turno.id', $suyo)->assertJsonPath('data.cajas.0.ocupada_por', $this->owner->name);
        $this->llamar('POST', "caja/turnos/{$suyo}/cerrar", ['monto_declarado' => 0])->assertOk(); // el administrador sí

        $this->llamar('DELETE', "cajas/{$caja->id}")->assertUnprocessable();
        $this->llamar('PUT', "cajas/{$caja->id}", ['sucursal_id' => $caja->sucursal_id, 'nombre' => 'Caja 1', 'activo' => false])->assertUnprocessable();
        $vendedor = $this->crearUsuarioConRol($this->empresa, 'Vendedor', 'v@test.pe');
        $this->llamar('POST', 'caja/turnos', ['caja_id' => $otra->id, 'monto_apertura' => 0], $vendedor)->assertForbidden();

        ['empresa' => $ajena, 'owner' => $otro] = $this->crearEscenario('20100000002');
        $this->actingAs($otro)->getJson("/api/caja/turnos/{$turno}", $this->headersEmpresa($ajena))->assertNotFound();
        $this->actingAs($otro)->postJson('/api/caja/turnos', ['caja_id' => $otra->id, 'monto_apertura' => 0], $this->headersEmpresa($ajena))->assertJsonValidationErrors('caja_id');
    }

    public function test_corregir_y_anular_ajustan_lo_cobrado(): void
    {
        $turno = $this->abrirCaja();
        $efectivo = fn () => $this->llamar('GET', "caja/turnos/{$turno}")->json('data.resumen.efectivo');
        $this->sunatRechaza = true;
        $id = $this->vender(self::pagos(['efectivo' => 13.60, 'tarjeta' => 10]))->assertCreated()->json('data.id');
        $this->procesar($id);
        $this->assertSame('rechazado', $this->estado($id));

        $corregida = ['tercero_id' => $this->cliente->id, 'forma_pago' => 'contado', 'items' => [['producto_id' => $this->producto->id, 'cantidad' => 1, 'precio_unitario' => 11.80]]];
        $this->llamar('PUT', "ventas/comprobantes/{$id}", $corregida)->assertJsonValidationErrors('pagos');
        $this->llamar('PUT', "ventas/comprobantes/{$id}", [...$corregida, ...self::pagos(['efectivo' => 1.80, 'tarjeta' => 10])])->assertOk();
        $this->assertSame('1.80', $efectivo());
        $this->procesar($id);
        $this->assertSame('rechazado', $this->estado($id));

        // Sin efectivo suficiente no se anula, ni aquí ni en la API.
        $this->llamar('POST', 'caja/movimientos', ['tipo' => 'egreso', 'metodo' => 'efectivo', 'monto' => 1, 'concepto' => 'Taxi'])->assertCreated();
        $this->llamar('POST', "ventas/comprobantes/{$id}/anular")->assertJsonValidationErrors('pagos');
        $this->assertSame('rechazado', $this->estado($id));
        $this->llamar('POST', 'caja/movimientos', ['tipo' => 'ingreso', 'metodo' => 'efectivo', 'monto' => 1, 'concepto' => 'Sencillo'])->assertCreated();
        $this->llamar('POST', "ventas/comprobantes/{$id}/anular")->assertOk();
        $this->assertSame('0.00', $efectivo());
        $this->assertSame(10.0, $this->hay($this->producto));
        $this->llamar('GET', "caja/turnos/{$turno}")->assertJsonPath('data.resumen.metodos.tarjeta', ['ingresos' => '10.00', 'egresos' => '10.00']);
    }

    private function aceptada(array $extra = []): int
    {
        $id = $this->vender($extra)->assertCreated()->json('data.id');
        $this->assertSame('aceptado', $this->procesar($id)->sunat_estado);

        return $id;
    }

    private function darDeBaja(int $id, ?User $user = null)
    {
        return $this->llamar('POST', "ventas/comprobantes/{$id}/baja", ['motivo' => 'Error en el cliente'], $user);
    }

    public function test_baja_de_factura_devuelve_stock_al_aceptarla_sunat_y_el_dinero_despues(): void
    {
        $turno = $this->abrirCaja();
        $id = $this->aceptada(self::pagos(['efectivo' => 20, 'yape' => 3.60]));
        $this->darDeBaja($id, $this->crearUsuarioConRol($this->empresa, 'Vendedor'))->assertForbidden();
        $this->llamar('POST', "ventas/comprobantes/{$id}/baja")->assertJsonValidationErrors('motivo');

        $baja = $this->darDeBaja($id)->assertCreated()->assertJsonPath('data.via', 'RA')->assertJsonPath('data.estado', 'enviado')->json('data.id');
        $this->assertSame([
            'fecha_generacion' => today()->toDateString(), 'fecha_comunicacion' => today()->toDateString(),
            'detalles' => [['tipo_documento' => '01', 'serie' => 'F001', 'correlativo' => '6', 'motivo' => 'Error en el cliente']],
        ], $this->bajas[0]);
        $this->assertSame([8.0, 'aceptado'], [$this->hay($this->producto), $this->estado($id)], 'nada cambia hasta que SUNAT acepte');
        $this->darDeBaja($id)->assertUnprocessable();
        $this->llamar('POST', "ventas/comprobantes/{$id}/devolver")->assertUnprocessable();
        $this->estadoBaja = 'enviado';
        $this->llamar('POST', "facturacion/bajas/{$baja}/consultar")->assertJsonPath('data.estado', 'enviado');
        $this->assertSame([8.0, 'aceptado'], [$this->hay($this->producto), $this->estado($id)], 'la API ya lo marca anulado, pero SUNAT no respondió');
        $this->estadoBaja = 'aceptado';

        $this->llamar('POST', "facturacion/bajas/{$baja}/consultar")->assertOk()->assertJsonPath('data.estado', 'aceptado');
        ProcesarBaja::dispatchSync($this->empresa->id, $baja);
        $this->assertSame([10.0, 'anulado'], [$this->hay($this->producto), $this->estado($id)]);
        $this->assertCount(1, $this->bajas);
        $this->llamar('GET', 'facturacion/bajas')->assertJsonPath('data.0.comprobante.numero', 'F001-6');

        $this->llamar('GET', "caja/turnos/{$turno}")->assertJsonPath('data.resumen.efectivo', '20.00');
        $this->llamar('POST', "ventas/comprobantes/{$id}/devolver")->assertOk()->assertJsonCount(4, 'data.cobros');
        $this->llamar('POST', "ventas/comprobantes/{$id}/devolver")->assertUnprocessable();
        $this->llamar('GET', "caja/turnos/{$turno}")->assertJsonPath('data.resumen.efectivo', '0.00');
    }

    public function test_baja_de_notas_de_factura(): void
    {
        $this->abrirCaja();
        $id = $this->aceptada(self::pagos(['yape' => 23.60]));
        $this->seriesDeNotas();
        $this->en(fn () => Serie::create(['sucursal_id' => $this->factura->sucursal_id, 'tipo_comprobante' => '08', 'serie' => 'FD01', 'correlativo_actual' => 0, 'activo' => true, 'api_serie_id' => 1]));

        // Nota de débito ya cobrada: al aceptarse la baja sale de Cuentas por cobrar y el dinero se devuelve.
        $nd = $this->llamar('POST', "ventas/comprobantes/{$id}/nota-debito", ['cod_motivo' => '01', 'des_motivo' => 'Intereses por mora',
            'descripcion' => 'Interés', 'monto' => 11.80, 'fecha_vencimiento' => today()->toDateString()])->assertCreated()->json('data.id');
        $this->procesar($nd);
        $this->cobrar($nd, 11.80)->assertCreated();
        $baja = $this->darDeBaja($nd)->assertCreated()->assertJsonPath('data.via', 'RA')->json('data.id');
        $this->assertSame([['tipo_documento' => '08', 'serie' => 'FD01', 'correlativo' => '1', 'motivo' => 'Error en el cliente']], end($this->bajas)['detalles']);
        $this->estadoBaja = 'aceptado';
        $this->llamar('POST', "facturacion/bajas/{$baja}/consultar")->assertJsonPath('data.estado', 'aceptado');
        $this->assertSame('anulado', $this->estado($nd));
        $this->llamar('POST', "ventas/comprobantes/{$nd}/devolver")->assertOk();
        $this->llamar('GET', 'cuentas/cobrar')->assertJsonCount(0, 'data');

        // Nota de crédito que devolvió mercadería: no. Por descuento, sí, y vuelve a poder acreditarse.
        $item = $this->llamar('GET', "ventas/comprobantes/{$id}")->json('data.items.0.id');
        $devolucion = $this->acreditar($id, ['cod_motivo' => '07', 'items' => [['id' => $item, 'cantidad' => 1]]])->assertCreated()->json('data.id');
        $this->procesar($devolucion);
        $this->darDeBaja($devolucion)->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'mercadería'));
        $descuento = $this->acreditar($id, ['cod_motivo' => '04', 'monto' => 5])->assertCreated()->json('data.id');
        $this->procesar($descuento);
        $this->llamar('GET', "ventas/comprobantes/{$id}/nota-credito")->assertJsonPath('data.saldo', '6.80');
        $baja = $this->darDeBaja($descuento)->assertCreated()->json('data.id');
        $this->llamar('POST', "facturacion/bajas/{$baja}/consultar")->assertJsonPath('data.estado', 'aceptado');
        $this->llamar('GET', "ventas/comprobantes/{$id}/nota-credito")->assertJsonPath('data.saldo', '11.80');
        $this->assertSame(9.0, $this->hay($this->producto));

        // Las notas de boletas irían por resumen diario: aún no.
        $boleta = $this->aceptada(['serie_id' => $this->boleta->id, 'envio_modo' => 'individual', ...self::pagos(['yape' => 23.60])]);
        $nc = $this->acreditar($boleta, ['cod_motivo' => '04', 'monto' => 1])->assertCreated()->json('data.id');
        $this->procesar($nc);
        $this->darDeBaja($nc)->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'boletas'));
    }

    public function test_baja_de_boleta_va_por_resumen_y_no_arrastra_las_pendientes(): void
    {
        $items = ['serie_id' => $this->boleta->id, 'envio_modo' => 'individual'];
        $id = $this->aceptada($items);
        $this->boletaResumen();
        $this->darDeBaja($id)->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'resumen diario'));
        $this->assertCount(0, $this->bajas);

        $this->llamar('POST', 'facturacion/resumenes', ['fecha' => today()->toDateString()])->assertCreated();
        $this->darDeBaja($id)->assertCreated()->assertJsonPath('data.via', 'RC');
        $this->assertSame(['fecha_resumen' => today()->toDateString(), 'anular' => [['id' => 100, 'motivo' => 'Error en el cliente']]], $this->bajas[0]);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_baja_con_respuesta_perdida_no_se_repite(bool $boleta): void
    {
        $id = $this->aceptada($boleta ? ['serie_id' => $this->boleta->id, 'envio_modo' => 'individual'] : []);
        $this->falla = 'pierde';
        $baja = $this->darDeBaja($id)->assertCreated()->assertJsonPath('data.estado', 'sin_respuesta')->json('data.id');
        $this->darDeBaja($id)->assertUnprocessable();
        $this->travel(11)->minutes();
        $this->artisan('ventas:pendientes')->assertSuccessful();
        $this->assertSame('anulado', $this->estado($id));
        $this->assertSame('aceptado', $this->en(fn () => Baja::findOrFail($baja)->estado));
        $this->assertCount(1, $this->bajas);
    }

    public function test_baja_rechazada_o_fuera_de_plazo_deja_la_venta_igual(): void
    {
        $id = $this->aceptada();
        $this->falla = 'rechaza';
        $this->darDeBaja($id)->assertCreated()->assertJsonPath('data.estado', 'error')->assertJsonPath('data.envio_error', 'Fuera de plazo');
        $this->falla = null;
        $this->estadoBaja = 'rechazado';
        $baja = $this->darDeBaja($id)->assertCreated()->json('data.id');
        $this->llamar('POST', "facturacion/bajas/{$baja}/consultar")->assertJsonPath('data.estado', 'rechazado');
        $this->assertSame([8.0, 'aceptado'], [$this->hay($this->producto), $this->estado($id)]);

        $this->travel(8)->days();
        $this->darDeBaja($id)->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'nota de crédito'));
        $this->darDeBaja($this->rechazada())->assertUnprocessable();
    }

    private function acreditar(int $id, array $datos, ?User $user = null)
    {
        return $this->llamar('POST', "ventas/comprobantes/{$id}/nota-credito", ['des_motivo' => 'Cliente devolvió', ...$datos], $user);
    }

    private function seriesDeNotas(): void
    {
        $this->en(fn () => collect(['FC01', 'BC01'])->each(fn ($s) => Serie::create([
            'sucursal_id' => $this->factura->sucursal_id, 'tipo_comprobante' => '07', 'serie' => $s, 'correlativo_actual' => 0, 'activo' => true, 'api_serie_id' => 1,
        ])));
    }

    public function test_nota_de_credito_por_item_devuelve_stock_al_aceptarla_y_dinero_por_caja(): void
    {
        $turno = $this->abrirCaja();
        // 2 × 11.80 con 2.00 de descuento sin IGV: se cobró 21.24, o 10.62 por unidad.
        $id = $this->aceptada(['items' => [['producto_id' => $this->producto->id, 'cantidad' => 2, 'precio_unitario' => 11.80, 'descuento' => 2]], ...self::pagos(['yape' => 21.24])]);
        $item = $this->llamar('GET', "ventas/comprobantes/{$id}")->json('data.items.0.id');
        $una = ['cod_motivo' => '07', 'items' => [['id' => $item, 'cantidad' => 1]]];
        $this->acreditar($id, $una)->assertJsonValidationErrors(['cod_motivo' => 'FC01']);
        $this->seriesDeNotas();
        $this->llamar('GET', "ventas/comprobantes/{$id}/nota-credito")->assertOk()->assertJsonPath('data.serie', 'FC01')->assertJsonPath('data.saldo', '21.24')
            ->assertJsonPath('data.items.0.disponible', '2.000000')->assertJsonPath('data.items.0.precio_unitario', '10.620000');
        $this->acreditar($id, ['cod_motivo' => '07'])->assertJsonValidationErrors('items');
        $this->acreditar($id, ['cod_motivo' => '07', 'items' => [['id' => $item, 'cantidad' => 3]]])->assertJsonValidationErrors('items.0.cantidad');
        $this->acreditar($id, $una, $this->crearUsuarioConRol($this->empresa, 'Vendedor'))->assertForbidden();

        $nc = $this->acreditar($id, $una)->assertCreated()->assertJsonPath('data.numero', 'FC01-1')->assertJsonPath('data.total', '10.62')->assertJsonPath('data.igv', '1.62')->json('data.id');
        $enviado = end($this->recibidos);
        $this->assertSame(['01', 'F001', '6', '07', 'Cliente devolvió'], [$enviado['doc_afectado_tipo'], $enviado['doc_afectado_serie'], $enviado['doc_afectado_correlativo'], $enviado['cod_motivo'], $enviado['des_motivo']]);
        $this->assertArrayNotHasKey('forma_pago', $enviado);
        $this->assertSame(8.0, $this->hay($this->producto), 'espera a que SUNAT la acepte');
        $devolver = fn (string $metodo) => $this->llamar('POST', "ventas/comprobantes/{$nc}/devolver", ['metodo' => $metodo]);
        $devolver('yape')->assertUnprocessable();

        $this->assertSame('aceptado', $this->procesar($nc)->sunat_estado);
        $this->procesar($nc);
        $this->assertSame(9.0, $this->hay($this->producto));
        $this->llamar('GET', "inventario/kardex?producto_id={$this->producto->id}&almacen_id={$this->almacen}")->assertJsonPath('data.0.motivo', 'nota_credito')->assertJsonPath('data.0.costo_unitario', '5.000000');

        $this->llamar('GET', "ventas/comprobantes/{$nc}")->assertJsonPath('data.por_devolver', '10.62')->assertJsonPath('data.afectado.numero', 'F001-6');
        $devolver('efectivo')->assertJsonValidationErrors(['metodo' => 'solo hay S/ 0.00']);
        $devolver('yape')->assertOk()->assertJsonPath('data.por_devolver', '0.00');
        $devolver('yape')->assertUnprocessable();
        $this->llamar('GET', "caja/turnos/{$turno}")->assertJsonPath('data.resumen.metodos.yape', ['ingresos' => '21.24', 'egresos' => '10.62']);

        // La segunda nota busca su número aunque la API devuelva también la primera.
        $this->acreditar($id, ['cod_motivo' => '01'])->assertJsonValidationErrors('cod_motivo');
        $this->acreditar($id, $una)->assertCreated()->assertJsonPath('data.numero', 'FC01-2')->assertJsonPath('data.sunat_estado', 'enviado');
        $this->acreditar($id, $una)->assertJsonValidationErrors('items.0.cantidad');
        $this->darDeBaja($id)->assertUnprocessable();
        $this->llamar('GET', 'ventas/comprobantes?tipo=07')->assertJsonCount(2, 'data');
    }

    public function test_nota_de_credito_total_de_boleta_y_descuento_global(): void
    {
        $this->seriesDeNotas();
        $boleta = ['serie_id' => $this->boleta->id, 'envio_modo' => 'individual'];
        $id = $this->aceptada($boleta);
        $nc = $this->acreditar($id, ['cod_motivo' => '01'])->assertCreated()->assertJsonPath('data.numero', 'BC01-1')->assertJsonPath('data.total', '23.60')->json('data.id');
        $this->procesar($nc);
        $this->assertSame(10.0, $this->hay($this->producto));
        $this->llamar('GET', "ventas/comprobantes/{$nc}")->assertJsonPath('data.por_devolver', '0.00'); // no se cobró por caja
        $this->darDeBaja($nc)->assertUnprocessable();
        $this->acreditar($nc, ['cod_motivo' => '01'])->assertUnprocessable();

        $id = $this->aceptada($boleta);
        $this->acreditar($id, ['cod_motivo' => '04', 'monto' => 23.61])->assertJsonValidationErrors('monto');
        $nc = $this->acreditar($id, ['cod_motivo' => '04', 'monto' => 11.80])->assertCreated()->assertJsonPath('data.gravadas', '10.00')->json('data.id');
        $this->procesar($nc);
        $this->assertSame(8.0, $this->hay($this->producto), 'un descuento no mueve stock');
        $this->acreditar($id, ['cod_motivo' => '04', 'monto' => 11.81])->assertJsonValidationErrors('monto');
    }

    public function test_nota_de_credito_rechazada_se_anula_y_libera_lo_acreditado(): void
    {
        $this->seriesDeNotas();
        $id = $this->aceptada();
        $this->sunatRechaza = true;
        $nc = $this->acreditar($id, ['cod_motivo' => '06'])->assertCreated()->json('data.id');
        $this->assertSame('rechazado', $this->procesar($nc)->sunat_estado);
        $this->assertSame(8.0, $this->hay($this->producto));
        $this->llamar('PUT', "ventas/comprobantes/{$nc}", $this->correccion([]))->assertUnprocessable();
        $this->acreditar($id, ['cod_motivo' => '06'])->assertJsonValidationErrors('cod_motivo');
        $this->llamar('POST', "ventas/comprobantes/{$nc}/anular")->assertOk();
        $this->assertSame(8.0, $this->hay($this->producto));
        $this->acreditar($id, ['cod_motivo' => '06'])->assertCreated()->assertJsonPath('data.numero', 'FC01-2');
    }

    public function test_anticipo_se_descuenta_en_la_venta_final(): void
    {
        $servicio = $this->producto('ANT', ['tipo' => 'servicio', 'nombre' => 'Anticipo por pedido', 'precio_venta' => 118]);
        $porAnticipo = ['es_anticipo' => true, 'items' => [['producto_id' => $servicio->id, 'cantidad' => 1, 'precio_unitario' => 118]]];
        $this->vender(['es_anticipo' => true])->assertJsonValidationErrors(['items' => 'stock']);
        $this->vender([...$porAnticipo, 'forma_pago' => 'credito'])->assertJsonValidationErrors('forma_pago');
        $anticipo = $this->aceptada($porAnticipo);
        $this->assertArrayNotHasKey('anticipos', end($this->recibidos));
        $correlativo = (string) $this->en(fn () => Comprobante::findOrFail($anticipo)->correlativo);
        $this->llamar('GET', "ventas/anticipos?tercero_id={$this->cliente->id}&tipo=01")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.disponible', '118.00');
        $this->llamar('GET', "ventas/anticipos?tercero_id={$this->cliente->id}&tipo=03")->assertJsonCount(0, 'data');

        // Venta final de 23.60 con 10.00 de anticipo: se descuentan 10.00 del total y su base (8.47) de lo gravado.
        $aplicar = fn (float $monto) => ['anticipos' => [['comprobante_id' => $anticipo, 'monto' => $monto]]];
        $this->vender($aplicar(118.01))->assertJsonValidationErrors(['anticipos.0.monto' => '118.00']);
        $this->vender($aplicar(23.60))->assertJsonValidationErrors(['anticipos' => 'menores']);
        $this->vender([...$aplicar(10), 'serie_id' => $this->boleta->id])->assertJsonValidationErrors(['anticipos.0.comprobante_id' => 'factura']);
        $this->llamar('POST', 'ventas/calcular', ['serie_id' => $this->factura->id, 'almacen_id' => $this->almacen, 'tercero_id' => $this->cliente->id, 'forma_pago' => 'contado',
            'items' => [['producto_id' => $this->producto->id, 'cantidad' => 2, 'precio_unitario' => 11.80]], ...$aplicar(10)])->assertOk()->assertJsonPath('data.total', '13.60')->assertJsonPath('data.anticipos', '10.00');

        $final = $this->vender($aplicar(10))->assertCreated()->assertJsonPath('data.total', '13.60')->assertJsonPath('data.anticipos', '10.00')
            ->assertJsonPath('data.gravadas', '11.53')->assertJsonPath('data.igv', '2.07')->json('data.id');
        $this->assertSame([['tipo_doc' => '02', 'serie' => 'F001', 'correlativo' => $correlativo, 'monto' => 10.0]], end($this->recibidos)['anticipos']);
        $this->assertSame(8.0, $this->hay($this->producto));
        $this->llamar('GET', "ventas/anticipos?tercero_id={$this->cliente->id}&tipo=01")->assertJsonPath('data.0.disponible', '108.00');
        $this->llamar('GET', "ventas/comprobantes/{$final}")->assertJsonPath('data.anticipos_aplicados.0.anticipo.id', $anticipo);
        $this->llamar('GET', "ventas/comprobantes/{$anticipo}")->assertJsonPath('data.es_anticipo', true)->assertJsonPath('data.aplicaciones.0.comprobante.id', $final);

        // Ya descontado, el anticipo no se acredita ni se da de baja.
        $this->seriesDeNotas();
        $this->llamar('POST', "ventas/comprobantes/{$anticipo}/nota-credito", ['cod_motivo' => '01', 'des_motivo' => 'Error'])->assertStatus(422);
        $this->darDeBaja($anticipo)->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'anticipo'));

        // Si SUNAT rechaza la venta final y se anula, el anticipo vuelve a estar disponible.
        $this->procesar($final);
        $this->sunatRechaza = true;
        $otra = $this->vender([...$aplicar(90), 'items' => [['producto_id' => $this->producto->id, 'cantidad' => 8, 'precio_unitario' => 11.80]]])->assertCreated()->json('data.id');
        $this->llamar('GET', "ventas/anticipos?tercero_id={$this->cliente->id}&tipo=01")->assertJsonPath('data.0.disponible', '18.00');
        $this->assertSame('rechazado', $this->procesar($otra)->sunat_estado);
        $this->llamar('POST', "ventas/comprobantes/{$otra}/anular")->assertOk();
        $this->llamar('GET', "ventas/anticipos?tercero_id={$this->cliente->id}&tipo=01")->assertJsonPath('data.0.disponible', '108.00');
    }

    public function test_nota_de_debito_es_una_deuda_aparte_que_se_cobra(): void
    {
        $turno = $this->abrirCaja();
        $id = $this->aceptada(self::pagos(['yape' => 23.60]));
        $vence = today()->addDays(15)->toDateString();
        $debitar = fn (array $datos = [], ?User $user = null) => $this->llamar('POST', "ventas/comprobantes/{$id}/nota-debito",
            ['cod_motivo' => '01', 'des_motivo' => 'Intereses por mora', 'descripcion' => 'Interés por pago fuera de plazo', 'monto' => 11.80, 'fecha_vencimiento' => $vence, ...$datos], $user);
        $debitar()->assertJsonValidationErrors(['cod_motivo' => 'FD01']);
        $this->en(fn () => Serie::create(['sucursal_id' => $this->factura->sucursal_id, 'tipo_comprobante' => '08', 'serie' => 'FD01', 'correlativo_actual' => 0, 'activo' => true, 'api_serie_id' => 1]));
        $this->llamar('GET', "ventas/comprobantes/{$id}/nota-debito")->assertOk()->assertJsonPath('data.serie', 'FD01')->assertJsonPath('data.afectaciones', ['10']);
        $debitar(['fecha_vencimiento' => today()->subDay()->toDateString(), 'cod_motivo' => '04'])->assertJsonValidationErrors(['fecha_vencimiento', 'cod_motivo']);
        $debitar(['tip_afe_igv' => '20'])->assertJsonValidationErrors('tip_afe_igv');
        $debitar([], $this->crearUsuarioConRol($this->empresa, 'Almacenero', 'al@test.pe'))->assertForbidden();

        $nd = $debitar()->assertCreated()->assertJsonPath('data.numero', 'FD01-1')->assertJsonPath('data.total', '11.80')->assertJsonPath('data.igv', '1.80')->json('data.id');
        $enviado = end($this->recibidos);
        $this->assertSame(['01', 'F001', '01', 'Intereses por mora', 'ZZ', 11.8], [$enviado['doc_afectado_tipo'], $enviado['doc_afectado_serie'], $enviado['cod_motivo'], $enviado['des_motivo'], $enviado['items'][0]['unidad'], $enviado['items'][0]['precio_unitario']]);
        $this->assertSame([], array_intersect_key($enviado, array_flip(['forma_pago', 'cuotas', 'fecha_vencimiento'])));
        $this->assertSame('aceptado', $this->procesar($nd)->sunat_estado);
        $this->assertSame(8.0, $this->hay($this->producto), 'no mueve stock');

        // La factura no cambia: lo que se puede acreditar sigue igual y no se puede dar de baja.
        $this->seriesDeNotas();
        $this->llamar('GET', "ventas/comprobantes/{$id}/nota-credito")->assertJsonPath('data.saldo', '23.60');
        $this->darDeBaja($id)->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'débito'));
        $this->llamar('GET', 'ventas/comprobantes?tipo=08')->assertJsonCount(1, 'data');

        $this->llamar('GET', 'cuentas/cobrar')->assertJsonCount(1, 'data')->assertJsonPath('data.0.numero', 'FD01-1')->assertJsonPath('data.0.saldo', '11.80');
        $this->llamar('GET', "cuentas/cobrar/{$nd}")->assertJsonPath('data.cuotas.0.fecha_pago', $vence);
        $this->cobrar($nd, 11.81)->assertJsonValidationErrors('monto');
        $this->cobrar($nd, 11.80)->assertCreated();
        $this->llamar('GET', 'cuentas/cobrar')->assertJsonCount(0, 'data');
        $this->llamar('GET', "caja/turnos/{$turno}")->assertJsonPath('data.resumen.metodos.yape.ingresos', '35.40');

        // Sobre una venta al crédito, su deuda sigue aparte.
        $credito = $this->aceptada($this->alCredito([[23.60, 30]]));
        $this->procesar($this->llamar('POST', "ventas/comprobantes/{$credito}/nota-debito", ['cod_motivo' => '03', 'des_motivo' => 'Penalidad',
            'descripcion' => 'Penalidad por contrato', 'monto' => 5.90, 'fecha_vencimiento' => $vence])->assertCreated()->json('data.id'));
        $this->llamar('GET', "cuentas/cobrar/{$credito}")->assertJsonPath('data.saldo', '23.60');
        $this->assertSame('29.50', $this->llamar('GET', 'cuentas/cobrar/resumen')->json('data.total'));
    }

    /** @param list<array{0: float, 1: int}> $cuotas monto y días */
    private function alCredito(array $cuotas, int $cantidad = 2): array
    {
        return ['forma_pago' => 'credito', 'items' => [['producto_id' => $this->producto->id, 'cantidad' => $cantidad, 'precio_unitario' => 11.80]],
            'cuotas' => array_map(fn ($q) => ['monto' => $q[0], 'fecha_pago' => today()->addDays($q[1])->toDateString()], $cuotas)];
    }

    private function cobrar(int $id, float $monto, string $metodo = 'yape', ?User $user = null, ?string $clave = null)
    {
        return $this->llamar('POST', "cuentas/cobrar/{$id}/cobros", ['metodo' => $metodo, 'monto' => $monto], $user, $clave);
    }

    public function test_cuentas_por_cobrar_reparte_pagos_y_clasifica_lo_vencido(): void
    {
        $id = $this->aceptada($this->alCredito([[10, 10], [13.60, 40]]));
        $this->aceptada(); // al contado: no aparece
        $this->cobrar($id, 5)->assertJsonValidationErrors(['pagos' => 'turno']);
        $turno = $this->abrirCaja();
        $this->cobrar($id, 23.61)->assertJsonValidationErrors(['monto' => '23.60']);
        $this->cobrar($id, 4, 'efectivo', null, 'c1')->assertCreated();
        $this->cobrar($id, 4, 'efectivo', null, 'c1')->assertCreated(); // doble clic
        $this->cobrar($id, 1, 'yape', $this->crearUsuarioConRol($this->empresa, 'Vendedor'))->assertForbidden();
        $this->llamar('GET', "caja/turnos/{$turno}")->assertJsonPath('data.resumen.efectivo', '4.00');

        $resumen = fn () => $this->llamar('GET', 'cuentas/cobrar/resumen')->assertOk()->json('data');
        $this->assertSame(['total' => '19.60', 'vencido' => '0.00', 'documentos' => 1, 'clientes' => 1, 'tramos' => ['por_vencer' => '19.60', '1_30' => '0.00', '31_60' => '0.00', 'mas_60' => '0.00']], $resumen());
        $this->llamar('GET', 'cuentas/cobrar?estado=vencido')->assertJsonCount(0, 'data');

        $this->travel(45)->days(); // la primera cuota venció hace 35 días y la segunda, hace 5
        $this->assertSame(['por_vencer' => '0.00', '1_30' => '13.60', '31_60' => '6.00', 'mas_60' => '0.00'], $resumen()['tramos']);
        $this->llamar('GET', 'cuentas/cobrar?estado=vencido&search=CLIENTE')->assertJsonCount(1, 'data')->assertJsonPath('data.0.saldo', '19.60')->assertJsonPath('data.0.vencido', '19.60');
        $this->llamar('GET', "cuentas/cobrar/{$id}")->assertJsonPath('data.cuotas.0.saldo', '6.00')->assertJsonPath('data.cuotas.0.dias_atraso', 35)
            ->assertJsonPath('data.cuotas.1.saldo', '13.60')->assertJsonPath('data.cobros.0.monto', '4.00')->assertJsonPath('data.tercero_id', $this->cliente->id);

        // Estado de cuenta: solo cuotas con saldo, y lo abonado.
        $this->llamar('GET', "cuentas/cobrar/estado/{$this->cliente->id}")->assertOk()
            ->assertJsonPath('data.cliente.razon_social', 'CLIENTE SAC')->assertJsonPath('data.empresa.ruc', '20100000001')
            ->assertJsonPath('data.resumen.total', '19.60')->assertJsonCount(1, 'data.documentos')
            ->assertJsonPath('data.documentos.0.abonado', '4.00')->assertJsonPath('data.documentos.0.saldo', '19.60')
            ->assertJsonCount(2, 'data.documentos.0.cuotas')->assertJsonPath('data.documentos.0.cuotas.0.dias_atraso', 35);
        $this->llamar('GET', "cuentas/cobrar/estado/{$this->cliente->id}", [], $this->crearUsuarioConRol($this->empresa, 'Almacenero', 'al@test.pe'))->assertForbidden();

        $this->cobrar($id, 19.60)->assertCreated();
        $this->llamar('GET', "cuentas/cobrar/estado/{$this->cliente->id}")->assertJsonCount(0, 'data.documentos')->assertJsonPath('data.resumen.total', '0.00');
        $this->assertSame(0, $resumen()['documentos']);
        $this->cobrar($id, 1)->assertJsonValidationErrors('monto');

        ['empresa' => $ajena, 'owner' => $otro] = $this->crearEscenario('20100000002');
        $this->actingAs($otro)->getJson("/api/cuentas/cobrar/{$id}", $this->headersEmpresa($ajena))->assertNotFound();
        $this->actingAs($otro)->getJson('/api/cuentas/cobrar', $this->headersEmpresa($ajena))->assertJsonCount(0, 'data');
    }

    public function test_nota_de_credito_reduce_la_deuda_antes_de_devolver_dinero(): void
    {
        $this->seriesDeNotas();
        $this->abrirCaja();
        $id = $this->aceptada($this->alCredito([[23.60, 30]]));
        $this->cobrar($id, 15)->assertCreated();
        $item = $this->llamar('GET', "ventas/comprobantes/{$id}")->json('data.items.0.id');
        $una = ['cod_motivo' => '07', 'items' => [['id' => $item, 'cantidad' => 1]]];

        $nc = $this->acreditar($id, $una)->assertCreated()->json('data.id');
        $this->llamar('GET', "cuentas/cobrar/{$id}")->assertJsonPath('data.saldo', '8.60'); // aún no la acepta SUNAT
        $this->procesar($nc);
        // Debía 8.60 y se acreditan 11.80: sobran 3.20 a favor del cliente.
        $this->llamar('GET', "ventas/comprobantes/{$nc}")->assertJsonPath('data.por_devolver', '3.20');
        $this->llamar('GET', 'cuentas/cobrar')->assertJsonCount(0, 'data');
        $this->llamar('POST', "ventas/comprobantes/{$nc}/devolver", ['metodo' => 'yape'])->assertOk()->assertJsonPath('data.por_devolver', '0.00');
        $this->llamar('GET', "cuentas/cobrar/{$id}")->assertJsonPath('data.saldo', '0.00');
    }

    public function test_limite_de_credito_del_cliente(): void
    {
        $this->en(fn () => $this->cliente->update(['limite_credito' => 40]));
        $vendedor = $this->crearUsuarioConRol($this->empresa, 'Vendedor');
        $this->vender($this->alCredito([[23.60, 30]]), $vendedor)->assertCreated();
        $this->vender($this->alCredito([[23.60, 30]]), $vendedor)->assertJsonValidationErrors(['tercero_id' => 'ya debe S/ 23.60']);
        $this->vender($this->alCredito([[11.80, 30]], 1), $vendedor)->assertCreated();
        $this->vender([], $vendedor)->assertCreated(); // al contado no cuenta
        $this->vender($this->alCredito([[23.60, 30]]))->assertCreated(); // el administrador puede superarlo
    }

    public function test_corregir_una_venta_al_credito_conserva_lo_cobrado(): void
    {
        $turno = $this->abrirCaja();
        $id = $this->rechazada($this->alCredito([[23.60, 30]]));
        $this->cobrar($id, 10, 'efectivo')->assertCreated();
        $corregir = fn (array $d) => $this->llamar('PUT', "ventas/comprobantes/{$id}", ['tercero_id' => $this->cliente->id, ...$d]);
        $barato = ['items' => [['producto_id' => $this->producto->id, 'cantidad' => 1, 'precio_unitario' => 9]], 'cuotas' => [['monto' => 9, 'fecha_pago' => today()->addMonth()->toDateString()]]];
        $corregir([...$this->alCredito([]), ...$barato])->assertJsonValidationErrors('cuotas');
        $corregir($this->alCredito([[11.80, 30]], 1))->assertOk();
        $this->llamar('GET', "cuentas/cobrar/{$id}")->assertJsonPath('data.saldo', '1.80');
        $this->llamar('GET', "caja/turnos/{$turno}")->assertJsonPath('data.resumen.efectivo', '10.00');
    }

    private function internoSimulado(Request $r, string $recurso, ?int $id, string $sub, ?int $pagoId): mixed
    {
        $d = $r->data();
        if ($r->method() === 'POST' && $id === null) {
            if ($this->internosCaidos) {
                return Http::response(['estado' => 'error', 'mensaje' => 'Error al crear '.($recurso === 'cotizaciones' ? 'cotización.' : 'nota de venta.')], 500);
            }
            $nuevo = 500 + count($this->internos[$recurso]);
            $this->internos[$recurso][$nuevo] = [...$d, 'id' => $nuevo, 'estado' => 'borrador'];

            return Http::response(['estado' => 'exito', 'datos' => $this->internos[$recurso][$nuevo]], 201);
        }
        abort_unless(isset($this->internos[$recurso][$id]), 404);
        if ($sub === '/estado') {
            $this->internos[$recurso][$id]['estado'] = $d['estado'];
        } elseif ($sub === '/pdf') {
            $this->pdfInternos[] = $r->data()['format'] ?? '';

            return Http::response('%PDF-interno', 200, ['Content-Type' => 'application/pdf']);
        } elseif ($sub === '/pagos' && $r->method() === 'POST') {
            $pago = 900 + array_sum(array_map('count', $this->pagosNv)) + count($this->pagosNv);
            $this->pagosNv[$id][$pago] = [...$d, 'id' => $pago];

            return Http::response(['estado' => 'exito', 'datos' => $this->pagosNv[$id][$pago]], 201);
        } elseif ($sub === '/pagos' && $r->method() === 'DELETE') {
            unset($this->pagosNv[$id][$pagoId]);
        } elseif ($r->method() === 'PUT') {
            $this->internos[$recurso][$id] = [...$this->internos[$recurso][$id], ...$d];
        }

        return Http::response(['estado' => 'exito', 'datos' => $this->internos[$recurso][$id]]);
    }

    public function test_cotizacion_y_nota_de_venta_se_registran_en_la_api_con_estado_pagos_y_pdf(): void
    {
        // Cotización: se registra al crearla, con el cuerpo de la colección (carpeta 21).
        $id = $this->cotizar()->assertCreated()->assertJsonPath('data.api_id', 500)->assertJsonPath('data.api_error', null)->json('data.id');
        $this->assertSame([
            'fecha_emision' => today()->toDateString(), 'fecha_validez' => today()->addDays(7)->toDateString(), 'tipo_moneda' => 'PEN',
            'cliente' => ['tipo_doc' => '6', 'num_doc' => $this->cliente->num_doc, 'razon_social' => 'CLIENTE SAC'],
            'items' => [['codigo' => $this->producto->sku, 'descripcion' => $this->producto->nombre, 'unidad' => 'NIU', 'cantidad' => 2.0, 'precio_unitario' => 11.8, 'tip_afe_igv' => '10']],
            'observacion' => 'Entrega inmediata', 'id' => 500, 'estado' => 'borrador',
        ], $this->internos['cotizaciones'][500]);

        // Estado y edición viajan a la API; editarla la devuelve a borrador.
        $this->llamar('PATCH', "cotizaciones/{$id}/estado", ['estado' => 'enviada'])->assertOk()->assertJsonPath('data.situacion', 'enviada');
        $this->assertSame('enviada', $this->internos['cotizaciones'][500]['estado']);
        $this->llamar('PATCH', "cotizaciones/{$id}/estado", ['estado' => 'pendiente'])->assertJsonValidationErrors('estado');
        $this->llamar('PUT', "cotizaciones/{$id}", ['valida_hasta' => today()->addDays(9)->toDateString(), 'items' => [['producto_id' => $this->producto->id, 'cantidad' => 1, 'precio_unitario' => 11.80]]])
            ->assertOk()->assertJsonPath('data.situacion', 'borrador');
        $this->assertSame([today()->addDays(9)->toDateString(), 1.0, 'borrador'], [$this->internos['cotizaciones'][500]['fecha_validez'], $this->internos['cotizaciones'][500]['items'][0]['cantidad'], $this->internos['cotizaciones'][500]['estado']]);
        $this->get("/api/cotizaciones/{$id}/pdf?formato=ticket-80", $this->headersEmpresa($this->empresa))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->llamar('GET', "cotizaciones/{$id}/pdf?formato=carta")->assertJsonValidationErrors('formato');

        // Facturarla la marca aceptada también en la API.
        $this->vender(['cotizacion_id' => $id])->assertCreated();
        $this->assertSame('aceptada', $this->internos['cotizaciones'][500]['estado']);

        // Si la API falla, la cotización igual queda guardada y se reintenta.
        $this->internosCaidos = true;
        $otra = $this->cotizar()->assertCreated()->assertJsonPath('data.api_id', null)->assertJsonPath('data.api_error', 'Error al crear cotización.')->json('data.id');
        $this->llamar('GET', "cotizaciones/{$otra}/pdf")->assertUnprocessable();
        $this->internosCaidos = false;
        $this->llamar('POST', "cotizaciones/{$otra}/registrar")->assertOk()->assertJsonPath('data.api_id', 501)->assertJsonPath('data.api_error', null);

        // Nota de venta (carpeta 22): se registra con sus pagos, que siguen a la caja.
        $this->abrirCaja();
        $nv = $this->notaVenta(self::pagos(['yape' => 20, 'efectivo' => 3.60]))->assertCreated()->assertJsonPath('data.nota_venta_api_id', 500)->json('data.id');
        $this->assertSame(['Contado', 'PEN', 2.0], [$this->internos['notas-venta'][500]['forma_pago'], $this->internos['notas-venta'][500]['tipo_moneda'], (float) $this->internos['notas-venta'][500]['items'][0]['cantidad']]);
        $pagos = fn () => collect($this->pagosNv[500] ?? [])->mapWithKeys(fn ($p) => [$p['metodo'] => $p['monto']])->sortKeys()->all();
        $this->assertEquals(['efectivo' => 3.6, 'yape' => 20], $pagos());
        $this->get("/api/ventas/notas-venta/{$nv}/pdf?formato=a5", $this->headersEmpresa($this->empresa))->assertOk();
        $this->assertSame(['ticket-80', 'a5'], $this->pdfInternos);

        $this->llamar('POST', "ventas/comprobantes/{$nv}/anular")->assertOk();
        $this->assertSame([], $pagos(), 'anulada y devuelto el dinero, no quedan pagos');

        // Convertida en factura: la API anota en qué se convirtió.
        $otraNv = $this->notaVenta(self::pagos(['yape' => 23.60]))->assertCreated()->json('data.id');
        $this->convertir($otraNv)->assertOk();
        $this->assertSame('NV-2 convertida en F001-7', $this->internos['notas-venta'][501]['observacion']);
    }

    private function cotizar(array $extra = [], ?User $user = null)
    {
        return $this->llamar('POST', 'cotizaciones', [
            'tercero_id' => $this->cliente->id, 'valida_hasta' => today()->addDays(7)->toDateString(), 'condiciones' => 'Entrega inmediata',
            'items' => [['producto_id' => $this->producto->id, 'cantidad' => 2, 'precio_unitario' => 11.80]], ...$extra,
        ], $user);
    }

    public function test_cotizacion_se_factura_una_vez_y_se_libera_al_anular_la_venta(): void
    {
        $id = $this->cotizar()->assertCreated()->assertJsonPath('data.numero', 1)->assertJsonPath('data.total', '23.60')->assertJsonPath('data.situacion', 'borrador')
            ->assertJsonPath('data.cliente_nombre', 'CLIENTE SAC')->assertJsonPath('data.empresa.ruc', '20100000001')->json('data.id');
        $this->cotizar(['tercero_id' => null])->assertCreated()->assertJsonPath('data.numero', 2)->assertJsonPath('data.cliente_nombre', 'CONSUMIDOR FINAL');
        $this->assertSame(10.0, $this->hay($this->producto), 'no reserva stock');
        $this->llamar('PATCH', "cotizaciones/{$id}/estado", ['estado' => 'aceptada'])->assertOk()->assertJsonPath('data.situacion', 'aceptada');

        $this->falla = 'rechaza';
        $venta = $this->vender(['cotizacion_id' => $id])->assertCreated()->json('data.id');
        $this->procesar($venta);
        $this->assertSame(8.0, $this->hay($this->producto));
        $this->llamar('GET', "cotizaciones/{$id}")->assertJsonPath('data.situacion', 'facturada')->assertJsonPath('data.comprobante.numero', 'F001-6');
        $this->llamar('GET', "ventas/comprobantes/{$venta}")->assertJsonPath('data.cotizacion.numero', 1);
        $this->vender(['cotizacion_id' => $id])->assertJsonValidationErrors(['cotizacion_id' => 'F001-6']);
        $this->llamar('PATCH', "cotizaciones/{$id}/estado", ['estado' => 'rechazada'])->assertUnprocessable();
        $this->llamar('GET', 'cotizaciones?situacion=facturada')->assertJsonCount(1, 'data');
        $this->llamar('GET', 'cotizaciones?situacion=borrador')->assertJsonCount(1, 'data');

        $this->llamar('POST', "ventas/comprobantes/{$venta}/anular")->assertOk();
        $this->vender(['cotizacion_id' => $id])->assertCreated();
    }

    public function test_cotizacion_editar_vencer_y_descartar(): void
    {
        $this->cotizar(['valida_hasta' => today()->subDay()->toDateString()])->assertJsonValidationErrors('valida_hasta');
        $id = $this->cotizar(['descuento_global' => ['tipo' => 'porcentaje', 'valor' => 50]])->assertCreated()->assertJsonPath('data.total', '11.80')->json('data.id');
        $this->travel(8)->days();
        $this->llamar('GET', 'cotizaciones?situacion=vencida')->assertJsonCount(1, 'data')->assertJsonPath('data.0.situacion', 'vencida');
        $this->vender(['cotizacion_id' => $id])->assertJsonValidationErrors(['cotizacion_id' => 'venció']);
        $datos = ['tercero_id' => null, 'valida_hasta' => today()->addDay()->toDateString(), 'items' => [['producto_id' => $this->producto->id, 'cantidad' => 3, 'precio_unitario' => 11.80]]];
        $this->llamar('PUT', "cotizaciones/{$id}", $datos)->assertOk()->assertJsonPath('data.total', '35.40')->assertJsonCount(1, 'data.items')->assertJsonPath('data.situacion', 'borrador');

        $vendedor = $this->crearUsuarioConRol($this->empresa, 'Vendedor');
        $this->llamar('PATCH', "cotizaciones/{$id}/estado", ['estado' => 'rechazada'], $vendedor)->assertForbidden();
        $this->llamar('PATCH', "cotizaciones/{$id}/estado", ['estado' => 'rechazada'])->assertOk();
        $this->llamar('PUT', "cotizaciones/{$id}", $datos)->assertUnprocessable();
        $this->vender(['cotizacion_id' => $id])->assertJsonValidationErrors('cotizacion_id');

        ['empresa' => $ajena, 'owner' => $otro] = $this->crearEscenario('20100000002');
        $this->actingAs($otro)->getJson("/api/cotizaciones/{$id}", $this->headersEmpresa($ajena))->assertNotFound();
    }

    public function test_un_vendedor_factura_el_precio_cotizado_pero_no_lo_rebaja(): void
    {
        $vendedor = $this->crearUsuarioConRol($this->empresa, 'Vendedor');
        $linea = fn (float $cantidad, float $precio, float $descuento = 0) => ['items' => [['producto_id' => $this->producto->id, 'cantidad' => $cantidad, 'precio_unitario' => $precio, 'descuento' => $descuento]]];
        $this->cotizar($linea(2, 9), $vendedor)->assertJsonValidationErrors('items.0.precio_unitario');
        $id = $this->cotizar($linea(2, 9, 1))->assertCreated()->json('data.id');

        $this->vender($linea(2, 9, 1), $vendedor)->assertJsonValidationErrors('items.0.precio_unitario');

        // Lo que usa el formulario de cotización
        $this->llamar('GET', 'cotizaciones/opciones', [], $vendedor)->assertOk()->assertJsonPath('data.listas_precio', []);
        $this->llamar('GET', 'cotizaciones/productos?search=P1', [], $vendedor)->assertOk()->assertJsonPath('data.0.stock', '10.000000');
        $this->llamar('POST', 'cotizaciones/calcular', $linea(2, 11.80), $vendedor)->assertOk()->assertJsonPath('data.total', '23.60')->assertJsonPath('data.lineas', ['23.60']);
        $this->llamar('GET', 'cotizaciones/opciones', [], $this->crearUsuarioConRol($this->empresa, 'Almacenero', 'almacen@test.pe'))->assertForbidden();
        $vender = fn (array $l) => $this->vender(['cotizacion_id' => $id, ...$l], $vendedor);
        $vender($linea(2, 8.99))->assertJsonValidationErrors('items.0.precio_unitario');
        $vender($linea(2, 9, 1.01))->assertJsonValidationErrors('items.0.descuento');
        $vender($linea(1, 9))->assertJsonValidationErrors('items.0.precio_unitario');
        $vender($linea(2, 9, 1))->assertCreated()->assertJsonPath('data.total', '16.82');
    }

    private function notaVenta(array $extra = [], ?User $user = null)
    {
        return $this->llamar('POST', 'ventas/notas-venta', [
            'almacen_id' => $this->almacen, 'forma_pago' => 'contado', 'items' => [['producto_id' => $this->producto->id, 'cantidad' => 2, 'precio_unitario' => 11.80]], ...$extra,
        ], $user);
    }

    private function convertir(int $id, array $datos = [])
    {
        return $this->llamar('POST', "ventas/notas-venta/{$id}/convertir", ['serie_id' => $this->factura->id, 'tercero_id' => $this->cliente->id, ...$datos]);
    }

    public function test_nota_de_venta_es_interna_y_se_convierte_sin_mover_otra_vez_stock_ni_caja(): void
    {
        $turno = $this->abrirCaja();
        $this->notaVenta()->assertJsonValidationErrors('pagos');
        $id = $this->notaVenta(self::pagos(['yape' => 23.60]))->assertCreated()->assertJsonPath('data.numero', 'NV-1')->assertJsonPath('data.sunat_estado', 'interno')
            ->assertJsonPath('data.cliente_nombre', 'CONSUMIDOR FINAL')->json('data.id');
        $caja = fn () => $this->llamar('GET', "caja/turnos/{$turno}")->json('data.resumen.metodos');
        $this->assertSame(8.0, $this->hay($this->producto));
        $this->assertSame(['yape' => ['ingresos' => '23.60', 'egresos' => '0.00']], $caja());

        // Nada la lleva a SUNAT.
        $this->procesar($id);
        $this->llamar('POST', "ventas/comprobantes/{$id}/enviar")->assertUnprocessable();
        $this->artisan('ventas:pendientes');
        $this->darDeBaja($id)->assertUnprocessable();
        $this->acreditar($id, ['cod_motivo' => '01'])->assertUnprocessable();
        $this->llamar('PUT', "ventas/comprobantes/{$id}", $this->correccion([]))->assertUnprocessable();
        $this->assertSame([], $this->recibidos);
        $this->llamar('GET', 'facturacion/monitor')->assertJsonPath('data.conteos', []);
        $this->llamar('GET', 'ventas/comprobantes')->assertJsonCount(0, 'data');
        $this->llamar('GET', 'ventas/comprobantes?tipo=NV')->assertJsonCount(1, 'data');
        $this->llamar('GET', "ventas/comprobantes/{$id}")->assertJsonPath('data.empresa.ruc', '20100000001');

        $this->convertir($id, ['tercero_id' => null])->assertJsonValidationErrors('tercero_id');
        $this->travel(1)->days();
        $this->convertir($id)->assertOk()->assertJsonPath('data.numero', 'F001-6')->assertJsonPath('data.nota_venta', 1)->assertJsonPath('data.cliente_nombre', 'CLIENTE SAC')
            ->assertJsonPath('data.fecha_emision', today()->toDateString());
        $this->convertir($id)->assertUnprocessable();
        $this->assertCount(1, $this->recibidos);
        $this->assertSame('aceptado', $this->procesar($id)->sunat_estado);
        $this->assertSame(8.0, $this->hay($this->producto));
        $this->assertSame(['yape' => ['ingresos' => '23.60', 'egresos' => '0.00']], $caja());
        $this->notaVenta(self::pagos(['yape' => 23.60]))->assertCreated()->assertJsonPath('data.numero', 'NV-2'); // no reutiliza el número
    }

    public function test_nota_de_venta_anular_y_restricciones(): void
    {
        $turno = $this->abrirCaja();
        $id = $this->notaVenta(self::pagos(['efectivo' => 23.60]))->assertCreated()->json('data.id');
        $this->llamar('POST', "ventas/comprobantes/{$id}/anular")->assertOk()->assertJsonPath('data.estado', 'anulado');
        $this->assertSame(10.0, $this->hay($this->producto));
        $this->llamar('GET', "caja/turnos/{$turno}")->assertJsonPath('data.resumen.efectivo', '0.00');
        $this->convertir($id)->assertUnprocessable();

        $pago = self::pagos(['yape' => 23.60]);
        $this->notaVenta(['forma_pago' => 'credito', ...$pago])->assertJsonValidationErrors('forma_pago');
        $this->notaVenta(['items' => [['producto_id' => $this->producto->id, 'cantidad' => 11, 'precio_unitario' => 11.80]], ...self::pagos(['yape' => 129.80])])->assertJsonValidationErrors('items.0.cantidad');
        $this->notaVenta($pago, $this->crearUsuarioConRol($this->empresa, 'Cajero'))->assertForbidden();
        $this->llamar('POST', 'ventas/calcular', ['nota_venta' => true, 'almacen_id' => $this->almacen, 'forma_pago' => 'contado', 'items' => [['producto_id' => $this->producto->id, 'cantidad' => 1, 'precio_unitario' => 11.80]]])
            ->assertOk()->assertJsonPath('data.total', '11.80');

        // Funciona aunque la empresa todavía no tenga facturación electrónica, pero sin ella no se convierte.
        $this->en(fn () => EmpresaIntegracion::query()->firstOrFail()->update(['estado' => 'pendiente']));
        $id = $this->notaVenta($pago)->assertCreated()->json('data.id');
        $this->convertir($id)->assertUnprocessable();
        $this->assertSame('interno', $this->en(fn () => Comprobante::findOrFail($id)->sunat_estado));
    }

    public function test_corregir_requiere_permiso(): void
    {
        $id = $this->rechazada();
        $vendedor = $this->crearUsuarioConRol($this->empresa, 'Vendedor');
        $this->llamar('PUT', "ventas/comprobantes/{$id}", $this->correccion([]), $vendedor)->assertForbidden();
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

        $this->llamar('POST', "facturacion/resumenes/{$id}/consultar")->assertOk()->assertJsonPath('data.estado', 'aceptado')
            ->assertJsonPath('data.identificador', 'RC-900')->assertJsonPath('data.sunat_mensaje', 'Resumen aceptado')
            ->assertJsonPath('data.boletas.0.sunat_estado', 'aceptado')->assertJsonPath('data.boletas.1.sunat_estado', 'aceptado')->assertJsonCount(2, 'data.boletas');
        Http::assertNotSent(fn (Request $r) => preg_match('#/boletas/10[01]$#', $r->url()) === 1); // no se consulta boleta por boleta
        $this->assertCount(1, $this->resumenes);
    }

    public function test_boletas_que_no_entran_van_en_otro_resumen(): void
    {
        $this->maximoPorResumen = 2;
        foreach (range(1, 3) as $_) {
            $this->boletaResumen();
        }
        $this->llamar('POST', 'facturacion/resumenes', ['fecha' => today()->toDateString()])->assertCreated()
            ->assertJsonPath('data.cantidad', 2)->assertJsonPath('data.total', '23.60');
        $this->assertCount(2, $this->resumenes);
        $this->llamar('GET', 'facturacion/resumenes')->assertJsonPath('data.0.cantidad', 1)->assertJsonPath('data.0.total', '11.80')->assertJsonCount(2, 'data');
        $this->llamar('GET', 'facturacion/resumenes/pendientes')->assertJsonCount(0, 'data');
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

    public function test_venta_en_dolares_al_tipo_de_cambio_del_dia(): void
    {
        $usd = fn (array $extra = []) => ['moneda' => 'USD', 'items' => [['producto_id' => $this->producto->id, 'cantidad' => 2, 'precio_unitario' => 4]], ...$extra];
        $this->vender($usd())->assertJsonValidationErrors(['moneda' => 'tipo de cambio']);
        $this->llamar('POST', 'empresa/tipos-cambio', ['fecha' => today()->addDay()->toDateString(), 'venta' => 3.75])->assertJsonValidationErrors('fecha');
        $this->llamar('POST', 'empresa/tipos-cambio', ['fecha' => today()->toDateString(), 'venta' => 3.7])->assertCreated();
        $this->llamar('POST', 'empresa/tipos-cambio', ['fecha' => today()->toDateString(), 'venta' => 3.75])->assertOk()->assertJsonPath('data.venta', '3.7500');
        $this->llamar('GET', 'ventas/opciones')->assertJsonPath('data.tipo_cambio', '3.7500');

        // El precio mínimo (S/ 11.80) se compara convertido; la nota de venta no se emite en dólares.
        $this->vender($usd(['items' => [['producto_id' => $this->producto->id, 'cantidad' => 2, 'precio_unitario' => 3]]]), $this->crearUsuarioConRol($this->empresa, 'Vendedor'))
            ->assertJsonValidationErrors(['items.0.precio_unitario' => 'US$ 3.15']);
        $this->llamar('POST', 'ventas/notas-venta', ['almacen_id' => $this->almacen, 'forma_pago' => 'contado', ...$usd()])->assertJsonValidationErrors('moneda');
        $bolsa = $this->producto('BOLSA', ['afecto_icbper' => true, 'precio_venta' => 0.1]);
        $this->stock($bolsa, 5);
        $this->vender($usd(['items' => [['producto_id' => $bolsa->id, 'cantidad' => 1, 'precio_unitario' => 1]]]))->assertJsonValidationErrors(['moneda' => 'ICBPER']);

        $this->vender($usd(['serie_id' => $this->boleta->id, 'envio_modo' => 'resumen']))->assertJsonValidationErrors(['envio_modo' => 'dólares']);

        // Al contado: US$ 8.00 se cobran en soles al tipo de cambio de la venta (S/ 30.00).
        $this->abrirCaja();
        $this->vender($usd(self::pagos(['yape' => 29])))->assertJsonValidationErrors(['pagos' => '30.00']);
        $contado = $this->vender($usd(self::pagos(['yape' => 10.01, 'efectivo' => 19.99])))->assertCreated()
            ->assertJsonPath('data.moneda', 'USD')->assertJsonPath('data.tipo_cambio', '3.7500')->assertJsonPath('data.total', '8.00')->json('data.id');
        $this->procesar($contado);
        $this->assertSame('USD', end($this->recibidos)['tipo_moneda']);
        $cobros = $this->en(fn () => Comprobante::findOrFail($contado)->cobros()->get());
        $this->assertSame(['10.01', '19.99'], $cobros->pluck('monto')->all());
        $this->assertEquals('8.00', $cobros->reduce(fn ($s, $m) => bcadd($s, $m->importe_documento, 2), '0'));

        // Al crédito: la deuda queda en dólares y cada cobro entra a caja en soles.
        $credito = $this->aceptada($usd([...$this->alCredito([[3, 10], [5, 40]]), 'moneda' => 'USD', 'items' => [['producto_id' => $this->producto->id, 'cantidad' => 2, 'precio_unitario' => 4]]]));
        $this->cobrar($credito, 3)->assertCreated()->assertJsonPath('data.monto', '11.25')->assertJsonPath('data.importe_documento', '3.00');
        $this->cobrar($credito, 5.01)->assertJsonValidationErrors(['monto' => 'US$ 5.00']);
        $this->llamar('GET', "cuentas/cobrar/{$credito}")->assertJsonPath('data.saldo', '5.00');
        $this->assertSame('18.75', $this->llamar('GET', 'cuentas/cobrar/resumen')->json('data.total'), 'en soles');

        // Los reportes suman en soles: dos ventas de US$ 8.00 a 3.75.
        $q = 'desde='.today()->toDateString().'&hasta='.today()->toDateString();
        $this->llamar('GET', "reportes/ventas?{$q}&agrupar=dia")->assertJsonPath('data.totales.total', '60.00');
    }
}
