<?php

namespace Tests\Feature\Ventas;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Empresa;
use App\Models\EmpresaIntegracion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ConsultaCpeTest extends TestCase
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
        app(EmpresaContext::class)->run($this->empresa, fn () => EmpresaIntegracion::query()->firstOrFail()
            ->update(['api_base_url' => self::URL, 'api_key' => 'K', 'api_secret' => 'S', 'estado' => 'verificada']));
    }

    private function llamar(string $metodo, string $ruta, array $datos = [], ?User $user = null)
    {
        return $this->actingAs($user ?? $this->owner)->json($metodo, '/api/facturacion/consultas/'.$ruta, $datos, $this->headersEmpresa($this->empresa));
    }

    public function test_consulta_el_estado_con_los_parametros_de_la_api_real(): void
    {
        Http::fake([
            self::URL.'/consultar-cpe*' => Http::sequence()
                ->push(['estado' => 'exito', 'datos' => ['estadoCp' => '1', 'estadoRuc' => '00']])
                ->push(['estado' => 'error', 'mensaje' => 'El tenant no tiene configurado client_id/client_secret para consultar SUNAT.'], 422),
        ]);
        $datos = ['ruc_emisor' => '20100070970', 'tipo_doc' => '01', 'serie' => 'f001', 'correlativo' => 13, 'fecha_emision' => '2026-12-21', 'monto' => 67.5];

        $this->llamar('GET', 'cpe?'.http_build_query($datos))->assertOk()->assertJsonPath('data', ['estadoCp' => '1', 'estadoRuc' => '00']);
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && $r->data() === [
            'ruc_emisor' => '20100070970', 'tipo_doc' => '01', 'serie' => 'F001', 'correlativo' => 13, 'fecha_emision' => '21/12/2026', 'monto' => '67.50',
        ]);
        // Sin credenciales SUNAT en la API: se muestra su mensaje.
        $this->llamar('GET', 'cpe?'.http_build_query($datos))->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'client_id/client_secret'));

        $this->llamar('GET', 'cpe?'.http_build_query([...$datos, 'ruc_emisor' => '123', 'fecha_emision' => '21/12/2026']))
            ->assertJsonValidationErrors(['ruc_emisor', 'fecha_emision']);
    }

    public function test_cdr_y_permisos(): void
    {
        Http::fake([self::URL.'/consultar-cdr' => Http::response(['estado' => 'exito', 'datos' => ['success' => false, 'error_code' => 'NETWORK_ERROR', 'error_message' => 'Not Found']])]);
        $datos = ['ruc_emisor' => '20100070970', 'tipo_doc' => '01', 'serie' => 'F001', 'correlativo' => 13];

        $this->llamar('POST', 'cdr', $datos)->assertUnprocessable()->assertJsonPath('message', 'SUNAT no devolvió el CDR: Not Found (NETWORK_ERROR).');
        Http::assertSent(fn (Request $r) => $r->data() === ['ruc_emisor' => '20100070970', 'tipo_documento' => '01', 'serie' => 'F001', 'correlativo' => '13']);

        $vendedor = $this->crearUsuarioConRol($this->empresa, 'Vendedor');
        $this->llamar('POST', 'cdr', $datos, $vendedor)->assertForbidden();
    }
}
