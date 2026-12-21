<?php

namespace App\Models;

use App\Core\Tenancy\BelongsToEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Pedido a SUNAT de revertir (RR) un comprobante de retención o de percepción aceptado. Usa los estados de ResumenDiario. */
class Reversion extends Model
{
    use BelongsToEmpresa;

    protected $table = 'reversiones';

    public const EN_CURSO = Baja::EN_CURSO;

    protected $fillable = [
        'retencion_id', 'percepcion_id', 'motivo', 'estado', 'api_id', 'identificador', 'sunat_codigo', 'sunat_mensaje', 'envio_error', 'user_id',
    ];

    public function retencion(): BelongsTo
    {
        return $this->belongsTo(Retencion::class);
    }

    public function percepcion(): BelongsTo
    {
        return $this->belongsTo(Percepcion::class);
    }

    public function documento(): ComprobanteTributario
    {
        return $this->retencion_id !== null ? $this->retencion()->firstOrFail() : $this->percepcion()->firstOrFail();
    }
}
