<?php

namespace App\Models;

use App\Core\Tenancy\BelongsToEmpresa;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Documento interno: no reserva stock ni se envía a SUNAT. */
class Cotizacion extends Model
{
    use BelongsToEmpresa;

    /** Estados de la API (PUT /cotizaciones/{id}/estado). */
    public const ESTADOS = ['borrador', 'enviada', 'aceptada', 'rechazada', 'vencida'];

    /** Los estados más «facturada», que es propio del sistema: ya tiene su comprobante. */
    public const SITUACIONES = [...self::ESTADOS, 'facturada'];

    protected $table = 'cotizaciones';

    protected $fillable = [
        'numero', 'fecha', 'valida_hasta', 'tercero_id', 'cliente_tipo_doc', 'cliente_num_doc', 'cliente_nombre', 'cliente_direccion',
        'gravadas', 'exoneradas', 'inafectas', 'descuentos', 'isc', 'igv', 'icbper', 'total', 'tasa_igv', 'condiciones', 'estado', 'api_id', 'api_error', 'user_id',
    ];

    protected function casts(): array
    {
        return [
            ...array_fill_keys(['gravadas', 'exoneradas', 'inafectas', 'descuentos', 'isc', 'igv', 'icbper', 'total'], 'decimal:2'),
            'tasa_igv' => 'decimal:4', 'fecha' => 'date:Y-m-d', 'valida_hasta' => 'date:Y-m-d',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(CotizacionItem::class)->orderBy('id');
    }

    /** La venta vigente que salió de ella. Si esa venta se anula, se puede facturar otra vez. */
    public function comprobante(): HasOne
    {
        return $this->hasOne(Comprobante::class)->where('estado', 'emitido');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function situacion(): string
    {
        return match (true) {
            $this->comprobante !== null => 'facturada',
            $this->estado === 'rechazada' => 'rechazada',
            $this->valida_hasta->lt(today()) => 'vencida',
            default => $this->estado,
        };
    }

    public function scopeEnSituacion(Builder $q, string $situacion): void
    {
        $situacion === 'facturada' ? $q->whereHas('comprobante') : $q->whereDoesntHave('comprobante');
        match ($situacion) {
            'facturada' => null,
            'rechazada' => $q->where('estado', 'rechazada'),
            'vencida' => $q->where('estado', '!=', 'rechazada')->where(fn ($q) => $q->where('estado', 'vencida')->orWhereDate('valida_hasta', '<', today())),
            default => $q->where('estado', $situacion)->whereDate('valida_hasta', '>=', today()),
        };
    }

    /** null si se puede facturar. */
    public function impedimento(): ?string
    {
        return match ($this->situacion()) {
            'facturada' => "La cotización {$this->numero} ya se facturó con {$this->comprobante->numero}.",
            'rechazada' => "La cotización {$this->numero} está rechazada.",
            'vencida' => "La cotización {$this->numero} venció: actualice su vigencia (o su estado) para facturarla.",
            default => null,
        };
    }
}
