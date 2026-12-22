<?php

namespace App\Models;

use App\Core\Tenancy\BelongsToEmpresa;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/** Factura, boleta o nota de crédito. Los importes y datos del cliente no cambian después de emitir. */
class Comprobante extends Model
{
    use BelongsToEmpresa;

    public const FACTURA = '01';

    public const BOLETA = '03';

    public const NOTA_CREDITO = '07';

    public const NOTA_DEBITO = '08';

    public const SOLES = 'PEN';

    public const DOLARES = 'USD';

    /** Símbolo para mensajes: S/ o US$. */
    public static function simbolo(?string $moneda): string
    {
        return $moneda === self::DOLARES ? 'US$' : 'S/';
    }

    /** Un importe de este comprobante convertido a soles al tipo de cambio con que se emitió. */
    public function aSoles(string|BigDecimal $importe): BigDecimal
    {
        $n = BigDecimal::of((string) $importe);

        return ($this->tipo_cambio === null ? $n : $n->multipliedBy($this->tipo_cambio))->toScale(2, RoundingMode::HalfUp);
    }

    /** Soles recibidos o devueltos, en la moneda de este comprobante. */
    public function enMoneda(string|BigDecimal $soles): BigDecimal
    {
        $n = BigDecimal::of((string) $soles);

        return $this->tipo_cambio === null ? $n->toScale(2) : $n->dividedBy($this->tipo_cambio, 2, RoundingMode::HalfUp);
    }

    /** Venta interna: no es un comprobante de pago ni va a SUNAT. Al convertirla, esta misma fila pasa a ser la boleta o factura. */
    public const NOTA_VENTA = 'NV';

    public const INTERNO = 'interno';

    public const POR_ENVIAR = 'por_enviar';

    /** La API rechazó los datos: requiere que alguien intervenga. */
    public const ERROR = 'error';

    public const PENDIENTE = 'pendiente';

    public const ENVIADO = 'enviado';

    public const ACEPTADO = 'aceptado';

    public const RECHAZADO = 'rechazado';

    public const ANULADO = 'anulado';

    public const ESTADOS_SUNAT = [
        self::POR_ENVIAR, self::ERROR, self::PENDIENTE, self::ENVIADO, self::ACEPTADO, self::RECHAZADO, self::ANULADO,
    ];

    protected $fillable = [
        'sucursal_id', 'almacen_id', 'serie_id', 'cotizacion_id', 'afectado_id', 'cod_motivo', 'des_motivo', 'tipo_comprobante', 'serie', 'correlativo', 'numero', 'nota_venta', 'nota_venta_api_id', 'nota_venta_api_error', 'nota_venta_api_pagos', 'es_anticipo', 'fecha_emision',
        'fecha_vencimiento', 'moneda', 'tipo_cambio', 'forma_pago', 'tercero_id', 'cliente_tipo_doc', 'cliente_num_doc', 'cliente_nombre',
        'cliente_direccion', 'gravadas', 'exoneradas', 'inafectas', 'exportacion', 'descuentos', 'isc', 'igv', 'icbper', 'anticipos', 'total', 'tasa_igv',
        'detraccion', 'percepcion', 'observacion', 'estado', 'envio_modo', 'sunat_estado', 'sunat_codigo', 'sunat_mensaje', 'sunat_notas',
        'hash_cpe', 'api_id', 'api_total', 'envio_error', 'user_id', 'resumen_id',
    ];

    protected function casts(): array
    {
        return [
            ...array_fill_keys(['gravadas', 'exoneradas', 'inafectas', 'exportacion', 'descuentos', 'isc', 'igv', 'icbper', 'anticipos', 'total', 'api_total'], 'decimal:2'),
            'es_anticipo' => 'boolean',
            'tasa_igv' => 'decimal:4', 'tipo_cambio' => 'decimal:4', 'fecha_emision' => 'date:Y-m-d', 'fecha_vencimiento' => 'date:Y-m-d',
            'detraccion' => 'array', 'percepcion' => 'array', 'sunat_notas' => 'array', 'nota_venta_api_pagos' => 'array',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(ComprobanteItem::class)->orderBy('id');
    }

    public function cuotas(): HasMany
    {
        return $this->hasMany(ComprobanteCuota::class)->orderBy('numero');
    }

    public function percepciones(): HasMany
    {
        return $this->hasMany(Percepcion::class);
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class);
    }

    public function almacen(): BelongsTo
    {
        return $this->belongsTo(Almacen::class);
    }

    public function resumen(): BelongsTo
    {
        return $this->belongsTo(ResumenDiario::class, 'resumen_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function cotizacion(): BelongsTo
    {
        return $this->belongsTo(Cotizacion::class);
    }

    /** En una nota: la factura o boleta que modifica. */
    public function afectado(): BelongsTo
    {
        return $this->belongsTo(self::class, 'afectado_id');
    }

    public function notas(): HasMany
    {
        return $this->hasMany(self::class, 'afectado_id')->orderBy('id');
    }

    /** Solo las de crédito: las que reducen lo vendido. */
    public function notasCredito(): HasMany
    {
        return $this->notas()->where('tipo_comprobante', self::NOTA_CREDITO);
    }

    /** Guías de remisión: las que declara la factura (en_factura) y las que despachan esta venta. */
    public function guias(): HasMany
    {
        return $this->hasMany(Guia::class)->orderBy('id');
    }

    /** Anticipos que esta venta aplica. */
    public function anticiposAplicados(): HasMany
    {
        return $this->hasMany(ComprobanteAnticipo::class);
    }

    /** En una factura o boleta de anticipo: las ventas donde se aplicó. */
    public function aplicaciones(): HasMany
    {
        return $this->hasMany(ComprobanteAnticipo::class, 'anticipo_id');
    }

    public function bajas(): HasMany
    {
        return $this->hasMany(Baja::class)->orderBy('id');
    }

    /** El último pedido de baja. */
    public function baja(): HasOne
    {
        return $this->hasOne(Baja::class)->latestOfMany();
    }

    /** Movimientos de caja: lo cobrado y lo devuelto. */
    public function cobros(): HasMany
    {
        return $this->hasMany(CajaMovimiento::class)->orderBy('id');
    }

    public function movimientos(): MorphMany
    {
        return $this->morphMany(MovimientoInventario::class, 'documento')->orderBy('id');
    }
}
