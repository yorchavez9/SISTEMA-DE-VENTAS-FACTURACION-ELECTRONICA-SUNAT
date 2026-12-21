<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Factura que cubre un comprobante de retención: cuánto se canceló de ella y cuánto se retuvo. */
class RetencionDocumento extends Model
{
    protected $table = 'retencion_documentos';

    public $timestamps = false;

    protected $fillable = ['compra_id', 'caja_movimiento_id', 'importe', 'monto'];

    protected function casts(): array
    {
        return ['importe' => 'decimal:2', 'monto' => 'decimal:2'];
    }

    public function compra(): BelongsTo
    {
        return $this->belongsTo(Compra::class);
    }

    public function retencion(): BelongsTo
    {
        return $this->belongsTo(Retencion::class);
    }
}
