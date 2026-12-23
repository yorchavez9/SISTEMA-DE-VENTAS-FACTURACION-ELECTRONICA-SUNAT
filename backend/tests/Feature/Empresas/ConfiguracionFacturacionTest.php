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

    public function test_contacto_mensajes_y_datos_de_pago_viajan_completos_a_la_api(): void
    {
        $this->verificar();
        $enviados = [];
        Http::fake(function (Request $r) use (&$enviados) {
            $enviados[] = $r->data();

            return Http::response($this->perfil());
        });
        $base = [
            'razon_social' => 'NUEVA SAC', 'direccion' => 'AV 2', 'ubigeo' => '150101', 'departamento' => 'LIMA', 'provincia' => 'LIMA',
            'distrito' => 'LIMA', 'es_agente_retencion' => false, 'es_agente_percepcion' => false, 'boleta_envio_default' => 'individual', 'envio_diferido' => false,
        ];
        $this->llamar('PUT', '', [...$base, 'telefonos' => ['999111222', '999111222']])->assertJsonValidationErrors('telefonos.1');
        $this->llamar('PUT', '', [...$base, 'telefonos' => ['1', '2', '3', '4', '5', '6']])->assertJsonValidationErrors('telefonos');
        $this->llamar('PUT', '', [
            ...$base, 'telefonos' => ['999111222', '01 4445555'], 'emails' => ['ventas@nueva.pe', 'pagos@nueva.pe'], 'mensaje_promocional' => '10% en su próxima compra',
        ])->assertOk()->assertJsonPath('sincronizacion.ok', true)->assertJsonPath('data.telefono', '999111222')->assertJsonPath('data.email', 'ventas@nueva.pe')
            ->assertJsonPath('data.emails.1', 'pagos@nueva.pe');
        $this->assertSame(['999111222', '01 4445555'], $enviados[0]['telefonos']);
        $this->assertSame('10% en su próxima compra', $enviados[0]['mensaje_promocional']);
        $this->assertSame([], $enviados[0]['cuentas_bancarias']);

        $this->llamar('PUT', '/datos-pago', ['cuentas_bancarias' => [['banco' => 'BCP']], 'billeteras_digitales' => []])
            ->assertJsonValidationErrors(['cuentas_bancarias.0.tipo_cuenta', 'cuentas_bancarias.0.moneda', 'cuentas_bancarias.0.numero']);
        $this->llamar('PUT', '/datos-pago', [
            'cuentas_bancarias' => [['banco' => 'BCP', 'tipo_cuenta' => 'Corriente', 'moneda' => 'PEN', 'numero' => '191-1234567-0-12', 'cci' => '', 'titular' => 'NUEVA SAC']],
            'billeteras_digitales' => [['tipo' => 'yape', 'numero' => '999111222']],
        ])->assertOk()->assertJsonPath('data.billeteras_digitales.0.tipo', 'yape');
        $this->assertSame([['banco' => 'BCP', 'tipo_cuenta' => 'Corriente', 'moneda' => 'PEN', 'numero' => '191-1234567-0-12', 'titular' => 'NUEVA SAC']], $enviados[1]['cuentas_bancarias']);
        $this->assertSame('NUEVA SAC', $enviados[1]['razon_social'], 'PUT /empresa recibe el registro completo');
    }

    public function test_usuario_secundario_sol_y_webhook_van_solo_a_la_api(): void
    {
        $this->verificar();
        $enviados = [];
        Http::fake(function (Request $r) use (&$enviados) {
            if ($r->method() === 'PUT') {
                $enviados[] = $r->data();
            }

            return Http::response($this->perfil(['sol_user' => 'MODDATOS', 'tiene_sol_pass' => true, 'webhook_url' => 'https://mi.pe/hook', 'tiene_certificado' => true]));
        });

        $this->llamar('PUT', '/integracion/sol', ['sol_user' => ''])->assertJsonValidationErrors('sol_user');
        $r = $this->llamar('PUT', '/integracion/sol', ['sol_user' => 'VENTAS01', 'sol_pass' => 'clave-sol-9'])->assertOk()->assertJsonPath('data.sol_configurado', true);
        $this->assertStringNotContainsString('clave-sol-9', $r->getContent());
        // Sin clave se cambia solo el usuario: la API conserva la anterior.
        $this->llamar('PUT', '/integracion/sol', ['sol_user' => 'VENTAS02'])->assertOk();
        $this->assertSame([['sol_user' => 'VENTAS01', 'sol_pass' => 'clave-sol-9'], ['sol_user' => 'VENTAS02']], $enviados);
        $this->assertStringNotContainsString('clave-sol-9', IntegracionLog::query()->withoutGlobalScopes()->get()->toJson());

        $this->llamar('PUT', '/integracion/webhook', ['url_webhook' => 'no-es-url'])->assertJsonValidationErrors('url_webhook');
        $this->llamar('PUT', '/integracion/webhook', ['url_webhook' => 'https://mi.pe/hook'])->assertOk();
        $this->assertSame(['url_webhook' => 'https://mi.pe/hook'], $enviados[2]);

        $this->llamar('GET', '/integracion/perfil-api')->assertOk()->assertJsonPath('data.sol_user', 'MODDATOS')
            ->assertJsonPath('data.tiene_sol_pass', true)->assertJsonPath('data.webhook_url', 'https://mi.pe/hook')->assertJsonMissingPath('data.sol_pass');

        $vendedor = $this->crearUsuarioConRol($this->empresa, 'Vendedor');
        $this->actingAs($vendedor)->putJson('/api/empresa/integracion/sol', ['sol_user' => 'X'], $this->headersEmpresa($this->empresa))->assertForbidden();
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
