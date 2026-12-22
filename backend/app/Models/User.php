<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'email', 'password', 'estado'])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, LogsActivity, Notifiable;

    public const ESTADO_ACTIVO = 'activo';

    public const ESTADO_INACTIVO = 'inactivo';

    protected $guard_name = 'web';

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'ultimo_acceso_at' => 'datetime',
            'password' => 'hashed',
            'es_superadmin' => 'boolean',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    public function cuenta(): BelongsTo
    {
        return $this->belongsTo(Cuenta::class);
    }

    /** Almacenes asignados; con el alcance de la empresa activa, solo los de esa empresa. */
    public function almacenes(): BelongsToMany
    {
        return $this->belongsToMany(Almacen::class)->withTimestamps();
    }

    public function empresas(): BelongsToMany
    {
        return $this->belongsToMany(Empresa::class)->withPivot('estado')->withTimestamps();
    }

    /**
     * Empresas activas de su cuenta a las que el usuario tiene acceso activo.
     */
    public function empresasAccesibles(): BelongsToMany
    {
        return $this->empresas()
            ->wherePivot('estado', self::ESTADO_ACTIVO)
            ->where('empresas.cuenta_id', $this->cuenta_id)
            ->where('empresas.estado', Empresa::ESTADO_ACTIVA)
            ->orderBy('empresas.razon_social');
    }

    public function puedeIngresar(): bool
    {
        if ($this->estado !== self::ESTADO_ACTIVO) {
            return false;
        }

        if ($this->es_superadmin) {
            return true;
        }

        return $this->cuenta !== null && $this->cuenta->permiteIngreso();
    }

    public function scopeDeCuenta(Builder $query, int $cuentaId): Builder
    {
        return $query->where('cuenta_id', $cuentaId);
    }

    /** Tiene la verificación en dos pasos activa (confirmada con un código). */
    public function tieneDosPasos(): bool
    {
        return $this->two_factor_confirmed_at !== null && $this->two_factor_secret !== null;
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('usuarios')
            ->logOnly(['name', 'email', 'estado'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }
}
