<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrdenCompraItem extends Model
{
    public $timestamps = false;

    protected $fillable = ['producto_id', 'codigo', 'descripcion', 'unidad', 'cantidad', 'precio', 'total'];

    protected function casts(): array
    {
        return ['cantidad' => 'decimal:6', 'precio' => 'decimal:6', 'total' => 'decimal:2'];
    }

    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class);
    }
}
