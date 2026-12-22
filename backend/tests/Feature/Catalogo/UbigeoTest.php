<?php

namespace Tests\Feature\Catalogo;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Empresa;
use App\Models\EmpresaIntegracion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class UbigeoTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.sunat_api.allowed_hosts' => [], 'services.sunat_api.allow_private_hosts' => true]);
        ['empresa' => $this->empresa, 'owner' => $this->owner] = $this->crearEscenario();
        Http::preventStrayRequests();
        app(EmpresaContext::class)->run($this->empresa, fn () => EmpresaIntegracion::query()->firstOrFail()->update([
            'api_base_url' => 'https://api.facturacion.test/api/v1', 'api_key' => 'K', 'api_secret' => 'S', 'estado' => 'verificada',
        ]));
    }

    private function pedir(string $ruta)
    {
        return $this->actingAs($this->owner)->getJson('/api/catalogos/ubigeo/'.$ruta, $this->headersEmpresa($this->empresa));
    }

    public function test_departamentos_provincias_y_distritos_en_cache(): void
    {
        // Forma real de la API (2026-12-22).
        Http::fake([
            '*/catalogos/ubigeo/regiones' => Http::response(['estado' => 'exito', 'mensaje' => 'ok', 'datos' => [
                ['id' => '15', 'nombre' => 'Lima'], ['id' => '01', 'nombre' => 'Amazonas'],
            ]]),
            '*/catalogos/ubigeo/provincias*' => Http::response(['estado' => 'exito', 'datos' => [['id' => '1501', 'nombre' => 'Lima', 'region_id' => '15']]]),
            '*/catalogos/ubigeo/distritos*' => Http::sequence()
                ->push(['estado' => 'exito', 'datos' => []])
                ->push(['estado' => 'exito', 'datos' => [['id' => '150101', 'nombre' => 'Lima', 'provincia_id' => '1501']]]),
        ]);

        $this->pedir('regiones')->assertOk()->assertExactJson(['data' => [['id' => '01', 'nombre' => 'Amazonas'], ['id' => '15', 'nombre' => 'Lima']]]);
        $this->pedir('regiones')->assertOk();
        $this->pedir('regiones/15/provincias')->assertOk()->assertJsonPath('data.0.id', '1501');
        Http::assertSent(fn ($r) => $r->url() === 'https://api.facturacion.test/api/v1/catalogos/ubigeo/provincias?region_id=15');

        // Una lista vacía no queda en caché.
        $this->pedir('provincias/1501/distritos')->assertOk()->assertJsonCount(0, 'data');
        $this->pedir('provincias/1501/distritos')->assertOk()->assertJsonPath('data.0.id', '150101');
        Http::assertSentCount(4);

        $this->pedir('regiones/1/provincias')->assertNotFound();
        $this->pedir('provincias/15a1/distritos')->assertNotFound();
    }
}
