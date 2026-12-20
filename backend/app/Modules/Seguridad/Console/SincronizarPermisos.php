<?php

namespace App\Modules\Seguridad\Console;

use App\Modules\Seguridad\Support\CatalogoPermisos;
use Illuminate\Console\Command;

final class SincronizarPermisos extends Command
{
    protected $signature = 'permisos:sincronizar';

    protected $description = 'Sincroniza la tabla de permisos con config/permisos.php';

    public function handle(CatalogoPermisos $catalogo): int
    {
        $catalogo->sincronizar();
        $this->info(count($catalogo->nombres()).' permisos sincronizados.');

        return self::SUCCESS;
    }
}
