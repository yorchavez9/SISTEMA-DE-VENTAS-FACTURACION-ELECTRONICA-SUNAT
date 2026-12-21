<?php

namespace App\Models;

use App\Core\Tenancy\BelongsToEmpresa;
use App\Modules\Organizacion\Support\AuditaOrganizacion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Sucursal extends Model
{
    use AuditaOrganizacion, BelongsToEmpresa;

    /** SUNAT exige 0000 para el establecimiento principal. */
    public const COD_PRINCIPAL = '0000';

    protected $table = 'sucursales';

    protected $fillable = [
        'nombre', 'cod_local', 'direccion', 'ubigeo', 'telefono', 'email', 'es_principal', 'activo',
        'api_sucursal_id', 'api_error',
    ];

    protected function casts(): array
    {
        return ['es_principal' => 'boolean', 'activo' => 'boolean'];
    }

    protected static function booted(): void
    {
        // Bloque sin retorno: si el listener devuelve false, Eloquent cancela el guardado.
        static::saving(function (Sucursal $s): void {
            $s->es_principal = $s->cod_local === self::COD_PRINCIPAL;
        });
    }

    public function almacenes(): HasMany
    {
        return $this->hasMany(Almacen::class);
    }

    public function cajas(): HasMany
    {
        return $this->hasMany(Caja::class);
    }

    public function series(): HasMany
    {
        return $this->hasMany(Serie::class);
    }
}
