<?php

namespace App\Modules\Seguridad\Support;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Lee el catálogo de config/permisos.php y lo sincroniza con la tabla de permisos.
 */
final class CatalogoPermisos
{
    public const GUARD = 'web';

    /** @return list<string> */
    public function nombres(): array
    {
        $nombres = [];
        foreach (config('permisos.modulos') as $modulo => $definicion) {
            foreach (array_keys($definicion['acciones']) as $accion) {
                $nombres[] = "{$modulo}.{$accion}";
            }
        }

        return $nombres;
    }

    /**
     * @return list<array{modulo: string, label: string, permisos: list<array{name: string, label: string}>}>
     */
    public function agrupado(): array
    {
        $grupos = [];
        foreach (config('permisos.modulos') as $modulo => $definicion) {
            $permisos = [];
            foreach ($definicion['acciones'] as $accion => $label) {
                $permisos[] = ['name' => "{$modulo}.{$accion}", 'label' => $label];
            }
            $grupos[] = ['modulo' => $modulo, 'label' => $definicion['label'], 'permisos' => $permisos];
        }

        return $grupos;
    }

    public function esAdministrador(string $rol): bool
    {
        return $rol === config('permisos.rol_administrador');
    }

    /**
     * Crea los permisos faltantes y elimina los que ya no existen en el catálogo.
     */
    public function sincronizar(): void
    {
        $nombres = $this->nombres();

        foreach ($nombres as $nombre) {
            Permission::findOrCreate($nombre, self::GUARD);
        }

        Permission::query()->where('guard_name', self::GUARD)->whereNotIn('name', $nombres)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
