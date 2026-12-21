<?php

namespace App\Modules\Ventas\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

/**
 * Totales de una factura o boleta. Sin base de datos ni API.
 *
 * El precio unitario incluye ISC e IGV. El total de la línea es exactamente lo que ve el cliente
 * (precio × cantidad, a 2 decimales); el IGV absorbe el céntimo de redondeo, para no cobrar 9.99 por algo de 10.00.
 * El ICBPER se suma aparte, y las líneas gratuitas solo aportan su valor referencial.
 */
final class CalculadoraComprobante
{
    private const PRECISION = 12;

    /** Cat.07 */
    private const GRUPOS = ['10' => 'gravadas', '17' => 'gravadas', '20' => 'exoneradas', '30' => 'inafectas', '40' => 'exportacion'];

    private const GRATUITAS_GRAVADAS = ['11', '12', '13', '14', '15', '16'];

    private const GRATUITAS_SIN_IGV = ['21', '31', '32', '33', '34', '35', '36', '37'];

    public const TASA_IVAP = '4';

    /**
     * Descuento: monto sin impuestos que reduce la base (Cat.53 código 00).
     *
     * @param  list<array<string, mixed>>  $lineas  cantidad, precio_unitario|valor_referencial, tip_afe_igv y, si aplican, descuento, tip_sis_isc, porcentaje_isc, factor_icbper
     * @param  string|int|float  $tasaIgv  porcentaje vigente de la empresa, p. ej. 18
     * @return array{lineas: list<array<string, string>>, totales: array<string, string>}
     */
    public function calcular(array $lineas, string|int|float $tasaIgv): array
    {
        $totales = array_fill_keys(
            ['gravadas', 'exoneradas', 'inafectas', 'exportacion', 'gratuitas', 'igv_gratuitas', 'descuentos', 'isc', 'igv', 'icbper', 'total'],
            BigDecimal::zero()->toScale(2),
        );
        $resultado = [];
        foreach ($lineas as $linea) {
            [$calculada, $grupo] = $this->linea($linea, $tasaIgv);
            $resultado[] = array_map('strval', $calculada);

            if ($grupo === 'gratuitas') {
                $totales['gratuitas'] = $totales['gratuitas']->plus($calculada['valor_venta']);
                $totales['igv_gratuitas'] = $totales['igv_gratuitas']->plus($calculada['igv']);
            } else {
                $totales[$grupo] = $totales[$grupo]->plus($calculada['valor_venta']);
                $totales['igv'] = $totales['igv']->plus($calculada['igv']);
            }
            foreach (['descuento' => 'descuentos', 'isc' => 'isc', 'icbper' => 'icbper', 'total' => 'total'] as $de => $a) {
                $totales[$a] = $totales[$a]->plus($calculada[$de]);
            }
        }

        return ['lineas' => $resultado, 'totales' => array_map('strval', $totales)];
    }

    /**
     * @param  array<string, mixed>  $l
     * @return array{0: array<string, BigDecimal>, 1: string}
     */
    private function linea(array $l, string|int|float $tasaIgv): array
    {
        $cantidad = $this->numero($l['cantidad']);
        if (! $cantidad->isPositive()) {
            throw new InvalidArgumentException('La cantidad debe ser mayor que cero.');
        }
        $icbper = $this->redondear($cantidad->multipliedBy($this->numero($l['factor_icbper'] ?? 0)));
        $cero = BigDecimal::zero()->toScale(2);
        $afectacion = $l['tip_afe_igv'];

        $gravadaGratis = in_array($afectacion, self::GRATUITAS_GRAVADAS, true);
        if ($gravadaGratis || in_array($afectacion, self::GRATUITAS_SIN_IGV, true)) {
            $valor = $cantidad->multipliedBy($this->numero($l['valor_referencial'] ?? 0));
            if (! $valor->isPositive()) {
                throw new InvalidArgumentException('Una línea gratuita necesita su valor referencial.');
            }

            return [[
                'valor_venta' => $this->redondear($valor),
                'descuento' => $cero,
                'isc' => $cero,
                'igv' => $gravadaGratis ? $this->redondear($valor->multipliedBy($this->porcentaje($tasaIgv))) : $cero,
                'icbper' => $icbper,
                'total' => $icbper, // la bolsa gratuita igual paga ICBPER
            ], 'gratuitas'];
        }

        $grupo = self::GRUPOS[$afectacion] ?? throw new InvalidArgumentException("Afectación de IGV no admitida: {$afectacion}.");
        $igv = match ($afectacion) {
            '10' => $this->porcentaje($tasaIgv),
            '17' => $this->porcentaje(self::TASA_IVAP),
            default => BigDecimal::zero(),
        };
        $isc = $this->tasaIsc($l);
        $factor = $isc->plus(1)->multipliedBy($igv->plus(1));

        $bruto = $cantidad->multipliedBy($this->numero($l['precio_unitario'] ?? 0));
        $descuento = $this->redondear($this->numero($l['descuento'] ?? 0));
        $base = $bruto->dividedBy($factor, self::PRECISION, RoundingMode::HalfUp)->minus($descuento);
        if ($descuento->isNegative() || $base->isNegative()) {
            throw new InvalidArgumentException('El descuento no puede superar el valor de la línea.');
        }

        $total = $this->redondear($descuento->isZero() ? $bruto : $base->multipliedBy($factor));
        $valorVenta = $igv->isZero() && $isc->isZero() ? $total : $this->redondear($base);
        $montoIsc = $this->redondear($base->multipliedBy($isc));

        return [[
            'valor_venta' => $valorVenta,
            'descuento' => $descuento,
            'isc' => $montoIsc,
            'igv' => $igv->isZero() ? $cero : $total->minus($valorVenta)->minus($montoIsc),
            'icbper' => $icbper,
            'total' => $total->plus($icbper),
        ], $grupo];
    }

    /** @param array<string, mixed> $l */
    private function tasaIsc(array $l): BigDecimal
    {
        if (empty($l['tip_sis_isc'])) {
            return BigDecimal::zero();
        }
        // Los sistemas 02 (monto fijo) y 03 (precio al público) usan otra base; la colección solo documenta el 01.
        if ($l['tip_sis_isc'] !== '01' || $l['tip_afe_igv'] !== '10') {
            throw new InvalidArgumentException('Solo se admite el ISC al valor (sistema 01) en productos gravados.');
        }

        return $this->porcentaje($l['porcentaje_isc'] ?? 0);
    }

    private function porcentaje(string|int|float $n): BigDecimal
    {
        return $this->numero($n)->dividedBy(100, self::PRECISION, RoundingMode::HalfUp);
    }

    private function numero(string|int|float $n): BigDecimal
    {
        return BigDecimal::of((string) $n);
    }

    private function redondear(BigDecimal $n): BigDecimal
    {
        return $n->toScale(2, RoundingMode::HalfUp);
    }
}
