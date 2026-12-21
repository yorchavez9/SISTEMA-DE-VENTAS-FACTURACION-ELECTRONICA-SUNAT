<?php

namespace App\Models;

use App\Core\Tenancy\BelongsToEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Desde que un cajero abre la caja hasta que cuenta el efectivo y la cierra. */
class CajaTurno extends Model
{
    use BelongsToEmpresa;

    protected $table = 'caja_turnos';

    protected $fillable = [
        'caja_id', 'user_id', 'abierto_at', 'monto_apertura', 'cerrado_at', 'cerrado_por', 'monto_esperado', 'monto_declarado',
        'diferencia', 'observacion', 'caja_abierta_id', 'usuario_abierto_id',
    ];

    protected $hidden = ['caja_abierta_id', 'usuario_abierto_id'];

    protected function casts(): array
    {
        return [
            ...array_fill_keys(['monto_apertura', 'monto_esperado', 'monto_declarado', 'diferencia'], 'decimal:2'),
            'abierto_at' => 'datetime', 'cerrado_at' => 'datetime',
        ];
    }

    public function caja(): BelongsTo
    {
        return $this->belongsTo(Caja::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function cerradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cerrado_por');
    }

    public function movimientos(): HasMany
    {
        return $this->hasMany(CajaMovimiento::class);
    }
}
