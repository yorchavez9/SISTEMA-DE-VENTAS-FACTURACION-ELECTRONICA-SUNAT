<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Suscriptor del SaaS.
 */
class Cuenta extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    public const ESTADOS_CON_INGRESO = ['trial', 'activa', 'vencida'];

    protected $fillable = ['nombre', 'email', 'telefono', 'estado', 'trial_hasta', 'owner_user_id'];

    protected function casts(): array
    {
        return ['trial_hasta' => 'datetime'];
    }

    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    public function empresas(): HasMany
    {
        return $this->hasMany(Empresa::class);
    }

    public function usuarios(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    /**
     * Vencida = solo lectura (se controla en F1); suspendida = sin ingreso.
     */
    public function permiteIngreso(): bool
    {
        return in_array($this->estado, self::ESTADOS_CON_INGRESO, true);
    }
}
