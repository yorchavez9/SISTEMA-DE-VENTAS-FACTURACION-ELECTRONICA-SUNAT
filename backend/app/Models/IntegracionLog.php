<?php

namespace App\Models;

use App\Core\Tenancy\BelongsToEmpresa;
use Illuminate\Database\Eloquent\Model;

class IntegracionLog extends Model
{
    use BelongsToEmpresa;

    public const UPDATED_AT = null;

    protected $fillable = [
        'empresa_id', 'correlation_id', 'metodo', 'endpoint', 'request', 'response', 'http_status',
        'resultado', 'duracion_ms', 'documento_type', 'documento_id',
    ];

    protected function casts(): array
    {
        return ['request' => 'array'];
    }
}
