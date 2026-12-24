<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InstalacionTest extends TestCase
{
    use RefreshDatabase;

    private function datos(array $extra = []): array
    {
        return ['name' => 'Dueño Plataforma', 'email' => 'root@plataforma.pe', 'password' => 'ClaveSegura123', 'password_confirmation' => 'ClaveSegura123', ...$extra];
    }

    public function test_el_primer_arranque_crea_el_superadmin_una_sola_vez(): void
    {
        $this->setUpPermisos();
        $this->withHeader('Origin', 'http://localhost:5173');
        $this->getJson('/api/instalacion')->assertOk()->assertJsonPath('data.requiere_superadmin', true)->assertJsonPath('data.requiere_token', false);

        $this->postJson('/api/instalacion/superadmin', $this->datos(['password' => 'corta', 'password_confirmation' => 'corta']))->assertJsonValidationErrors('password');
        $this->postJson('/api/instalacion/superadmin', $this->datos())->assertCreated()
            ->assertJsonPath('data.user.es_superadmin', true)->assertJsonPath('data.user.dos_pasos', false);
        $this->assertTrue(User::query()->where('email', 'root@plataforma.pe')->value('es_superadmin'));

        // Ya instalado: nadie más puede crearse superadmin.
        $this->getJson('/api/instalacion')->assertJsonPath('data.requiere_superadmin', false);
        $this->postJson('/api/instalacion/superadmin', $this->datos(['email' => 'intruso@x.pe']))->assertStatus(409);
        $this->assertSame(1, User::query()->where('es_superadmin', true)->count());
    }

    public function test_en_produccion_exige_el_token_de_instalacion(): void
    {
        $this->setUpPermisos();
        $this->app->detectEnvironment(fn () => 'production');
        $this->withoutMiddleware(ValidateCsrfToken::class); // en pruebas el CSRF solo se omite con APP_ENV=testing
        $this->withHeader('Origin', 'http://localhost:5173');

        $this->postJson('/api/instalacion/superadmin', $this->datos())->assertJsonValidationErrors('token');
        config(['auth.instalacion_token' => 'token-largo-del-servidor']);
        $this->getJson('/api/instalacion')->assertJsonPath('data.requiere_token', true);
        $this->postJson('/api/instalacion/superadmin', $this->datos(['token' => 'otro']))->assertJsonValidationErrors('token');
        $this->postJson('/api/instalacion/superadmin', $this->datos(['token' => 'token-largo-del-servidor']))->assertCreated();
    }
}
