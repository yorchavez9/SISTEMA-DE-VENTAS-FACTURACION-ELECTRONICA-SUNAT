<?php

namespace Tests\Feature\Core;

use App\Core\Tenancy\EmpresaContext;
use App\Integrations\SunatApi\Exceptions\IntegracionNoConfiguradaException;
use App\Integrations\SunatApi\Resources\EmpresaApi;
use App\Integrations\SunatApi\ResultadoApi;
use App\Integrations\SunatApi\SunatApiFactory;
use App\Models\Empresa;
use App\Models\EmpresaIntegracion;
use App\Models\IntegracionLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SunatApiClientTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://api.facturacion.test/api/v1';

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.sunat_api.allowed_hosts' => [], 'services.sunat_api.allow_private_hosts' => true]);
        ['empresa' => $this->empresa] = $this->crearEscenario();
        app(EmpresaContext::class)->set($this->empresa);
    }

    private function configurar(string $estado = EmpresaIntegracion::ESTADO_VERIFICADA): void
    {
        EmpresaIntegracion::query()->firstOrFail()->update([
            'api_base_url' => self::URL, 'api_key' => 'KEY-123', 'api_secret' => 'SECRET-456', 'estado' => $estado,
        ]);
    }

    public function test_envia_credenciales_de_la_empresa_y_normaliza_respuesta(): void
    {
        $this->configurar();
        Http::fake([self::URL.'/empresa' => Http::response([
            'estado' => 'exito', 'mensaje' => 'OK', 'datos' => ['ruc' => '20100000001', 'tax_regime' => 'general'],
        ])]);

        $r = (new EmpresaApi(app(SunatApiFactory::class)->actual()))->perfil();

        $this->assertTrue($r->ok());
        $this->assertSame('20100000001', $r->dato('ruc'));
        Http::assertSent(fn (Request $req) => $req->hasHeader('X-Api-Key', 'KEY-123')
            && $req->hasHeader('X-Api-Secret', 'SECRET-456')
            && $req->url() === self::URL.'/empresa');

        $log = IntegracionLog::query()->sole();
        $this->assertSame('ok', $log->resultado);
        $this->assertSame($r->correlationId, $log->correlation_id);
    }

    public function test_secretos_cifrados_en_bd(): void
    {
        $this->configurar();

        $crudo = \DB::table('empresa_integraciones')->where('empresa_id', $this->empresa->id)->value('api_secret');
        $this->assertNotSame('SECRET-456', $crudo);
    }

    public function test_clasifica_errores(): void
    {
        $this->configurar();
        $client = app(SunatApiFactory::class)->actual();

        Http::fake([
            self::URL.'/a' => Http::response(['estado' => 'error', 'mensaje' => 'Datos inválidos', 'errores' => ['serie' => ['req']]], 422),
            self::URL.'/b' => Http::response(['estado' => 'error'], 401),
            self::URL.'/c' => Http::response('Bad gateway', 502),
            self::URL.'/d' => Http::response(['estado' => 'error', 'mensaje' => 'x'], 200),
        ]);

        $this->assertSame(ResultadoApi::Validacion, $client->get('/a')->resultado);
        $this->assertSame(['serie' => ['req']], $client->get('/a')->errores);
        $this->assertSame(ResultadoApi::Credenciales, $client->get('/b')->resultado);
        $this->assertTrue($client->get('/c')->esReintentable());
        $this->assertSame(ResultadoApi::Validacion, $client->get('/d')->resultado);
    }

    public function test_limite_del_plan_no_se_confunde_con_caida_ni_credenciales(): void
    {
        $this->configurar();
        $client = app(SunatApiFactory::class)->actual();

        // Respuestas de CheckDocumentLimit en la API; un 429 de throttle sin codigo_error sigue siendo pasajero.
        Http::fake([
            self::URL.'/cupo' => Http::response(['estado' => 'error', 'mensaje' => 'Has alcanzado el limite de documentos SUNAT (20/20 por mes).', 'codigo_error' => 'limite_alcanzado'], 429),
            self::URL.'/vencida' => Http::response(['estado' => 'error', 'codigo_error' => 'suscripcion_vencida'], 403),
            self::URL.'/throttle' => Http::response(['message' => 'Too Many Attempts.'], 429),
        ]);

        $cupo = $client->get('/cupo');
        $this->assertSame(ResultadoApi::Cupo, $cupo->resultado);
        $this->assertFalse($cupo->esReintentable());
        $this->assertStringContainsString('20/20', $cupo->mensajeError());
        $this->assertSame(ResultadoApi::Cupo, $client->get('/vencida')->resultado);
        $this->assertTrue($client->get('/throttle')->esReintentable());
    }

    public function test_error_de_conexion_es_transitorio(): void
    {
        $this->configurar();
        Http::fake(fn () => throw new ConnectionException('timeout'));

        $r = app(SunatApiFactory::class)->actual()->get('/sunat/estado');

        $this->assertSame(ResultadoApi::Transitorio, $r->resultado);
        $this->assertSame('transitorio', IntegracionLog::query()->sole()->resultado);
    }

    public function test_log_no_guarda_secretos(): void
    {
        $this->configurar();
        Http::fake(['*' => Http::response(['estado' => 'exito', 'datos' => ['api_secret' => 'NUEVO-SECRETO']])]);

        app(SunatApiFactory::class)->actual()->put('/empresa', ['sol_pass' => 'CLAVE-SOL', 'razon_social' => 'X']);

        $log = IntegracionLog::query()->sole();
        $this->assertSame('***', $log->request['sol_pass']);
        $this->assertSame('X', $log->request['razon_social']);
        $this->assertStringNotContainsString('NUEVO-SECRETO', $log->response);
    }

    public function test_sin_integracion_verificada_no_hay_cliente(): void
    {
        $this->configurar(EmpresaIntegracion::ESTADO_SIN_CONFIGURAR);

        $this->expectException(IntegracionNoConfiguradaException::class);
        app(SunatApiFactory::class)->actual();
    }

    public function test_rechaza_rutas_inseguras(): void
    {
        $this->configurar();

        $this->expectException(\InvalidArgumentException::class);
        app(SunatApiFactory::class)->actual()->get('https://otro.host/x');
    }
}
