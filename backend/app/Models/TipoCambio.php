<?php

namespace App\Models;

use App\Core\Tenancy\BelongsToEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Tipo de cambio venta USD → PEN de un día, registrado por la empresa. */
class TipoCambio extends Model
{
    use BelongsToEmpresa;

    protected $table = 'tipos_cambio';

    protected $fillable = ['fecha', 'venta', 'user_id'];

    protected function casts(): array
    {
        return ['fecha' => 'date:Y-m-d', 'venta' => 'decimal:4'];
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** El de hoy (hora de Lima), o null si aún no se registró. */
    public static function hoy(): ?string
    {
        return self::query()->whereDate('fecha', today())->value('venta');
    }
}
