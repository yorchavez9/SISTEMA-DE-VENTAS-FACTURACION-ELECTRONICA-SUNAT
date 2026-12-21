<?php

namespace App\Models;

use App\Core\Tenancy\BelongsToEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/** No se edita ni se elimina: un error se corrige con otra operación. */
class OperacionInventario extends Model
{
    use BelongsToEmpresa;

    public const UPDATED_AT = null;

    public const INICIAL = 'inicial';

    public const ENTRADA = 'entrada';

    public const SALIDA = 'salida';

    public const CONTEO = 'conteo';

    public const TRANSFERENCIA = 'transferencia';

    /** tipo => permiso para registrarlo */
    public const PERMISOS = [
        self::INICIAL => 'inventario.ajustar',
        self::ENTRADA => 'inventario.ajustar',
        self::SALIDA => 'inventario.ajustar',
        self::CONTEO => 'inventario.inventario_fisico',
        self::TRANSFERENCIA => 'inventario.transferir',
    ];

    protected $table = 'operaciones_inventario';

    protected $fillable = ['numero', 'tipo', 'almacen_id', 'almacen_destino_id', 'observacion', 'user_id'];

    public function almacen(): BelongsTo
    {
        return $this->belongsTo(Almacen::class);
    }

    public function destino(): BelongsTo
    {
        return $this->belongsTo(Almacen::class, 'almacen_destino_id');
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
