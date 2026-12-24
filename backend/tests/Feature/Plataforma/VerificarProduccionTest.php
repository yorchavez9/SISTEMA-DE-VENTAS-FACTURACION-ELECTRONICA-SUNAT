<?php

namespace Tests\Feature\Plataforma;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VerificarProduccionTest extends TestCase
{
    use RefreshDatabase;

    public function test_senala_lo_que_falta_y_aprueba_una_configuracion_lista(): void
    {
        // Configuración de desarrollo: falla.
        $this->artisan('sistema:verificar-produccion')->assertFailed();

        $this->app->detectEnvironment(fn () => 'production');
        config([
            'app.debug' => false, 'app.url' => 'https://ventas.pe', 'app.frontend_url' => 'https://ventas.pe',
            'session.secure' => true, 'session.encrypt' => true, 'mail.default' => 'smtp',
            'services.sunat_api.allowed_hosts' => ['api.ventas.pe'], 'auth.instalacion_token' => str_repeat('x', 40),
        ]);
        $this->artisan('sistema:verificar-produccion')->assertSuccessful();

        // Ya instalado, el superadmin sin dos pasos es un pendiente obligatorio.
        $root = User::factory()->create();
        $root->forceFill(['es_superadmin' => true])->save();
        $this->artisan('sistema:verificar-produccion')->expectsOutputToContain('Superadmin con dos pasos')->assertFailed();
        $root->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()])->save();
        $this->artisan('sistema:verificar-produccion')->assertSuccessful();
    }
}
