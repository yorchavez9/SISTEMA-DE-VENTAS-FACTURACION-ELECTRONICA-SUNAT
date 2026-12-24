<?php

namespace Tests\Feature\Auth;

use App\Models\Actividad;
use App\Models\User;
use App\Modules\Auth\Notifications\AvisoSeguridad;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class RecuperacionCuentaTest extends TestCase
{
    use RefreshDatabase;

    private const SECRETO = 'JBSWY3DPEHPK3PXP';

    private function conDosPasos(User $user): User
    {
        $user->forceFill(['two_factor_secret' => self::SECRETO, 'two_factor_confirmed_at' => now(), 'two_factor_recovery_codes' => []])->save();

        return $user;
    }

    private function tokenDe(User $user): string
    {
        $this->postJson('/api/auth/olvide', ['email' => $user->email])->assertOk();
        $token = '';
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $n) use (&$token) {
            $token = $n->token;

            return true;
        });

        return $token;
    }

    public function test_restablecer_avisa_cierra_sesiones_y_no_salta_los_dos_pasos(): void
    {
        Notification::fake();
        ['owner' => $owner] = $this->crearEscenario();
        $this->conDosPasos($owner);
        $this->withHeader('Origin', 'http://localhost:5173');

        $token = $this->tokenDe($owner);
        $this->postJson('/api/auth/restablecer', ['token' => $token, 'email' => $owner->email, 'password' => 'Nueva12345'])->assertOk();
        Notification::assertSentTo($owner, AvisoSeguridad::class);

        // La contraseña nueva sola no abre la sesión: sigue pidiendo el código del teléfono.
        $this->postJson('/api/auth/login', ['email' => $owner->email, 'password' => 'Nueva12345'])->assertOk()->assertJsonPath('data.requiere_dos_pasos', true);
    }

    public function test_el_superadmin_restablece_con_la_regla_estricta(): void
    {
        Notification::fake();
        $this->setUpPermisos();
        $root = User::factory()->create(['email' => 'root@plataforma.pe']);
        $root->forceFill(['es_superadmin' => true])->save();

        $token = $this->tokenDe($root);
        $this->postJson('/api/auth/restablecer', ['token' => $token, 'email' => $root->email, 'password' => 'debil1234'])->assertJsonValidationErrors('password');
        // El enlace sigue sirviendo para intentarlo bien.
        $this->postJson('/api/auth/restablecer', ['token' => $token, 'email' => $root->email, 'password' => 'MuySegura12345'])->assertOk();
    }

    public function test_el_propietario_quita_los_dos_pasos_de_un_usuario_que_perdio_el_telefono(): void
    {
        Notification::fake();
        ['owner' => $owner, 'empresa' => $empresa] = $this->crearEscenario();
        $admin = $this->crearUsuarioConRol($empresa, config('permisos.rol_administrador'), 'admin@test.pe');
        $empleado = $this->conDosPasos($this->crearUsuarioConRol($empresa, config('permisos.rol_administrador'), 'empleado@test.pe'));
        $this->conDosPasos($owner);
        $h = $this->headersEmpresa($empresa);

        $this->actingAs($owner);
        $this->postJson("/api/usuarios/{$empleado->id}/dos-pasos/quitar", ['password' => 'mala'], $h)->assertJsonValidationErrors('password');
        $this->postJson("/api/usuarios/{$owner->id}/dos-pasos/quitar", ['password' => 'password'], $h)->assertUnprocessable();
        $this->postJson("/api/usuarios/{$empleado->id}/dos-pasos/quitar", ['password' => 'password'], $h)->assertOk();
        $this->assertFalse($empleado->fresh()->tieneDosPasos());
        Notification::assertSentTo($empleado, AvisoSeguridad::class);
        $this->assertTrue(Actividad::query()->where('event', 'dos_pasos_quitado')->where('subject_id', $empleado->id)->exists());

        // Un administrador no puede quitárselos al propietario.
        $this->actingAs($admin)->postJson("/api/usuarios/{$owner->id}/dos-pasos/quitar", ['password' => 'password'], $h)->assertJsonValidationErrors('password');
        $this->assertTrue($owner->fresh()->tieneDosPasos());

        // La ficha del usuario muestra que ya no los tiene.
        $this->actingAs($owner)->getJson("/api/usuarios/{$empleado->id}", $h)->assertOk()->assertJsonPath('data.dos_pasos', false);
    }

    public function test_soporte_quita_los_dos_pasos_del_propietario_y_la_consola_recupera_al_superadmin(): void
    {
        Notification::fake();
        ['owner' => $owner] = $this->crearEscenario();
        $this->conDosPasos($owner);
        $root = $this->conDosPasos(User::factory()->create(['email' => 'root@plataforma.pe']));
        $root->forceFill(['es_superadmin' => true])->save();

        $this->actingAs($root);
        $this->getJson("/api/admin/cuentas/{$owner->cuenta_id}")->assertJsonPath('data.propietario.dos_pasos', true);
        $this->postJson("/api/admin/cuentas/{$owner->cuenta_id}/dos-pasos/quitar", ['password' => 'mala'])->assertJsonValidationErrors('password');
        $this->postJson("/api/admin/cuentas/{$owner->cuenta_id}/dos-pasos/quitar", ['password' => 'password'])->assertOk();
        $this->assertFalse($owner->fresh()->tieneDosPasos());
        Notification::assertSentTo($owner, AvisoSeguridad::class);

        $this->artisan('superadmin:recuperar', ['email' => 'nadie@x.pe'])->assertFailed();
        $this->artisan('superadmin:recuperar', ['email' => $root->email])
            ->expectsQuestion('Nueva contraseña (12+ caracteres, mayúsculas, minúsculas y números)', 'corta')
            ->expectsQuestion('Repita la contraseña', 'corta')->assertFailed();
        $this->artisan('superadmin:recuperar', ['email' => $root->email])
            ->expectsQuestion('Nueva contraseña (12+ caracteres, mayúsculas, minúsculas y números)', 'Recuperada12345')
            ->expectsQuestion('Repita la contraseña', 'Recuperada12345')->assertSuccessful();
        $root->refresh();
        $this->assertFalse($root->tieneDosPasos());
        $this->assertTrue(password_verify('Recuperada12345', $root->password));
    }
}
