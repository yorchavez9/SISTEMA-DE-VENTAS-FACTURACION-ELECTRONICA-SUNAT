<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LiquidacionCompraItem extends Model
{
    protected $fillable = ['producto_id', 'descripcion', 'unidad', 'cod_producto_sunat', 'cantidad', 'valor_unitario', 'valor', 'igv'];

    protected function casts(): array
    {
        return ['cantidad' => 'decimal:6', 'valor_unitario' => 'decimal:6', 'valor' => 'decimal:2', 'igv' => 'decimal:2'];
    }

    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class);
    }
}
