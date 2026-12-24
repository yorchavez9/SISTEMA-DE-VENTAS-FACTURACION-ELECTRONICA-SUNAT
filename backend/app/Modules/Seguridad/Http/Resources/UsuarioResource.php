<?php

namespace App\Modules\Seguridad\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin User */
final class UsuarioResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $rol = $this->roles->first();

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            // Estado en esta empresa: del pivot (detalle) o de la columna estado_empresa (listado).
            'estado' => $this->pivot?->estado ?? $this->estado_empresa ?? $this->estado,
            'rol' => $rol ? ['id' => $rol->id, 'name' => $rol->name] : null,
            'dos_pasos' => $this->tieneDosPasos(),
            'es_propietario' => $this->id === $this->cuenta?->owner_user_id,
            // Vacío: trabaja con todos.
            'almacenes' => $this->whenLoaded('almacenes', fn () => $this->almacenes->pluck('id')->values()),
            'ultimo_acceso_at' => $this->ultimo_acceso_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
