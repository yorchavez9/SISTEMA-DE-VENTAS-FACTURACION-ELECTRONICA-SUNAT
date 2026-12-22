<?php

namespace App\Models;

use App\Core\Tenancy\EmpresaContext;
use App\Modules\Auth\Support\Impersonacion;
use Spatie\Activitylog\Models\Activity;

/**
 * Registro de auditoría. Guarda la empresa activa para el aislamiento por tenant.
 * Se consulta filtrando por empresa_id explícitamente (ver AuditoriaController).
 */
class Actividad extends Activity
{
    protected static function booted(): void
    {
        static::creating(function (Actividad $actividad): void {
            $actividad->empresa_id ??= app(EmpresaContext::class)->id()
                ?? ($actividad->subject_type === (new Empresa)->getMorphClass() ? $actividad->subject_id : null);
            $actividad->ip ??= request()?->ip();
            // Lo hizo soporte dentro de la cuenta del cliente.
            if (($impersonador = Impersonacion::impersonadorId()) !== null) {
                $actividad->properties = collect($actividad->properties)->put('impersonado_por', $impersonador);
            }
        });
    }
}
