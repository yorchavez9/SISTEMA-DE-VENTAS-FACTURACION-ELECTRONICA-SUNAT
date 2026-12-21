<?php

namespace App\Models;

use App\Core\Tenancy\BelongsToEmpresa;
use App\Modules\Catalogo\Support\AuditaCatalogo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class ListaPrecio extends Model
{
    use AuditaCatalogo, BelongsToEmpresa;

    protected $table = 'listas_precio';

    protected $fillable = ['nombre'];

    public function productos(): BelongsToMany
    {
        return $this->belongsToMany(Producto::class, 'producto_precios');
    }
}
