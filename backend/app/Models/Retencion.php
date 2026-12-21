<?php

namespace App\Models;

use App\Core\Tenancy\BelongsToEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Comprobante de retención (tipo 20) emitido al pagar a un proveedor. */
class Retencion extends Model
{
    use BelongsToEmpresa;

    protected $table = 'retenciones';

    public const POR_ENVIAR = 'por_enviar';

    public const ENVIADO = 'enviado';

    public const ACEPTADO = 'aceptado';

    public const RECHAZADO = 'rechazado';

    /** Necesita que el usuario revise: la API rechazó los datos o no se sabe si llegó. */
    public const ERROR = 'error';

    /** Se anuló la compra antes de que llegara a la API. */
    public const ANULADO = 'anulado';

    public const EN_CURSO = [self::POR_ENVIAR, self::ENVIADO];

    protected $fillable = [
        'compra_id', 'caja_movimiento_id', 'serie_id', 'serie', 'correlativo', 'fecha_emision', 'importe', 'porcentaje', 'monto',
        'sunat_estado', 'sunat_codigo', 'sunat_mensaje', 'api_id', 'enviado_at', 'envio_error', 'user_id',
    ];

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

    public function compra(): BelongsTo
    {
        return $this->belongsTo(Compra::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
