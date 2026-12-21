<?php

namespace App\Models;

use App\Core\Tenancy\BelongsToEmpresa;
use App\Modules\Organizacion\Enums\TipoSerie;
use App\Modules\Organizacion\Support\AuditaOrganizacion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Serie extends Model
{
    use AuditaOrganizacion, BelongsToEmpresa;

    protected $table = 'series';

    protected $fillable = ['sucursal_id', 'tipo_comprobante', 'serie', 'correlativo_actual', 'activo', 'api_serie_id', 'api_error'];

    protected function casts(): array
    {
        return ['tipo_comprobante' => TipoSerie::class, 'correlativo_actual' => 'integer', 'activo' => 'boolean'];
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class);
    }
}
