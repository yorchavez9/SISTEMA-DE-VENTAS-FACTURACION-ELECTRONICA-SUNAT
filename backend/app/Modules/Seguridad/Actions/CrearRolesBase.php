<?php

namespace App\Modules\Seguridad\Actions;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Empresa;
use App\Modules\Seguridad\Support\CatalogoPermisos;
use Spatie\Permission\Models\Role;

/**
 * Crea en la empresa los roles definidos en config('permisos.roles_base').
 */
final class CrearRolesBase
{
    public function __construct(
        private readonly EmpresaContext $context,
        private readonly CatalogoPermisos $catalogo,
    ) {}

    public function ejecutar(Empresa $empresa): void
    {
        $this->context->run($empresa, function (Empresa $empresa): void {
            foreach (config('permisos.roles_base') as $nombre => $permisos) {
                $rol = Role::findOrCreate($nombre, CatalogoPermisos::GUARD);

                // El Administrador tiene acceso total vía Gate::before; no necesita permisos asignados.
                $rol->syncPermissions($permisos === '*' ? [] : $permisos);
            }
        });
    }
}
