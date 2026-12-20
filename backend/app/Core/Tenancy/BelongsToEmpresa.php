<?php

namespace App\Core\Tenancy;

use App\Models\Empresa;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Para todo modelo de negocio: aplica EmpresaScope y asigna empresa_id al crear.
 * No usar withoutGlobalScope(EmpresaScope::class) fuera del módulo de plataforma.
 */
trait BelongsToEmpresa
{
    public static function bootBelongsToEmpresa(): void
    {
        static::addGlobalScope(new EmpresaScope);

        static::creating(function ($model): void {
            $actual = app(EmpresaContext::class)->require()->id;

            if (empty($model->empresa_id)) {
                $model->empresa_id = $actual;
            } elseif ((int) $model->empresa_id !== $actual) {
                throw new \LogicException('No se puede crear un registro para otra empresa.');
            }
        });
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }
}
