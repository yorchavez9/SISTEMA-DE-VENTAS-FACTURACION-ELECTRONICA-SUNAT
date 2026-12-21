<?php

namespace App\Models;

use App\Core\Tenancy\BelongsToEmpresa;
use App\Modules\Catalogo\Support\AuditaCatalogo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Bien o servicio. Los precios incluyen impuestos. */
class Producto extends Model
{
    use AuditaCatalogo, BelongsToEmpresa;

    protected $table = 'productos';

    protected $fillable = [
        'tipo', 'sku', 'codigo_barras', 'nombre', 'categoria_id', 'marca_id', 'unidad', 'cod_producto_sunat',
        'tip_afe_igv', 'tip_sis_isc', 'porcentaje_isc', 'afecto_icbper', 'detraccion_tasa_id', 'sujeto_percepcion',
        'precio_venta', 'precio_compra', 'stock_minimo', 'activo',
    ];

    protected function casts(): array
    {
        return [
            'porcentaje_isc' => 'decimal:4', 'afecto_icbper' => 'boolean', 'sujeto_percepcion' => 'boolean',
            'precio_venta' => 'decimal:6', 'precio_compra' => 'decimal:6', 'stock_minimo' => 'decimal:6', 'activo' => 'boolean',
        ];
    }

    public function categoria(): BelongsTo
    {
        return $this->belongsTo(Categoria::class);
    }

    public function marca(): BelongsTo
    {
        return $this->belongsTo(Marca::class);
    }

    public function stocks(): HasMany
    {
        return $this->hasMany(Stock::class);
    }

    public function movimientos(): HasMany
    {
        return $this->hasMany(MovimientoInventario::class);
    }

    public function precios(): HasMany
    {
        return $this->hasMany(ProductoPrecio::class)->orderBy('lista_precio_id')->orderBy('cantidad_minima');
    }
}
