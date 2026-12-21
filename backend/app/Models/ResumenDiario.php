<?php

namespace App\Models;

use App\Core\Tenancy\BelongsToEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Envío conjunto a SUNAT de las boletas de un día. */
class ResumenDiario extends Model
{
    use BelongsToEmpresa;

    public const POR_ENVIAR = 'por_enviar';

    /** Se pidió, pero no llegó la respuesta: no se repite enseguida porque podría estar en proceso. */
    public const SIN_RESPUESTA = 'sin_respuesta';

    public const ERROR = 'error';

    public const ENVIADO = 'enviado';

    public const ACEPTADO = 'aceptado';

    public const RECHAZADO = 'rechazado';

    protected $table = 'resumenes_diarios';

    protected $fillable = [
        'fecha_resumen', 'cantidad', 'total', 'estado', 'api_id', 'identificador', 'sunat_codigo', 'sunat_mensaje', 'envio_error', 'user_id',
    ];

    protected function casts(): array
    {
        return ['fecha_resumen' => 'date:Y-m-d', 'total' => 'decimal:2'];
    }

    public function boletas(): HasMany
    {
        return $this->hasMany(Comprobante::class, 'resumen_id')->orderBy('id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
