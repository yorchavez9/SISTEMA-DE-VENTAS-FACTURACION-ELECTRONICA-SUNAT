<?php

namespace App\Models;

use App\Core\Tenancy\BelongsToEmpresa;
use Illuminate\Database\Eloquent\Model;

/**
 * Conexión de la empresa con la API de facturación (ingresada por el cliente).
 */
class EmpresaIntegracion extends Model
{
    use BelongsToEmpresa;

    public const ESTADO_SIN_CONFIGURAR = 'sin_configurar';

    public const ESTADO_VERIFICADA = 'verificada';

    public const ESTADO_ERROR = 'error';

    protected $table = 'empresa_integraciones';

    protected $fillable = [
        'api_base_url', 'api_key', 'api_secret', 'estado', 'verificada_at', 'ultimo_error',
        'sol_configurado', 'certificado_configurado', 'cert_vence_at', 'gre_configurado',
        'sire_habilitado', 'plan_api', 'uso_api', 'uso_api_at', 'tasa_igv_vigente', 'consulta_token',
    ];

    protected $hidden = ['api_key', 'api_secret', 'consulta_token'];

    protected function casts(): array
    {
        return [
            'api_key' => 'encrypted',
            'api_secret' => 'encrypted',
            'consulta_token' => 'encrypted',
            'verificada_at' => 'datetime',
            'cert_vence_at' => 'date',
            'uso_api_at' => 'datetime',
            'uso_api' => 'array',
            'sol_configurado' => 'boolean',
            'certificado_configurado' => 'boolean',
            'gre_configurado' => 'boolean',
            'sire_habilitado' => 'boolean',
        ];
    }

    public function tieneCredenciales(): bool
    {
        return filled($this->api_base_url) && filled($this->api_key) && filled($this->api_secret);
    }

    public function estaVerificada(): bool
    {
        return $this->estado === self::ESTADO_VERIFICADA && $this->tieneCredenciales();
    }
}
