<?php

namespace App\Models;

use App\Core\Tenancy\BelongsToEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Pedido a SUNAT de anular un comprobante que ya había aceptado. Usa los estados de ResumenDiario. */
class Baja extends Model
{
    use BelongsToEmpresa;

    public const COMUNICACION = 'RA';

    public const RESUMEN = 'RC';

    public const EN_CURSO = [ResumenDiario::POR_ENVIAR, ResumenDiario::SIN_RESPUESTA, ResumenDiario::ENVIADO];

    protected $fillable = [
        'comprobante_id', 'via', 'motivo', 'estado', 'api_id', 'identificador', 'sunat_codigo', 'sunat_mensaje', 'envio_error', 'user_id',
    ];

    public function comprobante(): BelongsTo
    {
        return $this->belongsTo(Comprobante::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
