<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GuiaItem extends Model
{
    public $timestamps = false;

    protected $fillable = ['producto_id', 'codigo', 'descripcion', 'unidad', 'cantidad'];

    protected function casts(): array
    {
        return ['cantidad' => 'decimal:6'];
    }
}
