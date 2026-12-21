<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Anticipo aplicado en una venta: descuenta su importe del total de esa factura o boleta. */
class ComprobanteAnticipo extends Model
{
    public $timestamps = false;

    protected $fillable = ['anticipo_id', 'monto'];

    protected function casts(): array
    {
        return ['monto' => 'decimal:2'];
    }

    /** La factura o boleta de anticipo. */
    public function anticipo(): BelongsTo
    {
        return $this->belongsTo(Comprobante::class, 'anticipo_id');
    }

    /** La venta que lo aplica. */
    public function comprobante(): BelongsTo
    {
        return $this->belongsTo(Comprobante::class);
    }
}
