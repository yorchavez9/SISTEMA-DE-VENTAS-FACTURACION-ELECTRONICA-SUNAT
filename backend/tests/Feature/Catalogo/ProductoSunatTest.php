<?php

namespace Tests\Feature\Catalogo;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Empresa;
use App\Models\EmpresaIntegracion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProductoSunatTest extends TestCase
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
    }

    private function conectar(): void
    {
        app(EmpresaContext::class)->run($this->empresa, fn () => EmpresaIntegracion::query()->firstOrFail()->update([
            'api_base_url' => 'https://api.facturacion.test/api/v1', 'api_key' => 'K', 'api_secret' => 'S', 'estado' => 'verificada',
        ]));
    }

    private function pedir(string $ruta)
    {
        return $this->actingAs($this->owner)->getJson('/api/catalogos/producto-sunat'.$ruta, $this->headersEmpresa($this->empresa));
    }

    public function test_busca_y_guarda_en_cache(): void
    {
        $this->conectar();
        // Respuesta real de la API (2026-12-20).
        Http::fake(['*' => Http::response(['estado' => 'exito', 'total' => 116, 'pagina' => 1, 'por_pagina' => 20, 'datos' => [
            ['codigo' => '43211503', 'descripcion' => 'Computadores notebook', 'clase' => '432115'],
        ]])]);

        $this->pedir('?q=Notebook')->assertOk()->assertExactJson([
            'data' => [['codigo' => '43211503', 'descripcion' => 'Computadores notebook']], 'total' => 116,
        ]);
        $this->pedir('?q=notebook')->assertOk()->assertJsonPath('total', 116);
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r->url() === 'https://api.facturacion.test/api/v1/catalogos/producto-sunat?q=notebook');

        $this->pedir('?q=a')->assertJsonValidationErrors('q');
        Http::assertSentCount(1);
    }

    public function test_detalle_y_codigo_inexistente_que_no_queda_en_cache(): void
    {
        $this->conectar();
        Http::fake(['*' => Http::sequence()
            ->push(['estado' => 'error', 'valido' => false, 'mensaje' => 'El código 43211503 no existe.'], 404)
            ->push(['estado' => 'exito', 'valido' => true, 'datos' => ['codigo' => '43211503', 'descripcion' => 'Computadores notebook', 'jerarquia' => []]])]);

        $this->pedir('/43211503')->assertUnprocessable()->assertJsonPath('code', 'api_no_encontrado');
        $this->pedir('/43211503')->assertOk()->assertJsonPath('data.descripcion', 'Computadores notebook');
        $this->pedir('/123')->assertNotFound();
    }

    public function test_sin_conexion_configurada_no_responde_401(): void
    {
        $status = $this->pedir('?q=ropa')->status();
        $this->assertGreaterThanOrEqual(400, $status);
        $this->assertNotContains($status, [401, 403, 500]);
        Http::assertNothingSent();
    }
}
