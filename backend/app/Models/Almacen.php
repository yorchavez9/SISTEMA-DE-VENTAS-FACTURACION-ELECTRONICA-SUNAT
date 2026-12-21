<?php

namespace App\Models;

use App\Core\Tenancy\BelongsToEmpresa;
use App\Modules\Organizacion\Support\AuditaOrganizacion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Almacen extends Model
{
    use AuditaOrganizacion, BelongsToEmpresa;

    protected $table = 'almacenes';

    protected $fillable = ['sucursal_id', 'nombre', 'es_principal', 'activo'];

    protected function casts(): array
    {
        return ['es_principal' => 'boolean', 'activo' => 'boolean'];
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class);
    }
}
