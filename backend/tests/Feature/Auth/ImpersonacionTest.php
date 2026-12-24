<?php

namespace Tests\Feature\Auth;

use App\Models\Actividad;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class ImpersonacionTest extends TestCase
{
    use RefreshDatabase;

    public function test_soporte_entra_como_propietario_y_vuelve(): void
    {
        ['owner' => $owner, 'empresa' => $empresa] = $this->crearEscenario();
        $soporte = User::factory()->create(['name' => 'Soporte Uno']);
        $soporte->forceFill(['es_superadmin' => true, 'two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()])->save();
        $this->withHeader('Origin', 'http://localhost:5173');

        // Un usuario de una empresa no puede.
        $this->postJson('/api/auth/login', ['email' => $owner->email, 'password' => 'password'])->assertOk();
        $this->postJson("/api/admin/cuentas/{$owner->cuenta_id}/impersonar")->assertForbidden();
        $this->postJson('/api/auth/impersonacion/terminar')->assertUnprocessable();
        $this->postJson('/api/auth/logout');
        Auth::forgetGuards();

        $this->postJson('/api/auth/login', ['email' => $soporte->email, 'password' => 'password'])->assertJsonPath('data.requiere_dos_pasos', true);
        $this->postJson('/api/auth/dos-pasos', ['codigo' => (new Google2FA)->getCurrentOtp('JBSWY3DPEHPK3PXP')])->assertOk();
        $this->postJson('/api/admin/cuentas/999/impersonar')->assertNotFound();
        $this->postJson("/api/admin/cuentas/{$owner->cuenta_id}/impersonar")->assertOk()
            ->assertJsonPath('data.user.id', $owner->id)->assertJsonPath('data.impersonador', 'Soporte Uno')
            ->assertJsonPath('data.empresa_activa.id', $empresa->id);
        Auth::forgetGuards(); // en la app real cada petición empieza sin usuario en memoria
        $this->getJson('/api/auth/me')->assertJsonPath('data.user.id', $owner->id)->assertJsonPath('data.impersonador', 'Soporte Uno');
        // Dentro de la cuenta ya no es superadmin.
        $this->getJson('/api/admin/cuentas')->assertForbidden();

        // Lo que hace queda marcado en la auditoría.
        $id = $this->postJson('/api/terceros', [
            'tipo_doc' => '1', 'num_doc' => '45678912', 'razon_social' => 'CLIENTE SOPORTE', 'es_cliente' => true, 'es_proveedor' => false,
            'es_agente_retencion' => false, 'es_agente_percepcion' => false, 'dias_credito' => 0, 'activo' => true,
        ], $this->headersEmpresa($empresa))->assertCreated()->json('data.id');
        $registro = Actividad::query()->where('subject_id', $id)->where('event', 'created')->latest('id')->firstOrFail();
        $this->assertSame([$owner->id, $soporte->id], [$registro->causer_id, $registro->properties['impersonado_por']]);
        $this->getJson('/api/auditoria?log_name=auth', $this->headersEmpresa($empresa))->assertOk()
            ->assertJsonFragment(['description' => 'Soporte (Soporte Uno) entró como '.$owner->name]);

        $this->postJson('/api/auth/impersonacion/terminar')->assertOk()->assertJsonPath('data.user.id', $soporte->id)->assertJsonPath('data.impersonador', null);
        Auth::forgetGuards();
        $this->getJson('/api/admin/cuentas')->assertOk();
        $this->assertDatabaseHas('activity_log', ['event' => 'impersonacion_fin', 'causer_id' => $soporte->id, 'empresa_id' => $empresa->id]);

        // La sesión de soporte dura un tiempo: al vencer se cierra todo y hay que volver a entrar.
        $this->postJson("/api/admin/cuentas/{$owner->cuenta_id}/impersonar")->assertOk();
        Auth::forgetGuards();
        $this->travel(59)->minutes();
        $this->getJson('/api/auth/me')->assertJsonPath('data.user.id', $owner->id);
        Auth::forgetGuards();
        $this->travel(2)->minutes();
        $this->getJson('/api/auth/me')->assertUnauthorized()->assertJsonPath('code', 'soporte_vencido');
        Auth::forgetGuards();
        $this->getJson('/api/admin/cuentas')->assertUnauthorized();
        $this->assertSame(2, Actividad::query()->where('event', 'impersonacion_fin')->count());
    }

    public function test_no_entra_a_una_cuenta_suspendida(): void
    {
        ['owner' => $owner] = $this->crearEscenario();
        $soporte = User::factory()->create();
        $soporte->forceFill(['es_superadmin' => true, 'two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()])->save();
        $owner->forceFill(['estado' => User::ESTADO_INACTIVO])->save();

        $this->actingAs($soporte)->postJson("/api/admin/cuentas/{$owner->cuenta_id}/impersonar")->assertUnprocessable();
    }
}
