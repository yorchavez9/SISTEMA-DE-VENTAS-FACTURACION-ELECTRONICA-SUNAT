<?php

namespace App\Models;

use App\Core\Tenancy\BelongsToEmpresa;
use Illuminate\Database\Eloquent\Model;

/** Saldo por almacén y producto. Solo lo modifica App\Modules\Inventario\Services\Kardex. */
class Stock extends Model
{
    use BelongsToEmpresa;

    protected $fillable = ['almacen_id', 'producto_id', 'cantidad', 'costo_promedio'];

    protected function casts(): array
    {
        return ['cantidad' => 'decimal:6', 'costo_promedio' => 'decimal:6'];
    }
}
