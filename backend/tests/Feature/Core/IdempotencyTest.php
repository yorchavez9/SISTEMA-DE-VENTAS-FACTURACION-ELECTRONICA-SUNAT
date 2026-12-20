<?php

namespace Tests\Feature\Core;

use App\Core\Tenancy\EmpresaContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class IdempotencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_misma_clave_no_duplica_y_repite_respuesta(): void
    {
        ['owner' => $owner, 'empresa' => $empresa] = $this->crearEscenario();
        $rol = app(EmpresaContext::class)->run($empresa, fn () => Role::findByName('Cajero'));
        $h = $this->headersEmpresa($empresa) + ['Idempotency-Key' => 'venta-123'];
        $datos = [
            'name' => 'Usuario Idem', 'email' => 'idem@test.pe', 'password' => 'Clave1234',
            'rol_id' => $rol->id, 'estado' => 'activo',
        ];

        $primera = $this->actingAs($owner)->postJson('/api/usuarios', $datos, $h)->assertCreated();
        $segunda = $this->postJson('/api/usuarios', $datos, $h)->assertCreated()->assertHeader('Idempotent-Replayed', 'true');

        $this->assertSame($primera->json('data.id'), $segunda->json('data.id'));
        $this->assertSame(1, User::where('email', 'idem@test.pe')->count());

        $this->postJson('/api/usuarios', ['name' => 'Otro'] + $datos, $h)
            ->assertStatus(422)
            ->assertJsonPath('code', 'idempotency_conflicto');
    }
}
