<?php

namespace App\Models;

use App\Core\Tenancy\BelongsToEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Cuenta bancaria de la empresa; `metodos` son los medios de pago que recibe (uno solo por medio, entre las activas). */
class CuentaBancaria extends Model
{
    use BelongsToEmpresa;

    protected $table = 'cuentas_bancarias';

    protected $fillable = ['banco', 'numero', 'cci', 'moneda', 'metodos', 'activo'];

    protected function casts(): array
    {
        return ['metodos' => 'array', 'activo' => 'boolean'];
    }

    public function movimientos(): HasMany
    {
        return $this->hasMany(CajaMovimiento::class);
    }

    /** La cuenta activa en soles que recibe ese medio de pago (la caja maneja soles). */
    public static function paraMetodo(string $metodo): ?self
    {
        if ($metodo === CajaMovimiento::EFECTIVO) {
            return null;
        }

        return self::query()->where('activo', true)->where('moneda', 'PEN')->whereJsonContains('metodos', $metodo)->orderBy('id')->first();
    }
}
