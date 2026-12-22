<?php

namespace App\Models;

use App\Core\Tenancy\BelongsToEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Guía de remisión remitente (tipo 09). La API asigna su número y la envía a SUNAT (GRE). */
class Guia extends Model
{
    use BelongsToEmpresa;

    public const VENTA = '01';

    public const ENTRE_ESTABLECIMIENTOS = '04';

    public const MOTIVOS = [self::VENTA => 'Venta', self::ENTRE_ESTABLECIMIENTOS => 'Traslado entre establecimientos propios'];

    public const PUBLICO = '01';

    public const PRIVADO = '02';

    public const POR_ENVIAR = 'por_enviar';

    public const ENVIADO = 'enviado';

    public const ACEPTADO = 'aceptado';

    public const RECHAZADO = 'rechazado';

    /** Necesita que el usuario revise: la API rechazó los datos o no se sabe si llegó. */
    public const ERROR = 'error';

    /** Descartada aquí: nunca llegó a la API o SUNAT la rechazó. */
    public const DESCARTADO = 'descartado';

    public const EN_CURSO = [self::POR_ENVIAR, self::ENVIADO];

    public const ESTADOS = [self::POR_ENVIAR, self::ENVIADO, self::ACEPTADO, self::RECHAZADO, self::ERROR, self::DESCARTADO];

    protected $fillable = [
        'serie_id', 'serie', 'correlativo', 'fecha_emision', 'fecha_traslado', 'cod_traslado', 'mod_traslado', 'vehiculo_m1l',
        'comprobante_id', 'en_factura', 'operacion_id', 'tercero_id', 'destinatario_tipo_doc', 'destinatario_num_doc', 'destinatario_nombre',
        'almacen_id', 'llegada_almacen_id', 'partida_ubigeo', 'partida_direccion', 'partida_cod_local',
        'llegada_ubigeo', 'llegada_direccion', 'llegada_cod_local', 'peso_total', 'und_peso_total', 'num_bultos',
        'transportista', 'fecha_entrega_transportista', 'vehiculo', 'conductores',
        'sunat_estado', 'sunat_codigo', 'sunat_mensaje', 'api_id', 'enviado_at', 'envio_error', 'user_id',
    ];

    protected $appends = ['numero'];

    protected function casts(): array
    {
        return [
            'fecha_emision' => 'date', 'fecha_traslado' => 'date', 'fecha_entrega_transportista' => 'date', 'vehiculo_m1l' => 'boolean', 'en_factura' => 'boolean',
            'peso_total' => 'decimal:3', 'num_bultos' => 'integer', 'transportista' => 'array', 'vehiculo' => 'array', 'conductores' => 'array',
            'correlativo' => 'integer', 'api_id' => 'integer', 'enviado_at' => 'datetime',
        ];
    }

    /** No llegó a la API (nunca se intentó o la API rechazó los datos) o SUNAT la rechazó. */
    public function corregible(): bool
    {
        return ($this->api_id === null && $this->enviado_at === null && in_array($this->sunat_estado, [self::ERROR, self::POR_ENVIAR], true))
            || $this->sunat_estado === self::RECHAZADO;
    }

    public function getNumeroAttribute(): string
    {
        return $this->serie.'-'.($this->correlativo ?? '…');
    }

    public function items(): HasMany
    {
        return $this->hasMany(GuiaItem::class)->orderBy('id');
    }

    public function comprobante(): BelongsTo
    {
        return $this->belongsTo(Comprobante::class);
    }

    public function operacion(): BelongsTo
    {
        return $this->belongsTo(OperacionInventario::class, 'operacion_id');
    }

    public function almacen(): BelongsTo
    {
        return $this->belongsTo(Almacen::class);
    }

    public function llegadaAlmacen(): BelongsTo
    {
        return $this->belongsTo(Almacen::class, 'llegada_almacen_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
