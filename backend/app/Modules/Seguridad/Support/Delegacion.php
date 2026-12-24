<?php

namespace App\Modules\Seguridad\Support;

use App\Models\User;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

/**
 * Nadie entrega más poder del que tiene: quien no es Administrador solo asigna roles, arma roles o gestiona
 * usuarios cuyos permisos ya tiene. Sin esto, un permiso como usuarios.crear o roles.editar equivale a
 * Administrador (crear un usuario Administrador, o sumarse permisos al propio rol).
 */
final class Delegacion
{
    public function __construct(private readonly CatalogoPermisos $catalogo) {}

    public function esAdministrador(User $user): bool
    {
        return $user->hasRole((string) config('permisos.rol_administrador'));
    }

    /** @param list<string> $permisos */
    public function exigirPermisos(User $actor, array $permisos, string $campo = 'permisos'): void
    {
        if ($this->esAdministrador($actor)) {
            return;
        }
        $propios = $actor->getAllPermissions()->pluck('name')->all();
        if (array_diff($permisos, $propios) !== []) {
            throw ValidationException::withMessages([$campo => 'Solo puede otorgar permisos que usted también tiene.']);
        }
    }

    /** Asignar un rol a alguien. */
    public function exigirRol(User $actor, Role $rol, string $campo = 'rol_id'): void
    {
        if ($this->esAdministrador($actor)) {
            return;
        }
        if ($this->catalogo->esAdministrador($rol->name)) {
            throw ValidationException::withMessages([$campo => 'Solo un Administrador puede asignar el rol Administrador.']);
        }
        $this->exigirPermisos($actor, $rol->permissions->pluck('name')->all(), $campo);
    }

    /** Editar, cambiar la clave o quitar el acceso a un usuario: solo si su rol actual no supera al del actor. */
    public function exigirUsuario(User $actor, User $usuario): void
    {
        foreach ($usuario->roles as $rol) {
            $this->exigirRol($actor, $rol, 'usuario');
        }
    }
}
