<?php

namespace Tests\Feature\Terceros;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Empresa;
use App\Models\EmpresaIntegracion;
use App\Models\IntegracionLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TercerosTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'eyJ.token-secreto.xyz';

    private const RUC = '20131312955';

    private Empresa $empresa;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        ['empresa' => $this->empresa, 'owner' => $this->owner] = $this->crearEscenario();
        Http::preventStrayRequests();
    }

    private function llamar(string $metodo, string $ruta, array $datos = [], ?User $user = null)
    {
        return $this->actingAs($user ?? $this->owner)->json($metodo, '/api/'.$ruta, $datos, $this->headersEmpresa($this->empresa));
    }

    private function en(callable $f): mixed
    {
        return app(EmpresaContext::class)->run($this->empresa, $f);
    }

    private function conToken(): void
    {
        $this->en(fn () => EmpresaIntegracion::query()->firstOrFail()->update(['consulta_token' => self::TOKEN]));
    }

    private function datos(array $extra = []): array
    {
        return [
            'tipo_doc' => '6', 'num_doc' => self::RUC, 'razon_social' => 'SUNAT', 'es_cliente' => true, 'es_proveedor' => false,
            'es_agente_retencion' => false, 'es_agente_percepcion' => false, 'dias_credito' => 0, 'activo' => true, ...$extra,
        ];
    }

    public function test_token_se_comprueba_se_cifra_y_no_se_devuelve(): void
    {
        Http::fake(['dniruc.apisperu.com/*' => Http::response(['ruc' => $this->empresa->ruc, 'razonSocial' => 'MI EMPRESA'])]);

        $r = $this->llamar('PUT', 'empresa/consulta-token', ['token' => self::TOKEN])->assertOk()->assertJsonPath('data.configurado', true);
        $this->assertStringNotContainsString(self::TOKEN, $r->getContent());
        Http::assertSent(fn ($q) => $q->url() === 'https://dniruc.apisperu.com/api/v1/ruc/'.$this->empresa->ruc.'?token='.self::TOKEN);

        $guardado = DB::table('empresa_integraciones')->where('empresa_id', $this->empresa->id)->value('consulta_token');
        $this->assertNotSame(self::TOKEN, $guardado);
        $this->assertSame(self::TOKEN, decrypt($guardado, false));
        $this->assertStringNotContainsString(self::TOKEN, DB::table('integracion_logs')->get()->toJson().DB::table('activity_log')->get()->toJson());

        $this->assertStringNotContainsString(self::TOKEN, $this->llamar('GET', 'empresa/integracion')->getContent());
        $this->llamar('DELETE', 'empresa/consulta-token')->assertOk()->assertJsonPath('data.configurado', false);
    }

    public function test_token_rechazado_o_sin_conexion_conserva_el_anterior(): void
    {
        $this->conToken();
        Http::fake(['*' => Http::sequence()
            ->push(['status' => 'error', 'message' => 'Token not found.'], 401)
            ->pushFailedConnection('cURL error https://dniruc.apisperu.com/?token=NUEVO')]);

        $this->llamar('PUT', 'empresa/consulta-token', ['token' => 'NUEVO'])->assertJsonValidationErrors('token');
        $r = $this->llamar('PUT', 'empresa/consulta-token', ['token' => 'NUEVO'])->assertStatus(503);
        $this->assertStringNotContainsString('NUEVO', $r->getContent());
        $this->assertSame(self::TOKEN, $this->en(fn () => EmpresaIntegracion::query()->sole()->consulta_token));
    }

    public function test_consulta_ruc_y_dni(): void
    {
        $this->conToken();
        Http::fake([
            '*/ruc/*' => Http::response([
                'ruc' => self::RUC, 'razonSocial' => 'SUNAT', 'nombreComercial' => '-', 'telefonos' => [], 'estado' => 'ACTIVO',
                'condicion' => 'HABIDO', 'direccion' => 'AV. GARCILASO 1472', 'departamento' => 'LIMA', 'provincia' => 'LIMA',
                'distrito' => 'LIMA', 'ubigeo' => '150101', 'capital' => null,
            ]),
            '*/dni/*' => Http::response(['dni' => '12345678', 'nombres' => 'ANA', 'apellidoPaterno' => 'RIOS', 'apellidoMaterno' => '', 'codVerifica' => '1']),
        ]);

        $this->llamar('GET', 'terceros/consulta-documento?tipo_doc=6&num_doc='.self::RUC)->assertOk()
            ->assertJsonPath('data.razon_social', 'SUNAT')->assertJsonPath('data.nombre_comercial', null)
            ->assertJsonPath('data.ubigeo', '150101')->assertJsonPath('data.condicion_ruc', 'HABIDO');
        $this->llamar('GET', 'terceros/consulta-documento?tipo_doc=1&num_doc=12345678')->assertOk()->assertJsonPath('data.razon_social', 'RIOS ANA');

        $logs = $this->en(fn () => IntegracionLog::all());
        $this->assertCount(2, $logs);
        $this->assertStringNotContainsString('12345678', $logs->toJson());
        $this->assertStringNotContainsString('RIOS', $logs->toJson());
    }

    public function test_consulta_errores(): void
    {
        $this->llamar('GET', 'terceros/consulta-documento?tipo_doc=1&num_doc=12345678')->assertUnprocessable()->assertJsonPath('code', 'consulta_sin_configurar');
        $this->conToken();
        Http::fake(['*' => Http::sequence()
            ->push(['success' => false, 'message' => 'No se encontraron resultados.'])
            ->push(['message' => 'x'], 403)
            ->push('<html>', 500)
            ->push(['message' => 'x'], 429)]);

        // Los números inválidos no gastan consultas.
        $this->llamar('GET', 'terceros/consulta-documento?tipo_doc=6&num_doc=20131312954')->assertJsonValidationErrors('num_doc');
        $this->llamar('GET', 'terceros/consulta-documento?tipo_doc=1&num_doc=1/../../x')->assertJsonValidationErrors('num_doc');
        Http::assertNothingSent();

        foreach ([[422, 'consulta_no_encontrado'], [422, 'consulta_token'], [503, 'consulta_no_disponible'], [503, 'consulta_no_disponible']] as [$status, $codigo]) {
            $this->llamar('GET', 'terceros/consulta-documento?tipo_doc=1&num_doc=12345678')->assertStatus($status)->assertJsonPath('code', $codigo);
        }
    }

    public function test_crud_validacion_y_filtro_por_rol(): void
    {
        $id = $this->llamar('POST', 'terceros', $this->datos())->assertCreated()->json('data.id');
        $this->llamar('POST', 'terceros', $this->datos())->assertJsonValidationErrors('num_doc');
        $this->llamar('POST', 'terceros', $this->datos(['num_doc' => '20131312954']))->assertJsonValidationErrors('num_doc');
        $dni = ['tipo_doc' => '1', 'num_doc' => '12345678', 'es_cliente' => false];
        $this->llamar('POST', 'terceros', $this->datos([...$dni, 'num_doc' => '123']))->assertJsonValidationErrors('num_doc');
        $this->llamar('POST', 'terceros', $this->datos($dni))->assertJsonValidationErrors('es_proveedor');
        $this->llamar('POST', 'terceros', $this->datos([...$dni, 'es_proveedor' => true]))->assertCreated();

        $this->llamar('GET', 'terceros?rol=cliente')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
        $this->llamar('GET', 'terceros?search=12345678')->assertOk()->assertJsonCount(1, 'data');
        $this->llamar('PUT', "terceros/{$id}", $this->datos(['razon_social' => 'NUEVO', 'limite_credito' => '500.50']))
            ->assertOk()->assertJsonPath('data.limite_credito', '500.50');
        $this->llamar('DELETE', "terceros/{$id}")->assertOk();
        $this->llamar('GET', 'terceros')->assertJsonCount(1, 'data');
    }

    public function test_aislamiento_entre_empresas_y_permisos(): void
    {
        $id = $this->llamar('POST', 'terceros', $this->datos())->json('data.id');
        $this->conToken();
        ['empresa' => $otra, 'owner' => $otroOwner] = $this->crearEscenario('20100000002');
        $h = $this->headersEmpresa($otra);

        $this->actingAs($otroOwner)->getJson('/api/terceros', $h)->assertOk()->assertJsonCount(0, 'data');
        $this->putJson("/api/terceros/{$id}", $this->datos(), $h)->assertNotFound();
        $this->deleteJson("/api/terceros/{$id}", [], $h)->assertNotFound();
        $this->postJson('/api/terceros', $this->datos(), $h)->assertCreated();
        $this->getJson('/api/empresa/consulta-token', $h)->assertOk()->assertJsonPath('data.configurado', false);
        $this->getJson('/api/terceros/consulta-documento?tipo_doc=1&num_doc=12345678', $h)->assertJsonPath('code', 'consulta_sin_configurar');

        $vendedor = $this->crearUsuarioConRol($this->empresa, 'Vendedor');
        $this->llamar('GET', 'terceros', [], $vendedor)->assertOk();
        $this->llamar('DELETE', "terceros/{$id}", [], $vendedor)->assertForbidden();
        $this->llamar('PUT', 'empresa/consulta-token', ['token' => 'x'], $vendedor)->assertForbidden();
    }
}
