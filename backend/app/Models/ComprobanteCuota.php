<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ComprobanteCuota extends Model
{
    public $timestamps = false;

    protected $fillable = ['numero', 'monto', 'fecha_pago'];

    protected function casts(): array
    {
        return ['monto' => 'decimal:2', 'fecha_pago' => 'date:Y-m-d'];
    }
}
