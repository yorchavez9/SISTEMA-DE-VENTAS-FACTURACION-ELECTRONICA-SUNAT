<?php

namespace App\Modules\Ventas\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

/**
 * Reparte un descuento sobre el total de la venta entre sus líneas, en proporción a lo que cuesta cada una.
 *
 * Se envía como descuento por línea (Cat.53 código 00), que está comprobado en SUNAT beta y admite ventas con productos
 * gravados y exonerados a la vez. El descuento de cada línea no lleva impuestos y tiene 2 decimales, así que el total
 * puede quedar a un céntimo de lo pedido.
 */
final class RepartidorDescuento
{
    public function __construct(private readonly CalculadoraComprobante $calculadora) {}

    /**
     * @param  list<array<string, mixed>>  $lineas  como las recibe CalculadoraComprobante
     * @param  'porcentaje'|'monto'  $tipo
     * @param  string  $valor  porcentaje, o soles con impuestos (lo que deja de pagar el cliente)
     * @return list<string> descuento final de cada línea, incluido el que ya tenía
     */
    public function repartir(array $lineas, string|int|float $tasaIgv, string $tipo, string $valor): array
    {
        $actuales = array_map(fn (array $l) => $this->calculadora->calcular([$l], $tasaIgv)['lineas'][0], $lineas);
        // El ICBPER no se descuenta.
        $totales = array_map(fn (array $a) => BigDecimal::of($a['total'])->minus($a['icbper']), $actuales);
        $suma = array_reduce($totales, fn (BigDecimal $s, BigDecimal $t) => $s->plus($t), BigDecimal::zero());
        $rebaja = $tipo === 'porcentaje'
            ? $suma->multipliedBy($valor)->dividedBy(100, 2, RoundingMode::HalfUp)
            : BigDecimal::of($valor);
        if ($rebaja->isNegative() || $rebaja->isGreaterThanOrEqualTo($suma)) {
            throw new InvalidArgumentException('El descuento debe ser menor que el total de la venta.');
        }

        $acumulado = $rebajado = BigDecimal::zero();
        $descuentos = [];
        foreach ($lineas as $i => $linea) {
            $previo = BigDecimal::of((string) ($linea['descuento'] ?? 0));
            $descuentos[$i] = (string) $previo->toScale(2, RoundingMode::HalfUp);
            if ($totales[$i]->isZero()) {
                continue;
            }
            // Se apunta a lo acumulado: así el redondeo de una línea lo compensa la siguiente.
            $acumulado = $acumulado->plus($totales[$i]);
            $falta = $rebaja->multipliedBy($acumulado)->dividedBy($suma, 2, RoundingMode::HalfUp)->minus($rebajado);
            if (! $falta->isPositive()) {
                continue;
            }
            $cerca = $falta->multipliedBy($actuales[$i]['valor_venta'])->dividedBy($totales[$i], 2, RoundingMode::HalfUp);
            $mejor = null;
            foreach (['0', '-0.01', '0.01'] as $ajuste) {
                $extra = $cerca->plus($ajuste);
                if ($extra->isNegative()) {
                    continue;
                }
                $descuento = (string) $previo->plus($extra)->toScale(2, RoundingMode::HalfUp);
                try {
                    $nueva = $this->calculadora->calcular([[...$linea, 'descuento' => $descuento]], $tasaIgv)['lineas'][0];
                } catch (InvalidArgumentException) {
                    continue; // superaría el valor de la línea
                }
                $logrado = $totales[$i]->minus(BigDecimal::of($nueva['total'])->minus($nueva['icbper']));
                $error = $logrado->minus($falta)->abs();
                if ($mejor === null || $error->isLessThan($mejor['error'])) {
                    $mejor = ['error' => $error, 'logrado' => $logrado, 'descuento' => $descuento];
                }
            }
            if ($mejor !== null) {
                $descuentos[$i] = $mejor['descuento'];
                $rebajado = $rebajado->plus($mejor['logrado']);
            }
        }

        return $descuentos;
    }
}
