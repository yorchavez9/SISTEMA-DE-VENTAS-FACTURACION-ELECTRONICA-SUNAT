<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Plan comercial de este SaaS (no confundir con el plan de la API de facturación). Límite null = sin límite. */
class PlanSaas extends Model
{
    protected $table = 'planes_saas';

    protected $fillable = [
        'nombre', 'slug', 'descripcion', 'precio_mensual', 'precio_anual', 'max_empresas', 'max_usuarios',
        'max_sucursales', 'max_comprobantes_mes', 'modulos', 'activo',
    ];

    protected function casts(): array
    {
        return ['precio_mensual' => 'decimal:2', 'precio_anual' => 'decimal:2', 'activo' => 'boolean', 'modulos' => 'array'];
    }

    public function suscripcionesVigentes(): HasMany
    {
        return $this->hasMany(SuscripcionSaas::class, 'plan_id')->where('estado', SuscripcionSaas::VIGENTE);
    }
}
