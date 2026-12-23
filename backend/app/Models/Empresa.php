<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Empresa extends Model
{
    use HasFactory, HasUuids, LogsActivity, SoftDeletes;

    public const ESTADO_ACTIVA = 'activa';

    /** Nadie entra a una empresa inactiva; sus datos se conservan. */
    public const ESTADO_INACTIVA = 'inactiva';

    protected $fillable = [
        'ruc', 'razon_social', 'nombre_comercial', 'direccion', 'ubigeo', 'departamento', 'provincia',
        'distrito', 'telefono', 'email', 'tax_regime', 'nrus_categoria', 'igv_rate_override', 'entorno',
        'es_agente_retencion', 'es_agente_percepcion', 'cuenta_detracciones', 'boleta_envio_default',
        'envio_diferido', 'moneda_base', 'logo_path', 'icono_path', 'mensaje_agradecimiento', 'estado',
        'telefonos', 'emails', 'mensaje_promocional', 'cuentas_en_comprobantes', 'billeteras_digitales',
    ];

    protected function casts(): array
    {
        return [
            'igv_rate_override' => 'decimal:4',
            'es_agente_retencion' => 'boolean',
            'es_agente_percepcion' => 'boolean',
            'envio_diferido' => 'boolean',
            'telefonos' => 'array',
            'emails' => 'array',
            'cuentas_en_comprobantes' => 'array',
            'billeteras_digitales' => 'array',
        ];
    }

    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    public function cuenta(): BelongsTo
    {
        return $this->belongsTo(Cuenta::class);
    }

    public function usuarios(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivot('estado')->withTimestamps();
    }

    public function integracion(): HasOne
    {
        return $this->hasOne(EmpresaIntegracion::class);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('empresas')
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }
}
