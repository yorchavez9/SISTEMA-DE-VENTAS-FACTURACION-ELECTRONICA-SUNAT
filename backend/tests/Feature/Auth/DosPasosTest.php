<?php

namespace Tests\Feature\Auth;

use App\Modules\Auth\Support\DosPasos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class DosPasosTest extends TestCase
{
    use RefreshDatabase;

    private function enviar(string $ruta, array $datos = [])
    {
        return $this->withHeader('Origin', 'http://localhost:5173')->postJson("/api/auth/{$ruta}", $datos);
    }

    private function codigo(string $secreto, int $desplazamiento = 0): string
    {
        $totp = new Google2FA;

        return $totp->oathTotp($secreto, $totp->getTimestamp() + intdiv($desplazamiento, 30));
    }

    public function test_activar_y_entrar_con_codigo(): void
    {
        ['owner' => $owner, 'empresa' => $empresa] = $this->crearEscenario();
        $this->enviar('login', ['email' => $owner->email, 'password' => 'password'])->assertOk();

        $this->enviar('dos-pasos/activar', ['password' => 'mala'])->assertJsonValidationErrors('password');
        $r = $this->enviar('dos-pasos/activar', ['password' => 'password'])->assertOk();
        $secreto = $r->json('data.secreto');
        $this->assertStringContainsString('<svg', $r->json('data.qr'));
        // Sin confirmar no cambia el inicio de sesión.
        $this->assertFalse($owner->fresh()->tieneDosPasos());
        $this->enviar('dos-pasos/confirmar', ['codigo' => '000000'])->assertJsonValidationErrors('codigo');
        $codigos = $this->enviar('dos-pasos/confirmar', ['codigo' => $this->codigo($secreto)])->assertOk()->json('data.codigos');
        $this->assertCount(8, $codigos);
        // Se guardan como hash: ni descifrando la base aparecen los códigos.
        $this->assertNotContains($codigos[0], $owner->fresh()->two_factor_recovery_codes);
        $this->assertNotSame($secreto, $owner->fresh()->getRawOriginal('two_factor_secret')); // cifrado
        $this->getJson('/api/auth/dos-pasos')->assertJsonPath('data.activo', true)->assertJsonPath('data.codigos_restantes', 8);
        $this->enviar('logout')->assertOk();
        Auth::forgetGuards();

        // La contraseña sola ya no abre la sesión.
        $this->enviar('login', ['email' => $owner->email, 'password' => 'password'])->assertOk()->assertJsonPath('data.requiere_dos_pasos', true);
        $this->getJson('/api/auth/me')->assertUnauthorized();
        $this->enviar('dos-pasos', ['codigo' => '123456'])->assertJsonValidationErrors('codigo');
        $siguiente = $this->codigo($secreto, 30);
        $this->enviar('dos-pasos', ['codigo' => $siguiente])->assertOk()->assertJsonPath('data.empresa_activa.id', $empresa->id);
        $this->enviar('logout')->assertOk();
        Auth::forgetGuards();

        // El mismo código no sirve dos veces; uno de recuperación sí, y una sola vez.
        $this->enviar('login', ['email' => $owner->email, 'password' => 'password'])->assertJsonPath('data.requiere_dos_pasos', true);
        $this->enviar('dos-pasos', ['codigo' => $siguiente])->assertJsonValidationErrors('codigo');
        $this->enviar('dos-pasos', ['recuperacion' => strtoupper($codigos[0])])->assertOk();
        $this->assertCount(7, $owner->fresh()->two_factor_recovery_codes);
        $this->enviar('logout');
        Auth::forgetGuards();
        $this->enviar('login', ['email' => $owner->email, 'password' => 'password']);
        $this->enviar('dos-pasos', ['recuperacion' => $codigos[0]])->assertJsonValidationErrors('recuperacion');
    }

    public function test_sin_paso_previo_o_vencido_no_entra_y_limita_intentos(): void
    {
        ['owner' => $owner] = $this->crearEscenario();
        $this->enviar('dos-pasos', ['codigo' => '123456'])->assertJsonValidationErrors(['codigo' => 'Vuelva a ingresar']);

        $owner->forceFill(['two_factor_secret' => (new Google2FA)->generateSecretKey(32), 'two_factor_confirmed_at' => now(), 'two_factor_recovery_codes' => []])->save();
        $this->enviar('login', ['email' => $owner->email, 'password' => 'password'])->assertJsonPath('data.requiere_dos_pasos', true);
        foreach (range(1, 5) as $_) {
            $this->enviar('dos-pasos', ['codigo' => '000000'])->assertJsonValidationErrors('codigo');
        }
        $this->enviar('dos-pasos', ['codigo' => $this->codigo($owner->two_factor_secret)])->assertJsonValidationErrors(['codigo' => 'Demasiados intentos']);

        $this->travel(6)->minutes();
        $this->enviar('login', ['email' => $owner->email, 'password' => 'password']);
        $this->travel(6)->minutes();
        $this->enviar('dos-pasos', ['codigo' => $this->codigo($owner->two_factor_secret)])->assertJsonValidationErrors(['codigo' => 'Vuelva a ingresar']);
    }

    public function test_desactivar_o_renovar_pide_contrasena_y_codigo(): void
    {
        ['owner' => $owner] = $this->crearEscenario();
        $secreto = (new Google2FA)->generateSecretKey(32);
        $owner->forceFill(['two_factor_secret' => $secreto, 'two_factor_confirmed_at' => now(), 'two_factor_recovery_codes' => [DosPasos::huella('abcde-12345')]])->save();
        $this->actingAs($owner);
        $this->enviar('dos-pasos/desactivar', ['password' => 'mala', 'codigo' => $this->codigo($secreto)])->assertJsonValidationErrors('password');
        // Con la sesión y la contraseña robadas no basta.
        $this->enviar('dos-pasos/desactivar', ['password' => 'password'])->assertJsonValidationErrors('codigo');
        $this->enviar('dos-pasos/codigos', ['password' => 'password', 'codigo' => '000000'])->assertJsonValidationErrors('codigo');
        $this->assertTrue($owner->fresh()->tieneDosPasos());
        // Un código de recuperación también sirve para renovar.
        $this->enviar('dos-pasos/codigos', ['password' => 'password', 'codigo' => 'ABCDE-12345'])->assertOk()->assertJsonCount(8, 'data.codigos');
        $this->enviar('dos-pasos/desactivar', ['password' => 'password', 'codigo' => $this->codigo($secreto)])->assertOk();
        $this->assertFalse($owner->fresh()->tieneDosPasos());
    }
}
