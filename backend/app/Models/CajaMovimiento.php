<?php

namespace App\Models;

use App\Core\Tenancy\BelongsToEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Dinero que entra o sale en un turno. No se edita ni se borra: se compensa con otro movimiento. */
class CajaMovimiento extends Model
{
    use BelongsToEmpresa;

    public const EFECTIVO = 'efectivo';

    public const METODOS = [self::EFECTIVO, 'tarjeta', 'yape', 'plin', 'transferencia'];

    protected $table = 'caja_movimientos';

    protected $fillable = ['caja_turno_id', 'tipo', 'origen', 'metodo', 'cuenta_bancaria_id', 'monto', 'importe_documento', 'concepto', 'referencia', 'comprobante_id', 'compra_id', 'liquidacion_compra_id', 'user_id'];

    /** Lo que no es efectivo va a la cuenta bancaria de su medio, si hay una configurada. */
    protected static function booted(): void
    {
        static::creating(function (self $m): void {
            $m->cuenta_bancaria_id ??= CuentaBancaria::paraMetodo($m->metodo)?->id;
        });
    }

    public function cuentaBancaria(): BelongsTo
    {
        return $this->belongsTo(CuentaBancaria::class);
    }

    protected function casts(): array
    {
        return ['monto' => 'decimal:2', 'importe_documento' => 'decimal:2'];
    }

    public function turno(): BelongsTo
    {
        return $this->belongsTo(CajaTurno::class, 'caja_turno_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
