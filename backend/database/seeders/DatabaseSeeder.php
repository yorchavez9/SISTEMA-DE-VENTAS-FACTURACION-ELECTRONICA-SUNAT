<?php

namespace Database\Seeders;

use App\Modules\Seguridad\Support\CatalogoPermisos;
use Illuminate\Database\Seeder;

/**
 * Permisos, planes y tasas tributarias. El superadmin se crea en el primer arranque (/instalacion) y las cuentas
 * y empresas desde el registro de la aplicación.
 */
class DatabaseSeeder extends Seeder
{
    public function run(CatalogoPermisos $catalogo): void
    {
        $catalogo->sincronizar();
        $this->call(PlataformaSeeder::class);
    }
}
