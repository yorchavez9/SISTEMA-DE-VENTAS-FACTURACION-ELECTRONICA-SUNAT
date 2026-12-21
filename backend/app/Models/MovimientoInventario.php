<?php

namespace App\Models;

use App\Core\Tenancy\BelongsToEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/** Línea de kardex, inmutable. */
class MovimientoInventario extends Model
{
    use BelongsToEmpresa;

    public const UPDATED_AT = null;

    protected $table = 'movimientos_inventario';

    protected $fillable = [
        'almacen_id', 'producto_id', 'tipo', 'motivo', 'cantidad', 'costo_unitario', 'costo_total',
        'saldo_cantidad', 'saldo_costo_promedio', 'documento_type', 'documento_id', 'user_id',
    ];

    protected static function booted(): void
    {
        $impedir = fn () => throw new \LogicException('El kardex no se modifica: registre un movimiento contrario.');
        static::updating($impedir);
        static::deleting($impedir);
    }

    protected function casts(): array
    {
        return array_fill_keys(['cantidad', 'costo_unitario', 'costo_total', 'saldo_cantidad', 'saldo_costo_promedio'], 'decimal:6');
    }

    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class);
    }

    public function documento(): MorphTo
    {
        return $this->morphTo();
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
