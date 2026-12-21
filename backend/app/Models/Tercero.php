<?php

namespace App\Models;

use App\Core\Tenancy\BelongsToEmpresa;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/** Cliente y/o proveedor de la empresa. */
class Tercero extends Model
{
    use BelongsToEmpresa, LogsActivity;

    // SUNAT Catálogo 06
    public const SIN_DOCUMENTO = '0';

    public const DNI = '1';

    public const CARNET_EXTRANJERIA = '4';

    public const RUC = '6';

    public const PASAPORTE = '7';

    public const TIPOS_DOC = [self::SIN_DOCUMENTO, self::DNI, self::CARNET_EXTRANJERIA, self::RUC, self::PASAPORTE];

    protected $table = 'terceros';

    protected $fillable = [
        'tipo_doc', 'num_doc', 'razon_social', 'nombre_comercial', 'direccion', 'ubigeo', 'departamento', 'provincia',
        'distrito', 'email', 'telefono', 'es_cliente', 'es_proveedor', 'es_agente_retencion', 'es_agente_percepcion', 'es_buen_contribuyente',
        'limite_credito', 'dias_credito', 'estado_ruc', 'condicion_ruc', 'activo',
    ];

    protected function casts(): array
    {
        return [
            'es_cliente' => 'boolean', 'es_proveedor' => 'boolean', 'es_agente_retencion' => 'boolean', 'es_buen_contribuyente' => 'boolean',
            'es_agente_percepcion' => 'boolean', 'limite_credito' => 'decimal:2', 'activo' => 'boolean',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('terceros')->logFillable()->logOnlyDirty()->dontSubmitEmptyLogs();
    }
}
