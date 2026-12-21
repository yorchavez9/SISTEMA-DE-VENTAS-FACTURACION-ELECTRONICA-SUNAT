<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SuscripcionSaas extends Model
{
    public const VIGENTE = 'vigente';

    public const REEMPLAZADA = 'reemplazada';

    protected $table = 'suscripciones_saas';

    protected $fillable = ['cuenta_id', 'plan_id', 'ciclo', 'estado', 'inicio', 'fin', 'monto', 'referencia', 'created_by'];

    protected function casts(): array
    {
        return ['inicio' => 'date:Y-m-d', 'fin' => 'date:Y-m-d', 'monto' => 'decimal:2'];
    }

    public function cuenta(): BelongsTo
    {
        return $this->belongsTo(Cuenta::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(PlanSaas::class, 'plan_id');
    }
}
