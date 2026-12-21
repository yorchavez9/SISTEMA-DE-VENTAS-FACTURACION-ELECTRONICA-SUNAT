<?php

namespace App\Models;

use App\Core\Tenancy\BelongsToEmpresa;
use App\Modules\Organizacion\Support\AuditaOrganizacion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Caja extends Model
{
    use AuditaOrganizacion, BelongsToEmpresa;

    protected $table = 'cajas';

    protected $fillable = ['sucursal_id', 'nombre', 'activo'];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class);
    }
}
