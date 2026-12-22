<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Pertenece a la empresa a través de su cotización. */
class CotizacionItem extends Model
{
    public $timestamps = false;

    protected $fillable = ['producto_id', 'codigo', 'descripcion', 'unidad', 'cantidad', 'precio_unitario', 'descuento', 'total'];

    protected function casts(): array
    {
        return ['cantidad' => 'decimal:6', 'precio_unitario' => 'decimal:6', 'descuento' => 'decimal:2', 'total' => 'decimal:2'];
    }

    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class);
    }
}
