<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Detracción, percepción y retención: tablas generales de SUNAT para toda la plataforma. */
class TasaTributaria extends Model
{
    public const TIPOS = ['detraccion', 'percepcion', 'retencion'];

    protected $table = 'tasas_tributarias';

    protected $fillable = ['tipo', 'codigo', 'descripcion', 'porcentaje', 'umbral', 'activo'];

    protected function casts(): array
    {
        return ['porcentaje' => 'decimal:4', 'umbral' => 'decimal:2', 'activo' => 'boolean'];
    }
}
