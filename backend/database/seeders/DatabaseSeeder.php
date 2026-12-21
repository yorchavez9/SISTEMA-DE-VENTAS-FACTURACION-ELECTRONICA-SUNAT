<?php

namespace Database\Seeders;

use App\Modules\Seguridad\Support\CatalogoPermisos;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(CatalogoPermisos $catalogo): void
    {
        $catalogo->sincronizar();
        $this->call(PlataformaSeeder::class);

        if (app()->environment(['local', 'testing'])) {
            $this->call([DemoSeeder::class, CatalogoDemoSeeder::class, TercerosDemoSeeder::class, InventarioDemoSeeder::class]);
        }
    }
}
