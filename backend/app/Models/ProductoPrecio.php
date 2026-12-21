<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Se accede solo a través de Producto, que ya está limitado a la empresa. */
class ProductoPrecio extends Model
{
    public $timestamps = false;

    protected $table = 'producto_precios';

    protected $fillable = ['lista_precio_id', 'cantidad_minima', 'precio'];

    protected function casts(): array
    {
        return ['cantidad_minima' => 'decimal:6', 'precio' => 'decimal:6'];
    }
}
