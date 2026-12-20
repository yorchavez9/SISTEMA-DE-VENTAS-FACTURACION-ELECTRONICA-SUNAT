<?php

namespace App\Modules\Seguridad\Http\Resources;

use App\Modules\Seguridad\Support\CatalogoPermisos;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Spatie\Permission\Models\Role;

/** @mixin Role */
final class RolResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $catalogo = app(CatalogoPermisos::class);
        $esAdmin = $catalogo->esAdministrador($this->name);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'es_administrador' => $esAdmin,
            'permisos' => $esAdmin ? $catalogo->nombres() : $this->permissions->pluck('name')->values(),
            'usuarios_count' => (int) ($this->usuarios_count ?? 0),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
