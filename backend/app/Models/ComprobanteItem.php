<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Línea con los datos del producto al momento de emitir. */
class ComprobanteItem extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'producto_id', 'afectado_item_id', 'codigo', 'cod_producto_sunat', 'descripcion', 'unidad', 'cantidad', 'precio_unitario', 'descuento',
        'tip_afe_igv', 'tip_sis_isc', 'porcentaje_isc', 'factor_icbper', 'valor_venta', 'isc', 'igv', 'icbper', 'total',
    ];

    protected function casts(): array
    {
        return [
            ...array_fill_keys(['cantidad', 'precio_unitario'], 'decimal:6'),
            ...array_fill_keys(['porcentaje_isc', 'factor_icbper'], 'decimal:4'),
            ...array_fill_keys(['descuento', 'valor_venta', 'isc', 'igv', 'icbper', 'total'], 'decimal:2'),
        ];
    }

    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class);
    }
}
