<?php

namespace App\Models;

use App\Core\Tenancy\BelongsToEmpresa;
use App\Modules\Catalogo\Support\AuditaCatalogo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Categoria extends Model
{
    use AuditaCatalogo, BelongsToEmpresa;

    protected $table = 'categorias';

    protected $fillable = ['nombre'];

    public function productos(): HasMany
    {
        return $this->hasMany(Producto::class);
    }
}
