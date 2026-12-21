<?php

namespace Tests\Unit;

use App\Modules\Ventas\Support\CalculadoraComprobante;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CalculadoraComprobanteTest extends TestCase
{
    private static function l(string|int|float $cantidad, string|int|float $precio, string $afectacion = '10', array $extra = []): array
    {
        return ['cantidad' => $cantidad, 'precio_unitario' => $precio, 'tip_afe_igv' => $afectacion, ...$extra];
    }

    /** Entradas de la colección de Postman; los resultados se calcularon a mano, porque la colección no los trae. */
    public static function escenarios(): array
    {
        $gratis = fn ($cantidad, $valor, $afe, $extra = []) => ['cantidad' => $cantidad, 'valor_referencial' => $valor, 'tip_afe_igv' => $afe, ...$extra];

        return [
            'básica' => [[self::l(1, 2360)], ['gravadas' => '2000.00', 'igv' => '360.00', 'total' => '2360.00']],
            'exonerada' => [[self::l(1, 200, '20')], ['exoneradas' => '200.00', 'igv' => '0.00', 'total' => '200.00']],
            'exportación' => [[self::l(12, 50, '40')], ['exportacion' => '600.00', 'igv' => '0.00', 'total' => '600.00']],
            'inafecta' => [[self::l(2, 50, '30')], ['inafectas' => '100.00', 'total' => '100.00']],
            'IVAP' => [[self::l(1, 104, '17')], ['gravadas' => '100.00', 'igv' => '4.00', 'total' => '104.00']],
            'gratuita' => [[$gratis(2, 100, '11')], ['gratuitas' => '200.00', 'igv_gratuitas' => '36.00', 'igv' => '0.00', 'total' => '0.00']],
            'ISC' => [[self::l(2, 138.06, '10', ['tip_sis_isc' => '01', 'porcentaje_isc' => 17])],
                ['gravadas' => '200.00', 'isc' => '34.00', 'igv' => '42.12', 'total' => '276.12']],
            'ICBPER' => [[self::l(2, 118), self::l(4, 0.059, '10', ['factor_icbper' => 0.20])],
                ['gravadas' => '200.20', 'igv' => '36.04', 'icbper' => '0.80', 'total' => '237.04']],
            'ICBPER gratuito' => [[self::l(2, 118), $gratis(2, 0.05, '13', ['factor_icbper' => 0.20])],
                ['gravadas' => '200.00', 'gratuitas' => '0.10', 'icbper' => '0.40', 'total' => '236.40']],
            'descuento por línea' => [[self::l(10, 2.36, '10', ['descuento' => 4]), self::l(1, 59)],
                ['gravadas' => '66.00', 'descuentos' => '4.00', 'igv' => '11.88', 'total' => '77.88']],
            'mixta' => [[self::l(2, 118), self::l(2, 50, '20'), self::l(2, 100, '30'), $gratis(1, 100, '13'), $gratis(2, 100, '32')],
                ['gravadas' => '200.00', 'exoneradas' => '100.00', 'inafectas' => '200.00', 'gratuitas' => '300.00', 'igv' => '36.00', 'igv_gratuitas' => '18.00', 'total' => '536.00']],
        ];
    }

    #[DataProvider('escenarios')]
    public function test_escenarios(array $lineas, array $esperado): void
    {
        $totales = (new CalculadoraComprobante)->calcular($lineas, 18)['totales'];
        foreach ($esperado as $campo => $valor) {
            $this->assertSame($valor, $totales[$campo], $campo);
        }
    }

    public function test_el_total_siempre_es_el_precio_que_ve_el_cliente(): void
    {
        $calc = new CalculadoraComprobante;
        $this->assertSame(['8.47', '1.53', '10.00'], array_values(array_intersect_key(
            $calc->calcular([self::l(1, 10)], 18)['totales'], ['gravadas' => 1, 'igv' => 1, 'total' => 1])));

        foreach ([18, 10.5] as $tasa) {
            for ($c = 1; $c <= 3000; $c++) {
                $precio = number_format($c / 100, 2, '.', '');
                $t = $calc->calcular([self::l(1, $precio)], $tasa)['totales'];
                $this->assertSame($precio, $t['total']);
                $this->assertSame($c, (int) round(($t['gravadas'] + $t['igv']) * 100));
                // El céntimo absorbido nunca aleja el IGV más de 0.01 del exacto.
                $this->assertLessThanOrEqual(0.0101, abs($t['igv'] - $c / 100 * $tasa / (100 + $tasa)));
            }
        }
    }

    public function test_cantidades_con_decimales_y_suma_de_lineas(): void
    {
        $r = (new CalculadoraComprobante)->calcular([self::l('0.755', '3.20', '20'), self::l(3, '39.90')], 18);
        $this->assertSame(['2.42', '119.70'], array_column($r['lineas'], 'total'));
        $this->assertSame('122.12', $r['totales']['total']);
    }

    public static function invalidas(): array
    {
        return [
            'cantidad cero' => [self::l(0, 10)],
            'afectación desconocida' => [self::l(1, 10, '99')],
            'descuento mayor que el valor' => [self::l(1, 11.80, '10', ['descuento' => 10.01])],
            'descuento negativo' => [self::l(1, 11.80, '10', ['descuento' => -1])],
            'gratuita sin valor' => [['cantidad' => 1, 'tip_afe_igv' => '11']],
            'ISC sin soporte' => [self::l(1, 10, '10', ['tip_sis_isc' => '02', 'porcentaje_isc' => 1])],
        ];
    }

    #[DataProvider('invalidas')]
    public function test_rechaza_datos_invalidos(array $linea): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new CalculadoraComprobante)->calcular([$linea], 18);
    }
}
