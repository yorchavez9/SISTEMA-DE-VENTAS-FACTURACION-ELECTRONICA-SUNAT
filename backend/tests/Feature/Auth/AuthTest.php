<?php

namespace Tests\Feature\Auth;

use App\Modules\Empresas\Actions\CrearEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    private function login(string $email, string $password = 'password')
    {
        return $this->withHeader('Origin', 'http://localhost:5173')
            ->postJson('/api/auth/login', ['email' => $email, 'password' => $password]);
    }

    public function test_login_devuelve_sesion_con_empresa_activa_y_permisos(): void
    {
        ['owner' => $owner, 'empresa' => $empresa] = $this->crearEscenario();

        $this->login($owner->email)
            ->assertOk()
            ->assertJsonPath('data.user.email', $owner->email)
            ->assertJsonPath('data.empresa_activa.id', $empresa->id)
            ->assertJsonPath('data.empresa_activa.roles.0', 'Administrador')
            ->assertJsonPath('data.empresa_activa.integracion_estado', 'sin_configurar')
            ->assertJsonFragment(['ventas.crear']);
    }

    public function test_login_queda_en_auditoria_de_la_empresa(): void
    {
        ['owner' => $owner, 'empresa' => $empresa] = $this->crearEscenario();

        $this->login($owner->email)->assertOk();

        $this->getJson('/api/auditoria?log_name=auth', $this->headersEmpresa($empresa))
            ->assertOk()
            ->assertJsonPath('data.0.description', 'Inicio de sesión');
    }

    public function test_vendedor_recibe_solo_sus_permisos(): void
    {
        ['empresa' => $empresa] = $this->crearEscenario();
        $vendedor = $this->crearUsuarioConRol($empresa, 'Vendedor');

        $permisos = $this->login($vendedor->email)->assertOk()->json('data.empresa_activa.permisos');

        $this->assertContains('pos.usar', $permisos);
        $this->assertNotContains('usuarios.ver', $permisos);
    }

    public function test_credenciales_invalidas(): void
    {
        ['owner' => $owner] = $this->crearEscenario();

        $this->login($owner->email, 'incorrecta')->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_usuario_inactivo_no_ingresa(): void
    {
        ['owner' => $owner] = $this->crearEscenario();
        $owner->update(['estado' => 'inactivo']);

        $this->login($owner->email)->assertStatus(422);
    }

    public function test_cuenta_suspendida_no_ingresa(): void
    {
        ['owner' => $owner, 'cuenta' => $cuenta] = $this->crearEscenario();
        $cuenta->update(['estado' => 'suspendida']);

        $this->login($owner->email)->assertStatus(422);
    }

    public function test_me_requiere_autenticacion(): void
    {
        $this->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_cambiar_empresa_activa(): void
    {
        ['owner' => $owner, 'cuenta' => $cuenta] = $this->crearEscenario();
        $segunda = app(CrearEmpresa::class)->ejecutar(
            $cuenta, ['ruc' => '20200000002', 'razon_social' => 'SEGUNDA SAC'], $owner,
        );

        $this->actingAs($owner)
            ->postJson('/api/auth/empresa-activa', ['empresa_id' => $segunda->id])
            ->assertOk()
            ->assertJsonPath('data.empresa_activa.id', $segunda->id)
            ->assertJsonCount(2, 'data.empresas');
    }
}
