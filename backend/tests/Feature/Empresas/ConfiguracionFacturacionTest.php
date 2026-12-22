<?php

namespace Tests\Feature\Empresas;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Empresa;
use App\Models\EmpresaIntegracion;
use App\Models\IntegracionLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ConfiguracionFacturacionTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://api.facturacion.test/api/v1';

    private Empresa $empresa;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.sunat_api.allowed_hosts' => [], 'services.sunat_api.allow_private_hosts' => true]);
        ['empresa' => $this->empresa, 'owner' => $this->owner] = $this->crearEscenario();
        Http::preventStrayRequests();
    }

    private function integracion(): EmpresaIntegracion
    {
        return app(EmpresaContext::class)->run($this->empresa, fn () => EmpresaIntegracion::query()->firstOrFail());
    }

    private function verificar(): void
    {
        app(EmpresaContext::class)->run($this->empresa, fn () => EmpresaIntegracion::query()->firstOrFail()->update([
            'api_base_url' => self::URL, 'api_key' => 'KEY-1234', 'api_secret' => 'SECRET-456', 'estado' => 'verificada',
        ]));
    }

    private function perfil(array $datos = []): array
    {
        return ['estado' => 'exito', 'mensaje' => 'OK', 'datos' => [
            'ruc' => $this->empresa->ruc, 'tax_regime' => 'mype', 'entorno' => 'beta', 'tasa_igv_vigente' => 18, ...$datos,
        ]];
    }

    private function llamar(string $metodo, string $ruta, array $datos = [])
    {
        return $this->actingAs($this->owner)->json($metodo, '/api/empresa'.$ruta, $datos, $this->headersEmpresa($this->empresa));
    }

    private function credenciales(): array
    {
        return ['api_base_url' => self::URL, 'api_key' => 'KEY-1234', 'api_secret' => 'SECRET-456'];
    }

    public function test_conectar_verifica_guarda_y_adopta_el_regimen_sin_exponer_secretos(): void
    {
        Http::fake([self::URL.'/empresa' => Http::response($this->perfil())]);

        $r = $this->llamar('PUT', '/integracion', $this->credenciales())->assertOk()
            ->assertJsonPath('data.estado', 'verificada')
            ->assertJsonPath('data.tax_regime', 'mype')
            ->assertJsonPath('data.tasa_igv_vigente', 18);

        $this->assertStringNotContainsString('SECRET-456', $r->getContent());
        $this->assertStringNotContainsString('KEY-1234', $r->getContent());
        $this->assertSame('SECRET-456', $this->integracion()->api_secret);
    }

    public function test_rechaza_credenciales_de_otro_ruc(): void
    {
        Http::fake([self::URL.'/empresa' => Http::response($this->perfil(['ruc' => '20999999999']))]);

        $this->llamar('PUT', '/integracion', $this->credenciales())->assertUnprocessable()->assertJsonValidationErrors('api_key');
        $this->assertFalse($this->integracion()->tieneCredenciales());
    }

    public function test_credenciales_invalidas_responden_422_y_no_cierran_la_sesion(): void
    {
        Http::fake([self::URL.'/empresa' => Http::response(['estado' => 'error', 'mensaje' => 'Inválidas'], 401)]);

        $this->llamar('PUT', '/integracion', $this->credenciales())->assertStatus(422)->assertJsonPath('code', 'api_credenciales');
        $this->assertSame('sin_configurar', $this->integracion()->estado);
    }

    public function test_probar_no_invalida_por_una_caida_temporal(): void
    {
        $this->verificar();
        Http::fake([self::URL.'/empresa' => Http::sequence()->push('', 503)->push(['estado' => 'error'], 401)]);

        $this->llamar('POST', '/integracion/probar')->assertOk()->assertJsonPath('conexion.ok', false)->assertJsonPath('data.estado', 'verificada');
        $this->llamar('POST', '/integracion/probar')->assertOk()->assertJsonPath('data.estado', 'error');
    }

    public function test_registrar_guarda_credenciales_y_no_filtra_sol_ni_certificado(): void
    {
        Http::fake([self::URL.'/registro' => Http::response([
            'estado' => 'exito', 'datos' => ['credenciales' => ['api_key' => 'NUEVA-KEY', 'api_secret' => 'NUEVO-SECRET']],
        ], 201)]);

        $this->llamar('POST', '/integracion/registrar', [
            'api_base_url' => self::URL, 'direccion' => 'AV 1', 'ubigeo' => '150101', 'departamento' => 'LIMA', 'provincia' => 'LIMA',
            'distrito' => 'LIMA', 'sol_user' => 'USUARIOSOL', 'sol_pass' => 'CLAVESOL', 'contrasena_certificado' => 'CLAVECERT',
            'certificado' => UploadedFile::fake()->createWithContent('cert.pfx', 'BINARIO'),
            'tax_regime' => 'general', 'plan' => 'free', 'entorno' => 'beta',
        ])->assertOk()->assertJsonPath('credenciales.api_secret', 'NUEVO-SECRET')->assertJsonPath('data.sol_configurado', true);

        Http::assertSent(fn (Request $r) => ! $r->hasHeader('X-Api-Key') && $r->isMultipart());
        $this->assertSame('NUEVO-SECRET', $this->integracion()->api_secret);

        $log = json_encode(IntegracionLog::withoutGlobalScopes()->get()->toArray()).json_encode(\DB::table('activity_log')->get());
        foreach (['USUARIOSOL', 'CLAVESOL', 'CLAVECERT', 'NUEVO-SECRET', 'NUEVA-KEY'] as $secreto) {
            $this->assertStringNotContainsString($secreto, $log);
        }
    }

    public function test_regimen_solo_cambia_si_la_api_acepta(): void
    {
        $this->verificar();
        Http::fake([self::URL.'/empresa' => Http::response(['estado' => 'error', 'mensaje' => 'No permitido'], 422)]);

        $this->llamar('PUT', '/integracion/regimen', ['tax_regime' => 'rer'])->assertUnprocessable();
        $this->assertSame('general', $this->empresa->fresh()->tax_regime);

        $this->llamar('PUT', '/integracion/regimen', ['tax_regime' => 'rus'])->assertJsonValidationErrors('nrus_categoria');
    }

    public function test_cambiar_a_rus_envia_solo_campos_documentados(): void
    {
        $this->verificar();
        Http::fake([self::URL.'/empresa' => Http::response($this->perfil(['tax_regime' => 'rus', 'tasa_igv_vigente' => 0]))]);

        $this->llamar('PUT', '/integracion/regimen', ['tax_regime' => 'rus', 'nrus_categoria' => '1'])
            ->assertOk()->assertJsonPath('data.nrus_categoria', '1')->assertJsonPath('data.tasa_igv_vigente', 0);

        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r->data() === ['tax_regime' => 'rus', 'nrus_categoria' => '1']);
    }

    public function test_plan_de_la_api_es_de_solo_lectura(): void
    {
        $this->llamar('GET', '/integracion/suscripcion')->assertConflict();
        $this->verificar();
        $suscripcion = ['id' => 5, 'plan' => ['slug' => 'free', 'nombre' => 'Gratis'], 'estado' => 'active', 'ciclo_facturacion' => 'monthly', 'fin_periodo_actual' => '2027-12-21T12:12:20+00:00'];
        $uso = ['plan' => ['slug' => 'free'], 'usage' => ['documents_month' => ['current' => 34, 'limit' => 30, 'unlimited' => false], 'sucursales' => ['current' => 1, 'limit' => 1]]];
        Http::fake([
            self::URL.'/suscripcion' => Http::response(['estado' => 'exito', 'datos' => ['suscripcion' => $suscripcion, 'uso' => $uso]]),
            self::URL.'/suscripcion/pagos' => Http::sequence()->push(['estado' => 'exito', 'datos' => [['monto' => 49, 'fecha' => '2026-12-01']]])->push('', 500),
        ]);

        $this->llamar('GET', '/integracion/suscripcion')->assertOk()
            ->assertJsonPath('data.suscripcion.plan.nombre', 'Gratis')->assertJsonPath('data.uso.usage.documents_month.current', 34)
            ->assertJsonPath('data.pagos', [['monto' => 49, 'fecha' => '2026-12-01']]);
        // Si fallan los pagos, el resto se muestra igual.
        $this->llamar('GET', '/integracion/suscripcion')->assertOk()->assertJsonPath('data.pagos', null);
        Http::assertNotSent(fn (Request $r) => $r->method() !== 'GET');
    }

    public function test_regimen_exige_integracion_verificada(): void
    {
        $this->llamar('PUT', '/integracion/regimen', ['tax_regime' => 'mype'])->assertConflict()->assertJsonPath('code', 'integracion_no_configurada');
    }

    public function test_vendedor_no_puede_ver_ni_cambiar_la_integracion(): void
    {
        $vendedor = $this->crearUsuarioConRol($this->empresa, 'Vendedor');
        $this->actingAs($vendedor)->getJson('/api/empresa/integracion', $this->headersEmpresa($this->empresa))->assertForbidden();
        $this->actingAs($vendedor)->putJson('/api/empresa/integracion', $this->credenciales(), $this->headersEmpresa($this->empresa))->assertForbidden();
    }

    public function test_actualiza_datos_de_empresa_y_logo(): void
    {
        Storage::fake();
        $datos = [
            'razon_social' => 'NUEVA SAC', 'direccion' => 'AV 2', 'ubigeo' => '150101', 'departamento' => 'LIMA', 'provincia' => 'LIMA',
            'distrito' => 'LIMA', 'es_agente_retencion' => true, 'es_agente_percepcion' => false,
            'boleta_envio_default' => 'resumen', 'envio_diferido' => false, 'ruc' => '20999999999',
        ];
        $this->llamar('PUT', '', $datos)->assertOk()->assertJsonPath('data.boleta_envio_default', 'resumen')
            ->assertJsonPath('data.ruc', $this->empresa->ruc)->assertJsonPath('sincronizacion', null);

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $this->llamar('POST', '/logo', ['logo' => UploadedFile::fake()->createWithContent('logo.png', $png)])
            ->assertOk()->assertJsonPath('data.tiene_logo', true);
        $this->llamar('GET', '/logo')->assertOk();
    }

    public function test_icono_del_sistema_se_sube_se_reemplaza_y_se_quita_sin_ir_a_la_api(): void
    {
        Storage::fake();
        $this->verificar(); // aunque haya API conectada, el icono no se le envía (preventStrayRequests)

        $this->llamar('POST', '/icono', ['icono' => UploadedFile::fake()->image('chico.png', 16, 16)])->assertJsonValidationErrors('icono');
        $this->llamar('POST', '/icono', ['icono' => UploadedFile::fake()->image('icono.png', 64, 64)])
            ->assertOk()->assertJsonPath('data.tiene_icono', true)->assertJsonPath('data.tiene_logo', false);
        $primero = $this->empresa->refresh()->icono_path;
        Storage::assertExists($primero);
        $this->llamar('GET', '/icono')->assertOk();
        $version = $this->actingAs($this->owner)->getJson('/api/auth/me', $this->headersEmpresa($this->empresa))->json('data.empresa_activa.icono_version');
        $this->assertSame(pathinfo($primero, PATHINFO_FILENAME), $version);

        // Reemplazar borra el archivo anterior.
        $this->llamar('POST', '/icono', ['icono' => UploadedFile::fake()->image('otro.webp', 128, 128)])->assertOk();
        Storage::assertMissing($primero);

        $this->llamar('DELETE', '/icono')->assertOk()->assertJsonPath('data.tiene_icono', false);
        $this->assertNull($this->empresa->refresh()->icono_path);
        $this->llamar('GET', '/icono')->assertNotFound();

        $vendedor = $this->crearUsuarioConRol($this->empresa, 'Vendedor', 'vendedor@icono.test');
        $this->actingAs($vendedor)->json('POST', '/api/empresa/icono', ['icono' => UploadedFile::fake()->image('x.png', 64, 64)], $this->headersEmpresa($this->empresa))
            ->assertForbidden();
    }
}
