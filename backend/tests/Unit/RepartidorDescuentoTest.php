<?php

namespace Tests\Unit;

use App\Modules\Ventas\Support\CalculadoraComprobante;
use App\Modules\Ventas\Support\RepartidorDescuento;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class RepartidorDescuentoTest extends TestCase
{
    private function total(array $lineas, string $tipo, string $valor): string
    {
        $calc = new CalculadoraComprobante;
        $descuentos = (new RepartidorDescuento($calc))->repartir($lineas, 18, $tipo, $valor);

        return $calc->calcular(array_map(fn ($l, $d) => [...$l, 'descuento' => $d], $lineas, $descuentos), 18)['totales']['total'];
    }

    public function test_reparte_entre_productos_con_distinta_afectacion_y_respeta_lo_que_ya_tenian(): void
    {
        $lineas = [
            ['cantidad' => 1, 'precio_unitario' => 118, 'tip_afe_igv' => '10'],
            ['cantidad' => 2, 'precio_unitario' => 50, 'tip_afe_igv' => '20'],
        ];
        $this->assertSame(['10.00', '10.00'], (new RepartidorDescuento(new CalculadoraComprobante))->repartir($lineas, 18, 'porcentaje', '10'));
        $this->assertSame('196.20', $this->total($lineas, 'porcentaje', '10'));

        $lineas[0]['descuento'] = 50; // la línea queda en 59
        $this->assertSame('143.10', $this->total($lineas, 'porcentaje', '10'));
    }

    public function test_no_descuenta_el_icbper(): void
    {
        $bolsa = ['cantidad' => 10, 'precio_unitario' => 1, 'tip_afe_igv' => '20', 'factor_icbper' => '0.50'];
        $this->assertSame('10.00', $this->total([$bolsa], 'porcentaje', '50'));
    }

    public function test_el_total_queda_a_lo_mas_a_un_centimo_de_lo_pedido(): void
    {
        mt_srand(7);
        $calc = new CalculadoraComprobante;
        for ($n = 0; $n < 400; $n++) {
            $lineas = array_map(fn () => [
                'cantidad' => mt_rand(1, 9), 'precio_unitario' => mt_rand(50, 30000) / 100, 'tip_afe_igv' => mt_rand(0, 3) ? '10' : '20',
            ], range(1, mt_rand(1, 12)));
            $antes = (float) $calc->calcular($lineas, 18)['totales']['total'];
            $rebaja = round($antes * mt_rand(1, 60) / 100, 2);
            if ($rebaja <= 0) {
                continue;
            }
            $this->assertEqualsWithDelta($antes - $rebaja, (float) $this->total($lineas, 'monto', (string) $rebaja), 0.0101, json_encode($lineas)." -{$rebaja}");
        }
    }

    public function test_no_puede_llevarse_toda_la_venta(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->total([['cantidad' => 1, 'precio_unitario' => 10, 'tip_afe_igv' => '10']], 'monto', '10');
    }
}
