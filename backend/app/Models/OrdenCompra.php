<?php

namespace App\Models;

use App\Core\Tenancy\BelongsToEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Pedido a un proveedor. Interno: no va a SUNAT ni mueve stock; lo hace la compra que la atiende. */
class OrdenCompra extends Model
{
    use BelongsToEmpresa;

    protected $table = 'ordenes_compra';

    public const EMITIDA = 'emitida';

    public const RECIBIDA = 'recibida';

    public const ANULADA = 'anulada';

    protected $fillable = [
        'numero', 'tercero_id', 'proveedor_num_doc', 'proveedor_nombre', 'almacen_id', 'fecha_emision', 'fecha_entrega', 'total',
        'condiciones', 'observacion', 'estado', 'compra_id', 'motivo_anulacion', 'user_id',
    ];

    protected $appends = ['codigo'];

    protected function casts(): array
    {
        return ['numero' => 'integer', 'fecha_emision' => 'date:Y-m-d', 'fecha_entrega' => 'date:Y-m-d', 'total' => 'decimal:2'];
    }

    /** OC-000123 */
    public function getCodigoAttribute(): string
    {
        return 'OC-'.str_pad((string) $this->numero, 6, '0', STR_PAD_LEFT);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrdenCompraItem::class)->orderBy('id');
    }

    public function almacen(): BelongsTo
    {
        return $this->belongsTo(Almacen::class);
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
