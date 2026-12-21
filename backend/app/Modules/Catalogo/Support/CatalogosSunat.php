<?php

namespace App\Modules\Catalogo\Support;

/** Valores de los catálogos de SUNAT admitidos en un producto. */
final class CatalogosSunat
{
    /** Cat.03: unidades de uso habitual. */
    public const UNIDADES = [
        'NIU' => 'Unidad', 'ZZ' => 'Servicio', 'KGM' => 'Kilogramo', 'GRM' => 'Gramo', 'TNE' => 'Tonelada',
        'LTR' => 'Litro', 'MLT' => 'Mililitro', 'GLL' => 'Galón', 'MTR' => 'Metro', 'CMT' => 'Centímetro',
        'MTK' => 'Metro cuadrado', 'MTQ' => 'Metro cúbico', 'BX' => 'Caja', 'PK' => 'Paquete', 'BG' => 'Bolsa',
        'BO' => 'Botella', 'PR' => 'Par', 'DZN' => 'Docena', 'CEN' => 'Ciento', 'MIL' => 'Millar', 'SET' => 'Juego',
        'KT' => 'Kit', 'HUR' => 'Hora', 'DAY' => 'Día', 'MON' => 'Mes',
    ];

    /** Cat.07: solo operaciones onerosas; las gratuitas se eligen en la venta, no en el producto. */
    public const AFECTACIONES = [
        '10' => 'Gravado con IGV', '20' => 'Exonerado', '30' => 'Inafecto', '40' => 'Exportación', '17' => 'IVAP (arroz pilado)',
    ];

    /** Cat.08 */
    public const SISTEMAS_ISC = ['01' => 'Al valor', '02' => 'Monto fijo', '03' => 'Precio de venta al público'];

    /**
     * @param  array<int|string, string>  $catalogo
     * @return list<string> códigos como texto (PHP convierte '10' en entero al usarlo de clave)
     */
    public static function codigos(array $catalogo): array
    {
        return array_map('strval', array_keys($catalogo));
    }

    /**
     * @param  array<int|string, string>  $catalogo
     * @return list<array{value: string, label: string}>
     */
    public static function opciones(array $catalogo): array
    {
        return array_map(fn (string $c) => ['value' => $c, 'label' => $catalogo[$c]], self::codigos($catalogo));
    }
}
