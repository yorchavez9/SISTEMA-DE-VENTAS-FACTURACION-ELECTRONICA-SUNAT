<?php

namespace App\Modules\Organizacion\Support;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Almacen;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Almacenes con los que puede trabajar un usuario en la empresa activa. Sin almacenes asignados, o siendo el
 * propietario de la cuenta, puede con todos (null).
 */
final class AlmacenesPermitidos
{
    /** @var array<string, list<int>|null> */
    private array $memo = [];

    public function __construct(private readonly EmpresaContext $context) {}

    /** @return list<int>|null */
    public function ids(User $user): ?array
    {
        $clave = $this->context->id().':'.$user->id;
        if (! array_key_exists($clave, $this->memo)) {
            $propietario = $user->id === $user->cuenta?->owner_user_id;
            // Almacen lleva el alcance de la empresa activa.
            $ids = $propietario ? [] : $user->almacenes()->pluck('almacenes.id')->map(fn ($id) => (int) $id)->all();
            $this->memo[$clave] = $ids === [] ? null : $ids;
        }

        return $this->memo[$clave];
    }

    /**
     * @template T of Builder
     *
     * @param  T  $query
     * @return T
     */
    public function filtrar(Builder $query, User $user, string $columna = 'id'): Builder
    {
        $ids = $this->ids($user);

        return $ids === null ? $query : $query->whereIn($columna, $ids);
    }

    public function puede(User $user, int $almacenId): bool
    {
        $ids = $this->ids($user);

        return $ids === null || in_array($almacenId, $ids, true);
    }

    public function exigir(User $user, int $almacenId, string $campo = 'almacen_id'): void
    {
        if (! $this->puede($user, $almacenId)) {
            $nombre = Almacen::query()->whereKey($almacenId)->value('nombre') ?? 'ese almacén';
            throw ValidationException::withMessages([$campo => "No tiene acceso al almacén {$nombre}."]);
        }
    }

    /** Tras cambiar las asignaciones dentro de la misma petición. */
    public function olvidar(): void
    {
        $this->memo = [];
    }
}
