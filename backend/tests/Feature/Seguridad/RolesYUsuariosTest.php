<?php

namespace Tests\Feature\Seguridad;

use App\Core\Tenancy\EmpresaContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RolesYUsuariosTest extends TestCase
{
    use RefreshDatabase;

    public function test_empresa_nueva_tiene_roles_base(): void
    {
        ['owner' => $owner, 'empresa' => $empresa] = $this->crearEscenario();

        $this->actingAs($owner)->getJson('/api/roles?per_page=50', $this->headersEmpresa($empresa))
            ->assertOk()
            ->assertJsonCount(5, 'data')
            ->assertJsonFragment(['name' => 'Administrador', 'es_administrador' => true, 'usuarios_count' => 1]);
    }

    public function test_crear_y_editar_rol(): void
    {
        ['owner' => $owner, 'empresa' => $empresa] = $this->crearEscenario();
        $h = $this->headersEmpresa($empresa);

        $id = $this->actingAs($owner)
            ->postJson('/api/roles', ['name' => 'Supervisor', 'permisos' => ['ventas.ver', 'ventas.anular']], $h)
            ->assertCreated()
            ->json('data.id');

        $this->putJson("/api/roles/{$id}", ['name' => 'Supervisor ventas', 'permisos' => ['ventas.ver']], $h)
            ->assertOk()
            ->assertJsonPath('data.permisos', ['ventas.ver']);

        $this->postJson('/api/roles', ['name' => 'X', 'permisos' => ['no.existe']], $h)
            ->assertJsonValidationErrors('permisos.0');
    }

    public function test_rol_administrador_protegido(): void
    {
        ['owner' => $owner, 'empresa' => $empresa] = $this->crearEscenario();
        $admin = app(EmpresaContext::class)->run($empresa, fn () => Role::findByName('Administrador'));

        $this->actingAs($owner)
            ->putJson("/api/roles/{$admin->id}", ['name' => 'Administrador', 'permisos' => []], $this->headersEmpresa($empresa))
            ->assertStatus(422);
    }

    public function test_rol_de_otra_empresa_no_es_visible(): void
    {
        ['owner' => $owner, 'empresa' => $empresa] = $this->crearEscenario('20100000001');
        ['empresa' => $otra] = $this->crearEscenario('20200000002');
        $rolAjeno = app(EmpresaContext::class)->run($otra, fn () => Role::findByName('Vendedor'));

        $this->actingAs($owner)->getJson("/api/roles/{$rolAjeno->id}", $this->headersEmpresa($empresa))->assertNotFound();
    }

    public function test_vendedor_no_gestiona_roles_ni_usuarios(): void
    {
        ['empresa' => $empresa] = $this->crearEscenario();
        $vendedor = $this->crearUsuarioConRol($empresa, 'Vendedor');
        $h = $this->headersEmpresa($empresa);

        $this->actingAs($vendedor)->getJson('/api/roles', $h)->assertForbidden();
        $this->actingAs($vendedor)->getJson('/api/usuarios', $h)->assertForbidden();
    }

    public function test_no_elimina_rol_en_uso(): void
    {
        ['owner' => $owner, 'empresa' => $empresa] = $this->crearEscenario();
        $this->crearUsuarioConRol($empresa, 'Cajero');
        $cajero = app(EmpresaContext::class)->run($empresa, fn () => Role::findByName('Cajero'));

        $this->actingAs($owner)->deleteJson("/api/roles/{$cajero->id}", [], $this->headersEmpresa($empresa))->assertStatus(422);
    }

    public function test_crear_usuario_con_rol(): void
    {
        ['owner' => $owner, 'empresa' => $empresa] = $this->crearEscenario();
        $h = $this->headersEmpresa($empresa);
        $rol = app(EmpresaContext::class)->run($empresa, fn () => Role::findByName('Cajero'));

        $this->actingAs($owner)->postJson('/api/usuarios', [
            'name' => 'Cajera Uno', 'email' => 'cajera@test.pe', 'password' => 'Clave1234',
            'rol_id' => $rol->id, 'estado' => 'activo',
        ], $h)->assertCreated()->assertJsonPath('data.rol.name', 'Cajero');

        $nuevo = User::where('email', 'cajera@test.pe')->firstOrFail();
        $this->assertSame($empresa->cuenta_id, $nuevo->cuenta_id);

        $this->getJson('/api/usuarios', $h)->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_listado_devuelve_el_id_del_usuario_y_no_el_de_empresa_user(): void
    {
        ['owner' => $owner, 'empresa' => $empresa] = $this->crearEscenario();
        // Se rehace el vínculo para que el id de empresa_user deje de coincidir con el del usuario.
        $empresa->usuarios()->detach($owner->id);
        $empresa->usuarios()->attach($owner->id, ['estado' => 'activo']);
        $pivot = DB::table('empresa_user')->where('user_id', $owner->id)->value('id');
        $this->assertNotSame($owner->id, $pivot);

        $this->actingAs($owner)->getJson('/api/usuarios', $this->headersEmpresa($empresa))->assertOk()
            ->assertJsonPath('data.0.id', $owner->id)
            ->assertJsonPath('data.0.rol.name', 'Administrador')
            ->assertJsonPath('data.0.es_propietario', true)
            ->assertJsonPath('data.0.estado', 'activo');
    }

    public function test_no_puede_desactivarse_ni_quitarse_a_si_mismo(): void
    {
        ['owner' => $owner, 'empresa' => $empresa] = $this->crearEscenario();
        $h = $this->headersEmpresa($empresa);
        $rolAdmin = app(EmpresaContext::class)->run($empresa, fn () => Role::findByName('Administrador'));

        $this->actingAs($owner)->putJson("/api/usuarios/{$owner->id}", [
            'name' => $owner->name, 'email' => $owner->email, 'rol_id' => $rolAdmin->id, 'estado' => 'inactivo',
        ], $h)->assertJsonValidationErrors('rol_id');

        $this->deleteJson("/api/usuarios/{$owner->id}", [], $h)->assertStatus(422);
    }

    public function test_auditoria_registra_cambios_de_la_empresa(): void
    {
        ['owner' => $owner, 'empresa' => $empresa] = $this->crearEscenario();
        $h = $this->headersEmpresa($empresa);

        $this->actingAs($owner)->postJson('/api/roles', ['name' => 'Auditado', 'permisos' => []], $h)->assertCreated();

        $this->getJson('/api/auditoria?log_name=roles', $h)
            ->assertOk()
            ->assertJsonPath('data.0.description', 'Rol creado')
            ->assertJsonPath('data.0.causer.id', $owner->id);
    }
}
