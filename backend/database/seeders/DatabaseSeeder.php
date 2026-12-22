<?php

namespace Database\Seeders;

use App\Modules\Seguridad\Support\CatalogoPermisos;
use Illuminate\Database\Seeder;

/** Permisos, planes y tasas tributarias. Las cuentas y empresas se crean desde el registro de la aplicación. */
class DatabaseSeeder extends Seeder
{
    public function run(CatalogoPermisos $catalogo): void
    {
        $catalogo->sincronizar();
        $this->call(PlataformaSeeder::class);

        if (app()->environment(['local', 'testing'])) {
            $this->call(SuperadminSeeder::class);
        }
    }
}
