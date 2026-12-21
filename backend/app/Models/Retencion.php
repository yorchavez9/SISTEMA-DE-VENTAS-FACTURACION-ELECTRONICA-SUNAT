<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Comprobante de retención (tipo 20) emitido al pagar a un proveedor. Puede cubrir varias de sus facturas (documentos);
 * compra_id es la primera, importe y monto son los totales.
 */
class Retencion extends ComprobanteTributario
{
    protected $table = 'retenciones';

    protected $fillable = [
        'compra_id', 'caja_movimiento_id', 'serie_id', 'serie', 'correlativo', 'fecha_emision', 'importe', 'porcentaje', 'monto',
        'sunat_estado', 'sunat_codigo', 'sunat_mensaje', 'api_id', 'enviado_at', 'envio_error', 'user_id',
    ];

    public function tipoDocumento(): string
    {
        return '20';
    }

    public function compra(): BelongsTo
    {
        return $this->belongsTo(Compra::class);
    }

    public function documentos(): HasMany
    {
        return $this->hasMany(RetencionDocumento::class)->orderBy('id');
    }
}
