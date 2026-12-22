<?php

namespace Tests\Feature\Plataforma;

use App\Models\Empresa;
use App\Models\PlanSaas;
use App\Models\TasaTributaria;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SeedersTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeders_dejan_la_configuracion_limpia_y_son_repetibles(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        // Sin cuentas ni empresas de ejemplo: se crean desde el registro.
        $this->assertSame(0, Empresa::withoutGlobalScopes()->count());
        $this->assertSame(1, User::query()->count());
        $this->assertTrue(User::query()->where('email', 'superadmin@sistema.test')->value('es_superadmin'));
        $this->assertSame(3, PlanSaas::query()->count());
        $this->assertGreaterThan(0, TasaTributaria::query()->count());
    }
}
