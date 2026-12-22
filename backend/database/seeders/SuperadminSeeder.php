<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

/** Solo en desarrollo: el usuario del panel de plataforma. No crea cuentas ni empresas. Contraseña: Password123 */
class SuperadminSeeder extends Seeder
{
    public function run(): void
    {
        User::firstOrCreate(['email' => 'superadmin@sistema.test'], [
            'name' => 'Superadmin Plataforma',
            'password' => 'Password123',
            'estado' => User::ESTADO_ACTIVO,
        ])->forceFill(['es_superadmin' => true])->save();
    }
}
