<?php

namespace Tests\Feature\Compras;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Almacen;
use App\Models\Caja;
use App\Models\Empresa;
use App\Models\EmpresaIntegracion;
use App\Models\LiquidacionCompra;
use App\Models\Producto;
use App\Models\Serie;
use App\Models\Stock;
use App\Models\Tercero;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class LiquidacionesTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://api.facturacion.test/api/v1';

    private Empresa $empresa;

    private User $owner;

    private Almacen $almacen;

    private Tercero $vendedor;

    private Producto $cafe;

    private Serie $serie;

    /** @var list<array<string, mixed>> */
    private array $recibidas = [];

    /** @var array<int, array<string, mixed>> */
    private array $enApi = [];

    /** @var list<array<string, mixed>> */
    private array $reversiones = [];

    /** SUNAT no registra la reversión: el detalle vuelve a «aceptado». */
    private bool $noRevierte = false;

    /** Estados que devuelve el detalle antes del normal, uno por consulta (para probar estados desconocidos). */
    private array $estadosPrevios = [];

    /** Falla del próximo POST: null, 'rechaza', 'pierde' (la crea, pero la respuesta no llega) o 'plazo' (reversión fuera de plazo). */
    private ?string $falla = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.sunat_api.allowed_hosts' => [], 'services.sunat_api.allow_private_hosts' => true]);
        ['empresa' => $this->empresa, 'owner' => $this->owner] = $this->crearEscenario();
        app(EmpresaContext::class)->run($this->empresa, function (): void {
            $this->almacen = Almacen::query()->where('es_principal', true)->firstOrFail();
            $this->almacen->sucursal->update(['direccion' => 'AV. ACOPIO 500, LIMA', 'ubigeo' => '150101']);
            EmpresaIntegracion::query()->firstOrFail()->update(['api_base_url' => self::URL, 'api_key' => 'K', 'api_secret' => 'S', 'estado' => 'verificada']);
            $this->serie = Serie::create(['sucursal_id' => $this->almacen->sucursal_id, 'tipo_comprobante' => '04', 'serie' => 'L001', 'correlativo_actual' => 0, 'activo' => true, 'api_serie_id' => 115]);
            $this->vendedor = Tercero::create(['tipo_doc' => '1', 'num_doc' => '12345678', 'razon_social' => 'JUAN PEREZ AGRICULTOR', 'direccion' => 'CASERIO LOS ANGELES S/N', 'ubigeo' => '150101', 'es_proveedor' => true, 'activo' => true]);
            $this->cafe = Producto::create(['tipo' => 'bien', 'sku' => 'CAFE', 'nombre' => 'Cafe pergamino seco', 'unidad' => 'KGM', 'cod_producto_sunat' => '10101500', 'precio_venta' => 20, 'tip_afe_igv' => '10']);
        });
        $this->simularApi();
    }

    private function llamar(string $metodo, string $ruta, array $datos = [])
    {
        return $this->actingAs($this->owner)->json($metodo, '/api/'.$ruta, $datos, [...$this->headersEmpresa($this->empresa), 'Idempotency-Key' => (string) Str::uuid()]);
    }

    private function liquidar(array $extra = [])
    {
        return $this->llamar('POST', 'compras/liquidaciones', [
            'serie_id' => $this->serie->id, 'almacen_id' => $this->almacen->id, 'tercero_id' => $this->vendedor->id,
            'lugar_direccion' => 'AV. ACOPIO 500, LIMA', 'lugar_ubigeo' => '150101',
            'items' => [['producto_id' => $this->cafe->id, 'cantidad' => 100, 'valor_unitario' => 10]], ...$extra,
        ]);
    }

    private function stock(): string
    {
        return (string) Stock::query()->withoutGlobalScopes()->where(['almacen_id' => $this->almacen->id, 'producto_id' => $this->cafe->id])->value('cantidad');
    }

    /** Respuestas con la forma comprobada en beta (L001-1, 2026-12-22). */
    private function simularApi(): void
    {
        Http::preventStrayRequests();
        Http::fake(function (Request $r) {
            $ruta = Str::after(parse_url($r->url(), PHP_URL_PATH), '/api/v1');
            if ($r->method() === 'POST' && $ruta === '/liquidaciones-compra') {
                $this->recibidas[] = $d = $r->data();
                if ($this->falla === 'rechaza') {
                    $this->falla = null;

                    return Http::response(['estado' => 'error', 'mensaje' => 'Error de validación', 'errores' => ['vendedor.ubigeo' => ['Ubigeo inválido']]], 422);
                }
                $id = count($this->enApi) + 1;
                $valor = array_sum(array_map(fn ($i) => $i['cantidad'] * $i['valor_unitario'], $d['items']));
                $this->enApi[$id] = [
                    'id' => $id, 'serie' => $d['serie'], 'correlativo' => $id, 'vendedor' => $d['vendedor'], 'creado_en' => now()->toIso8601String(),
                    'totales' => ['gravadas' => $valor, 'igv' => round($valor * 0.18, 2), 'sub_total' => round($valor * 1.18, 2), 'base_renta' => $valor,
                        'porcentaje_renta' => 1.5, 'retencion_renta' => round($valor * 0.015, 2), 'neto_a_pagar' => round($valor * 0.985, 2)],
                    'sunat' => ['estado' => 'enviado', 'codigo' => null, 'descripcion' => null],
                ];
                if ($this->falla === 'pierde') {
                    $this->falla = null;
                    throw new ConnectionException('timeout');
                }

                return Http::response(['estado' => 'exito', 'mensaje' => 'Liquidación de compra creada y encolada para envío a SUNAT.', 'datos' => $this->enApi[$id]], 201);
            }
            if ($r->method() === 'GET' && $ruta === '/liquidaciones-compra') {
                return Http::response(['estado' => 'exito', 'datos' => ['datos' => array_values($this->enApi), 'paginacion' => ['total' => count($this->enApi)]]]);
            }
            if (preg_match('#^/liquidaciones-compra/(\d+)/pdf$#', $ruta)) {
                return Http::response('%PDF-1.4', 200, ['Content-Type' => 'application/pdf']);
            }
            if ($ruta === '/liquidaciones-compra/reporte-retenciones') {
                return Http::response(['estado' => 'exito', 'datos' => ['periodo' => $r->data()['periodo'] ?? null, 'liquidaciones' => [],
                    'totales' => ['cantidad' => 1, 'base_imponible_igv' => 1000, 'igv_retenido' => 180, 'base_renta' => 1000, 'renta_retenida' => 15, 'neto_pagado_vendedor' => 985],
                    'nota' => 'Se declara en el Formulario 617.']]);
            }
            if (preg_match('#^/liquidaciones-compra/(\d+)/reversion$#', $ruta, $m)) {
                $this->reversiones[] = $r->data();
                if ($this->falla === 'plazo') {
                    $this->falla = null;

                    return Http::response(['estado' => 'error', 'mensaje' => 'Error de validación', 'errores' => ['fecha' => ['Fuera del plazo de reversión.']]], 422);
                }
                $this->enApi[(int) $m[1]]['sunat']['estado'] = 'anulacion_en_proceso';

                return Http::response(['estado' => 'exito', 'datos' => ['id_liquidacion' => (int) $m[1], 'voided_id' => 15, 'identifier' => 'RR-20261222-001', 'sunat_status' => 'enviado']]);
            }
            if (preg_match('#^/liquidaciones-compra/(\d+)$#', $ruta, $m)) {
                if ($previo = array_shift($this->estadosPrevios)) {
                    return Http::response(['estado' => 'exito', 'datos' => [...$this->enApi[(int) $m[1]], 'sunat' => ['estado' => $previo]]]);
                }
                $actual = $this->enApi[(int) $m[1]]['sunat']['estado'];
                $this->enApi[(int) $m[1]]['sunat'] = ['estado' => $actual === 'anulacion_en_proceso' && ! $this->noRevierte ? 'anulado' : 'aceptado', 'codigo' => '0', 'descripcion' => 'La liquidación ha sido aceptada'];

                return Http::response(['estado' => 'exito', 'datos' => $this->enApi[(int) $m[1]]]);
            }

            return Http::response(['estado' => 'error', 'mensaje' => "No simulado: {$r->method()} {$ruta}"], 500);
        });
    }

    public function test_emite_liquidacion_ingresa_stock_y_guarda_las_retenciones_de_la_api(): void
    {
        // El formulario carga series y almacenes con su dirección (punto de acopio por defecto).
        $this->llamar('GET', 'compras/liquidaciones/opciones')->assertOk()->assertJsonPath('data.series.0.serie', 'L001')
            ->assertJsonStructure(['data' => ['puede_emitir', 'almacenes' => [['id', 'nombre', 'direccion', 'ubigeo']]]]);

        $id = $this->liquidar()->assertCreated()->json('data.id');

        $this->assertSame([
            'serie' => 'L001', 'fecha_emision' => today('America/Lima')->toDateString(), 'tipo_operacion' => '0501',
            'vendedor' => ['tipo_doc' => '1', 'num_doc' => '12345678', 'nombre' => 'JUAN PEREZ AGRICULTOR', 'direccion' => 'CASERIO LOS ANGELES S/N', 'ubigeo' => '150101', 'tipo_domicilio' => '01'],
            'lugar' => ['direccion' => 'AV. ACOPIO 500, LIMA', 'ubigeo' => '150101', 'tipo' => '01'],
            'items' => [['descripcion' => 'Cafe pergamino seco', 'cantidad' => 100.0, 'valor_unitario' => 10.0, 'unidad' => 'KGM', 'cod_producto_sunat' => '10101500', 'tip_afe_igv' => '10']],
        ], $this->recibidas[0]);
        $this->assertSame('100.000000', $this->stock());

        $this->llamar('GET', "compras/liquidaciones/{$id}")->assertOk()
            ->assertJsonPath('data.numero', 'L001-1')->assertJsonPath('data.sunat_estado', 'aceptado')
            ->assertJsonPath('data.total', '1180.00')->assertJsonPath('data.renta', '15.00')->assertJsonPath('data.neto', '985.00');
        $this->assertSame('%PDF-1.4', $this->llamar('GET', "compras/liquidaciones/{$id}/pdf")->assertOk()->getContent());
        // En el kardex entra al costo sin IGV (el IGV retenido es crédito fiscal) y el 13.1 la lista como tipo 04.
        $this->llamar('GET', "inventario/kardex?producto_id={$this->cafe->id}&almacen_id={$this->almacen->id}")->assertOk()
            ->assertJsonPath('data.0.motivo', 'compra')->assertJsonPath('data.0.documento.numero', 'L001-1')->assertJsonPath('data.0.costo_unitario', '10.000000');
        $periodo = today('America/Lima')->format('Y-m');
        $this->llamar('GET', "reportes/kardex-sunat?periodo={$periodo}&almacen_id={$this->almacen->id}")->assertOk()
            ->assertJsonFragment(['tipo_documento' => '04', 'serie' => 'L001', 'numero' => '1']);
        $this->llamar('GET', 'compras/liquidaciones?search=L001-1')->assertOk()->assertJsonCount(1, 'data');
        // Aceptada por SUNAT ya no se descarta.
        $this->llamar('POST', "compras/liquidaciones/{$id}/descartar")->assertUnprocessable();
    }

    public function test_valida_vendedor_y_productos(): void
    {
        $ruc = app(EmpresaContext::class)->run($this->empresa, fn () => Tercero::create(['tipo_doc' => '6', 'num_doc' => '20100070970', 'razon_social' => 'EMPRESA SAC', 'direccion' => 'AV 1', 'ubigeo' => '150101', 'es_proveedor' => true, 'activo' => true]));
        $this->liquidar(['tercero_id' => $ruc->id])->assertJsonValidationErrors(['tercero_id' => 'sin RUC']);
        $this->vendedor->update(['ubigeo' => null]);
        $this->liquidar()->assertJsonValidationErrors(['tercero_id' => 'ubigeo']);
        $this->vendedor->update(['ubigeo' => '150101']);
        $this->cafe->update(['tip_afe_igv' => '20']);
        $this->liquidar()->assertJsonValidationErrors(['items' => 'gravados']);
        $this->assertSame([], $this->recibidas);
        $this->assertSame(0, LiquidacionCompra::query()->withoutGlobalScopes()->count());
    }

    public function test_rechazada_por_la_api_se_descarta_y_retira_el_stock(): void
    {
        $this->falla = 'rechaza';
        $id = $this->liquidar()->assertCreated()->json('data.id');
        $this->llamar('GET', "compras/liquidaciones/{$id}")->assertJsonPath('data.sunat_estado', 'error')->assertJsonPath('data.envio_error', fn ($e) => str_contains($e, 'Ubigeo inválido'));
        $this->assertSame('100.000000', $this->stock());

        $this->llamar('POST', "compras/liquidaciones/{$id}/descartar")->assertOk()->assertJsonPath('data.sunat_estado', 'descartado');
        $this->assertSame('0.000000', $this->stock());
        $this->llamar('POST', "compras/liquidaciones/{$id}/descartar")->assertUnprocessable();
    }

    public function test_respuesta_perdida_se_adopta_sin_duplicar(): void
    {
        $this->falla = 'pierde';
        $id = $this->liquidar()->assertCreated()->json('data.id');
        $this->assertSame('por_enviar', LiquidacionCompra::query()->withoutGlobalScopes()->find($id)->sunat_estado);

        $this->llamar('POST', "compras/liquidaciones/{$id}/reintentar")->assertOk();
        $this->assertCount(1, $this->recibidas); // la encontró en la API, no la volvió a crear
        $this->llamar('GET', "compras/liquidaciones/{$id}")->assertJsonPath('data.numero', 'L001-1')->assertJsonPath('data.neto', '985.00');
    }

    private function abrirCaja(float $monto): void
    {
        $caja = app(EmpresaContext::class)->run($this->empresa, fn () => Caja::query()->firstOrFail());
        $this->llamar('POST', 'caja/turnos', ['caja_id' => $caja->id, 'monto_apertura' => $monto])->assertCreated();
    }

    public function test_paga_el_neto_al_vendedor_y_ya_no_se_revierte(): void
    {
        $id = $this->liquidar()->assertCreated()->json('data.id');
        $this->llamar('GET', "compras/liquidaciones/{$id}")->assertJsonPath('data.sunat_estado', 'aceptado');
        $this->abrirCaja(500);
        $this->llamar('POST', "compras/liquidaciones/{$id}/pagar", ['metodo' => 'efectivo'])->assertJsonValidationErrors('metodo'); // solo hay S/ 500
        $this->llamar('POST', "compras/liquidaciones/{$id}/pagar", ['metodo' => 'transferencia', 'referencia' => 'OP-001'])->assertOk();
        $this->llamar('GET', "compras/liquidaciones/{$id}")->assertJsonPath('data.pagos.0.monto', '985.00')->assertJsonPath('data.pagos.0.metodo', 'transferencia');
        $this->llamar('POST', "compras/liquidaciones/{$id}/pagar", ['metodo' => 'transferencia'])->assertUnprocessable();
        $this->llamar('POST', "compras/liquidaciones/{$id}/revertir", ['causal' => 'producto', 'motivo' => 'Error en la descripcion'])->assertUnprocessable();
        $this->assertSame([], $this->reversiones);
    }

    public function test_revierte_ante_sunat_y_retira_el_stock(): void
    {
        $id = $this->liquidar()->assertCreated()->json('data.id');
        $this->llamar('GET', "compras/liquidaciones/{$id}")->assertJsonPath('data.sunat_estado', 'aceptado');

        // Fuera de plazo: la API no la registra y la mercadería se queda.
        $this->falla = 'plazo';
        $this->llamar('POST', "compras/liquidaciones/{$id}/revertir", ['causal' => 'producto', 'motivo' => 'Error en la descripcion'])
            ->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'Fuera del plazo'));
        $this->assertSame(['aceptado', '100.000000'], [LiquidacionCompra::query()->withoutGlobalScopes()->find($id)->sunat_estado, $this->stock()]);

        $this->llamar('POST', "compras/liquidaciones/{$id}/revertir", ['causal' => 'otra', 'motivo' => 'x'])->assertJsonValidationErrors(['causal', 'motivo']);
        $this->llamar('POST', "compras/liquidaciones/{$id}/revertir", ['causal' => 'producto', 'motivo' => 'Error en la descripcion'])
            ->assertOk()->assertJsonPath('data.reversion_ticket', 'RR-20261222-001'); // con la cola síncrona ya consultó el estado
        $this->assertSame(['causal' => 'producto', 'motivo' => 'Error en la descripcion'], $this->reversiones[1]);
        $this->assertSame('0.000000', $this->stock());
        Cache::flush();
        $this->llamar('GET', "compras/liquidaciones/{$id}")->assertJsonPath('data.sunat_estado', 'anulado');
        $this->assertSame('0.000000', $this->stock());
    }

    public function test_reporte_de_retenciones_del_periodo(): void
    {
        $id = $this->liquidar()->assertCreated()->json('data.id');
        $this->llamar('GET', "compras/liquidaciones/{$id}")->assertJsonPath('data.sunat_estado', 'aceptado');
        $periodo = today('America/Lima')->format('Y-m');
        $this->llamar('GET', "compras/liquidaciones/retenciones?periodo={$periodo}")->assertOk()
            ->assertJsonPath('data.totales.renta_retenida', 15)->assertJsonPath('data.nota', 'Se declara en el Formulario 617.')
            ->assertJsonCount(1, 'data.liquidaciones');
    }

    public function test_reversion_no_registrada_devuelve_la_mercaderia(): void
    {
        $id = $this->liquidar()->assertCreated()->json('data.id');
        $this->llamar('GET', "compras/liquidaciones/{$id}")->assertJsonPath('data.sunat_estado', 'aceptado');
        $this->noRevierte = true;
        $this->llamar('POST', "compras/liquidaciones/{$id}/revertir", ['causal' => 'producto', 'motivo' => 'Error en la descripcion'])->assertOk();

        $this->llamar('GET', "compras/liquidaciones/{$id}")->assertJsonPath('data.sunat_estado', 'aceptado')
            ->assertJsonPath('data.envio_error', fn ($e) => str_contains($e, 'sigue vigente'));
        $this->assertSame('100.000000', $this->stock());
    }

    public function test_estado_desconocido_durante_la_reversion_no_pierde_la_mercaderia(): void
    {
        $id = $this->liquidar()->assertCreated()->json('data.id');
        $this->llamar('GET', "compras/liquidaciones/{$id}")->assertJsonPath('data.sunat_estado', 'aceptado');
        $this->noRevierte = true;
        $this->estadosPrevios = ['procesando_rr'];
        $this->llamar('POST', "compras/liquidaciones/{$id}/revertir", ['causal' => 'producto', 'motivo' => 'Error en la descripcion'])->assertOk();
        $this->assertSame(['anulando', '0.000000'], [LiquidacionCompra::query()->withoutGlobalScopes()->find($id)->sunat_estado, $this->stock()]);

        Cache::flush();
        $this->llamar('GET', "compras/liquidaciones/{$id}")->assertJsonPath('data.sunat_estado', 'aceptado');
        $this->assertSame('100.000000', $this->stock());
    }
}
