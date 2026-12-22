<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Suscriptor del SaaS.
 */
class Cuenta extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    public const TRIAL = 'trial';

    public const ACTIVA = 'activa';

    public const VENCIDA = 'vencida';

    public const SUSPENDIDA = 'suspendida';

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

    public function suscripciones(): HasMany
    {
        return $this->hasMany(SuscripcionSaas::class);
    }

    public function pagos(): HasMany
    {
        return $this->hasMany(PagoSaas::class);
    }

    public function suscripcion(): HasOne
    {
        return $this->hasOne(SuscripcionSaas::class)->where('estado', SuscripcionSaas::VIGENTE);
    }

    /** El vencimiento se calcula al consultar: no depende de una tarea programada. */
    public function estadoEfectivo(): string
    {
        if (in_array($this->estado, [self::SUSPENDIDA, self::VENCIDA], true)) {
            return $this->estado;
        }

        return $this->suscripcion?->fin->isBefore(today()) ? self::VENCIDA : $this->estado;
    }

    public function soloLectura(): bool
    {
        return $this->estadoEfectivo() === self::VENCIDA;
    }

    /**
     * Vencida = solo lectura (middleware vigente); suspendida = sin ingreso.
     */
    public function permiteIngreso(): bool
    {
        return in_array($this->estado, self::ESTADOS_CON_INGRESO, true);
    }
}
