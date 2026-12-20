<?php

namespace Tests\Feature\Core;

use App\Core\Tenancy\EmpresaContext;
use App\Core\Tenancy\SinEmpresaActivaException;
use App\Models\EmpresaIntegracion;
use App\Models\IntegracionLog;
use App\Modules\Empresas\Actions\CrearEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenancyTest extends TestCase
{
    use RefreshDatabase;

    public function test_no_accede_a_empresa_de_otra_cuenta(): void
    {
        ['owner' => $ownerA] = $this->crearEscenario('20100000001');
        ['empresa' => $empresaB] = $this->crearEscenario('20200000002');

        $this->actingAs($ownerA)
            ->getJson('/api/roles', $this->headersEmpresa($empresaB))
            ->assertForbidden()
            ->assertJsonPath('code', 'empresa_sin_acceso');

        $this->actingAs($ownerA)
            ->postJson('/api/auth/empresa-activa', ['empresa_id' => $empresaB->id])
            ->assertForbidden();
    }

    public function test_usuario_sin_acceso_a_empresa_de_su_misma_cuenta(): void
    {
        ['owner' => $owner, 'cuenta' => $cuenta, 'empresa' => $empresa] = $this->crearEscenario();
        $vendedor = $this->crearUsuarioConRol($empresa, 'Vendedor');
        $otra = app(CrearEmpresa::class)->ejecutar(
            $cuenta, ['ruc' => '20300000003', 'razon_social' => 'OTRA SAC'], $owner,
        );

        $this->actingAs($vendedor)->getJson('/api/permisos', $this->headersEmpresa($otra))->assertForbidden();
    }

    public function test_cabecera_invalida(): void
    {
        ['owner' => $owner] = $this->crearEscenario();

        $this->actingAs($owner)->getJson('/api/roles', ['X-Empresa-Id' => 'abc'])->assertForbidden();
    }

    public function test_scope_falla_cerrado_sin_contexto(): void
    {
        $this->crearEscenario('20100000001');
        $this->crearEscenario('20200000002');

        $this->assertSame(0, EmpresaIntegracion::query()->count());
        $this->assertSame(2, EmpresaIntegracion::withoutGlobalScopes()->count());
    }

    public function test_scope_filtra_por_empresa_activa(): void
    {
        ['empresa' => $a] = $this->crearEscenario('20100000001');
        $this->crearEscenario('20200000002');

        $ids = app(EmpresaContext::class)->run($a, fn () => EmpresaIntegracion::query()->pluck('empresa_id')->all());

        $this->assertSame([$a->id], $ids);
    }

    public function test_no_crea_registros_para_otra_empresa(): void
    {
        ['empresa' => $a] = $this->crearEscenario('20100000001');
        ['empresa' => $b] = $this->crearEscenario('20200000002');

        $this->expectException(\LogicException::class);

        app(EmpresaContext::class)->run($a, fn () => IntegracionLog::create([
            'empresa_id' => $b->id, 'correlation_id' => fake()->uuid(), 'metodo' => 'GET',
            'endpoint' => '/x', 'resultado' => 'ok',
        ]));
    }

    public function test_crear_sin_contexto_falla(): void
    {
        $this->expectException(SinEmpresaActivaException::class);

        EmpresaIntegracion::create(['estado' => 'sin_configurar']);
    }
}
