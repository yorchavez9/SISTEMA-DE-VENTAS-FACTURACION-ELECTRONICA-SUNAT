<?php

namespace App\Models;

use App\Core\Tenancy\BelongsToEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Comprobante de retención (20) o de percepción (40): uno por cada pago o cobro que los lleva.
 * La API asigna su número y lo envía a SUNAT.
 */
abstract class ComprobanteTributario extends Model
{
    use BelongsToEmpresa;

    public const POR_ENVIAR = 'por_enviar';

    public const ENVIADO = 'enviado';

    public const ACEPTADO = 'aceptado';

    public const RECHAZADO = 'rechazado';

    /** Necesita que el usuario revise: la API rechazó los datos o no se sabe si llegó. */
    public const ERROR = 'error';

    /** Se anuló el documento antes de que llegara a la API, o SUNAT aceptó su reversión. */
    public const ANULADO = 'anulado';

    public const EN_CURSO = [self::POR_ENVIAR, self::ENVIADO];

    public const ESTADOS = [self::POR_ENVIAR, self::ENVIADO, self::ACEPTADO, self::RECHAZADO, self::ERROR, self::ANULADO];

    protected $appends = ['numero'];

    protected function casts(): array
    {
        return [
            'fecha_emision' => 'date', 'importe' => 'decimal:2', 'porcentaje' => 'decimal:4', 'monto' => 'decimal:2',
            'enviado_at' => 'datetime', 'correlativo' => 'integer', 'api_id' => 'integer',
        ];
    }

    public function getNumeroAttribute(): string
    {
        return $this->serie.'-'.($this->correlativo ?? '…');
    }

    /** Tipo de comprobante: 20 o 40. */
    abstract public function tipoDocumento(): string;

    public function reversiones(): HasMany
    {
        return $this->hasMany(Reversion::class, $this->tipoDocumento() === '20' ? 'retencion_id' : 'percepcion_id')->orderBy('id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
