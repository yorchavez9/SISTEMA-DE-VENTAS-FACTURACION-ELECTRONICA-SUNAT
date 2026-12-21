<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Pertenece a la empresa a través de su compra. */
class CompraItem extends Model
{
    public $timestamps = false;

    protected $fillable = ['producto_id', 'codigo', 'descripcion', 'unidad', 'gravado', 'cantidad', 'valor', 'igv', 'total', 'costo_unitario'];

    protected function casts(): array
    {
        return [
            'gravado' => 'boolean', 'cantidad' => 'decimal:6', 'costo_unitario' => 'decimal:6',
            'valor' => 'decimal:2', 'igv' => 'decimal:2', 'total' => 'decimal:2',
        ];
    }

    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class);
    }
}
