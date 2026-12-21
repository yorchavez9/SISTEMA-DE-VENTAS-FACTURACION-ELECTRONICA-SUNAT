<?php

namespace App\Models;

use App\Core\Tenancy\BelongsToEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/** Comprobante recibido de un proveedor. No se edita: se anula y se registra otra vez. */
class Compra extends Model
{
    use BelongsToEmpresa;

    public const FACTURA = '01';

    /** Cat.01: lo que se puede recibir de un proveedor. */
    public const TIPOS = [self::FACTURA, '03', '12', '00'];

    protected $fillable = [
        'almacen_id', 'tercero_id', 'proveedor_num_doc', 'proveedor_nombre', 'tipo_comprobante', 'serie', 'correlativo', 'numero',
        'fecha_emision', 'fecha_vencimiento', 'forma_pago', 'credito_fiscal', 'tasa_igv', 'gravadas', 'no_gravadas', 'igv', 'redondeo', 'total',
        'observacion', 'estado', 'motivo_anulacion', 'user_id', 'vigente',
    ];

    protected $hidden = ['vigente'];

    protected function casts(): array
    {
        return [
            'fecha_emision' => 'date:Y-m-d', 'fecha_vencimiento' => 'date:Y-m-d', 'credito_fiscal' => 'boolean', 'vigente' => 'boolean',
            ...array_fill_keys(['tasa_igv', 'gravadas', 'no_gravadas', 'igv', 'redondeo', 'total'], 'decimal:2'),
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(CompraItem::class)->orderBy('id');
    }

    public function almacen(): BelongsTo
    {
        return $this->belongsTo(Almacen::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** Comprobantes de retención que cubren esta factura (uno puede agrupar varias facturas). */
    public function retenciones(): BelongsToMany
    {
        return $this->belongsToMany(Retencion::class, 'retencion_documentos')->withPivot(['importe', 'monto'])->orderBy('retenciones.id');
    }

    public function pagos(): HasMany
    {
        return $this->hasMany(CajaMovimiento::class)->orderBy('id');
    }

    public function movimientos(): MorphMany
    {
        return $this->morphMany(MovimientoInventario::class, 'documento')->orderBy('id');
    }
}
