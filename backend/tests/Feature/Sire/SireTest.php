<?php

namespace Tests\Feature\Sire;

use App\Core\Tenancy\EmpresaContext;
use App\Models\EmpresaIntegracion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class SireTest extends TestCase
{
    use RefreshDatabase;

    public function test_activa_sire_sin_guardar_ni_registrar_las_credenciales(): void
    {
        config(['services.sunat_api.allowed_hosts' => [], 'services.sunat_api.allow_private_hosts' => true]);
        ['empresa' => $empresa, 'owner' => $owner] = $this->crearEscenario();
        app(EmpresaContext::class)->run($empresa, fn () => EmpresaIntegracion::query()->firstOrFail()
            ->update(['api_base_url' => 'https://api.facturacion.test/api/v1', 'api_key' => 'K', 'api_secret' => 'S', 'estado' => 'verificada']));
        $activo = false;
        $recibido = null;
        Http::preventStrayRequests();
        Http::fake(function (Request $r) use (&$activo, &$recibido) {
            $ruta = Str::after(parse_url($r->url(), PHP_URL_PATH), '/api/v1');
            if ($ruta === '/sire/periodos') {
                return $activo
                    ? Http::response(['estado' => 'exito', 'datos' => [['periodo' => '202611', 'estado' => 'abierto']]])
                    : Http::response(['estado' => 'error', 'mensaje' => 'SIRE no está activado para esta empresa.', 'codigo_error' => 'sire_no_activado'], 422);
            }
            if ($ruta === '/sire/activar') {
                $recibido = $r->data();
                $activo = true;

                return Http::response(['estado' => 'exito', 'mensaje' => 'SIRE activado correctamente.']);
            }

            return Http::response(['estado' => 'error', 'mensaje' => "No simulado: {$ruta}"], 500);
        });
        $h = $this->headersEmpresa($empresa);
        $this->actingAs($owner);

        $this->getJson('/api/sire', $h)->assertOk()->assertJsonPath('data.activo', false);
        $this->postJson('/api/sire/activar', ['sol_user' => 'USUARIO1'], $h)->assertJsonValidationErrors(['sol_pass', 'client_id', 'client_secret']);
        $credenciales = ['sol_user' => 'USUARIO1', 'sol_pass' => 'clave-sol-secreta', 'client_id' => 'id-123', 'client_secret' => 'secreto-sire-xyz'];
        $this->postJson('/api/sire/activar', $credenciales, $h)->assertOk()->assertJsonPath('message', 'SIRE activado correctamente.');
        $this->assertSame($credenciales, $recibido);
        $this->getJson('/api/sire', $h)->assertOk()->assertJsonPath('data.activo', true)->assertJsonPath('data.periodos.0.periodo', '202611');

        // Ni en la base ni en el registro de integración quedan la clave SOL ni el client_secret.
        $volcado = json_encode([DB::table('integracion_logs')->get(), DB::table('empresa_integraciones')->get(), DB::table('activity_log')->get()]);
        $this->assertStringNotContainsString('clave-sol-secreta', $volcado);
        $this->assertStringNotContainsString('secreto-sire-xyz', $volcado);

        $vendedor = $this->crearUsuarioConRol($empresa, 'Vendedor', 'vendedor@sire.test');
        $this->actingAs($vendedor)->postJson('/api/sire/activar', $credenciales, $h)->assertForbidden();
    }
}
