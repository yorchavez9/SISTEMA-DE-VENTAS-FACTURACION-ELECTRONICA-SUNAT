<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Pago que un cliente hizo por su suscripción (cobro manual: transferencia, Yape, etc.). */
class PagoSaas extends Model
{
    public const MEDIOS = ['transferencia', 'deposito', 'yape', 'plin', 'tarjeta', 'efectivo', 'otro'];

    protected $table = 'pagos_saas';

    protected $fillable = ['cuenta_id', 'suscripcion_id', 'fecha', 'monto', 'medio', 'referencia', 'nota', 'created_by'];

    protected function casts(): array
    {
        return ['fecha' => 'date:Y-m-d', 'monto' => 'decimal:2'];
    }

    public function suscripcion(): BelongsTo
    {
        return $this->belongsTo(SuscripcionSaas::class, 'suscripcion_id');
    }

    public function registradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
