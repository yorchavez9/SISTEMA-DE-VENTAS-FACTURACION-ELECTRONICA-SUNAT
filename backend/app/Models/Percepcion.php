<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Comprobante de percepción (tipo 40) emitido al cobrar una factura al crédito sujeta a percepción. */
class Percepcion extends ComprobanteTributario
{
    protected $table = 'percepciones';

    protected $fillable = [
        'comprobante_id', 'caja_movimiento_id', 'devolucion_movimiento_id', 'serie_id', 'serie', 'correlativo', 'fecha_emision', 'importe', 'porcentaje', 'monto',
        'sunat_estado', 'sunat_codigo', 'sunat_mensaje', 'api_id', 'enviado_at', 'envio_error', 'user_id',
    ];

    public function tipoDocumento(): string
    {
        return '40';
    }

    public function comprobante(): BelongsTo
    {
        return $this->belongsTo(Comprobante::class);
    }
}
