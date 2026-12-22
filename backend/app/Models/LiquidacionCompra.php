<?php

namespace App\Models;

use App\Core\Tenancy\BelongsToEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/** Liquidación de compra (tipo 04) a un vendedor sin RUC. La API asigna su número, calcula las retenciones y la envía a SUNAT. */
class LiquidacionCompra extends Model
{
    use BelongsToEmpresa;

    protected $table = 'liquidaciones_compra';

    public const TIPO = '04';

    public const POR_ENVIAR = 'por_enviar';

    public const ENVIADO = 'enviado';

    public const ACEPTADO = 'aceptado';

    public const RECHAZADO = 'rechazado';

    /** La API no la recibió por sus datos: se corrige el motivo y se reintenta, o se descarta. */
    public const ERROR = 'error';

    /** Dejada sin efecto aquí (nunca aceptada por SUNAT): el stock que ingresó se retiró. */
    public const DESCARTADO = 'descartado';

    public const EN_CURSO = [self::POR_ENVIAR, self::ENVIADO];

    public const ESTADOS = [self::POR_ENVIAR, self::ENVIADO, self::ACEPTADO, self::RECHAZADO, self::ERROR, self::DESCARTADO];

    protected $fillable = [
        'serie_id', 'serie', 'correlativo', 'fecha_emision', 'almacen_id', 'tercero_id', 'vendedor_tipo_doc', 'vendedor_num_doc', 'vendedor_nombre',
        'vendedor_direccion', 'vendedor_ubigeo', 'lugar_direccion', 'lugar_ubigeo', 'gravadas', 'igv', 'total', 'porcentaje_renta', 'renta', 'neto',
        'observacion', 'sunat_estado', 'sunat_codigo', 'sunat_mensaje', 'api_id', 'enviado_at', 'envio_error', 'user_id',
    ];

    protected $appends = ['numero'];

    protected function casts(): array
    {
        return [
            'fecha_emision' => 'date:Y-m-d', 'correlativo' => 'integer', 'api_id' => 'integer', 'enviado_at' => 'datetime',
            ...array_fill_keys(['gravadas', 'igv', 'total', 'porcentaje_renta', 'renta', 'neto'], 'decimal:2'),
        ];
    }

    /** Nunca llegó a la API (o la API rechazó sus datos), o SUNAT la rechazó: se puede descartar aquí. */
    public function descartable(): bool
    {
        return ($this->api_id === null && $this->enviado_at === null && in_array($this->sunat_estado, [self::ERROR, self::POR_ENVIAR], true))
            || $this->sunat_estado === self::RECHAZADO;
    }

    public function getNumeroAttribute(): string
    {
        return $this->serie.'-'.($this->correlativo ?? '…');
    }

    public function items(): HasMany
    {
        return $this->hasMany(LiquidacionCompraItem::class)->orderBy('id');
    }

    public function almacen(): BelongsTo
    {
        return $this->belongsTo(Almacen::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function movimientos(): MorphMany
    {
        return $this->morphMany(MovimientoInventario::class, 'documento')->orderBy('id');
    }
}
