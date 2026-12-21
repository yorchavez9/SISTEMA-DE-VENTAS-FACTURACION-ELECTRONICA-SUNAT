<?php

namespace App\Modules\Inventario\Services;

use App\Core\Tenancy\EmpresaContext;
use App\Models\MovimientoInventario;
use App\Models\Stock;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Única puerta para cambiar stock (ajustes, y más adelante ventas y compras).
 * Uso, dentro de una transacción: bloquear() todas las filas, validar y luego mover().
 */
final class Kardex
{
    private const DECIMALES = 6;

    public function __construct(private readonly EmpresaContext $context) {}

    /**
     * Bloquea los saldos hasta el fin de la transacción, siempre en el mismo orden para evitar bloqueos mutuos.
     *
     * @param  list<array{0: int, 1: int}>  $pares  [almacen_id, producto_id], ya validados como propios de la empresa
     * @return array<string, Stock> por "almacen-producto"
     */
    public function bloquear(array $pares): array
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('El stock solo se modifica dentro de una transacción.');
        }
        usort($pares, fn ($a, $b) => [$a[1], $a[0]] <=> [$b[1], $b[0]]);

        $stocks = [];
        foreach ($pares as [$almacen, $producto]) {
            $clave = ['almacen_id' => $almacen, 'producto_id' => $producto];
            if (! Stock::query()->where($clave)->exists()) {
                DB::table('stocks')->insertOrIgnore([
                    ...$clave, 'empresa_id' => $this->context->require()->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $stocks["{$almacen}-{$producto}"] = Stock::query()->where($clave)->lockForUpdate()->sole();
        }

        return $stocks;
    }

    /**
     * @param  BigDecimal  $delta  positivo = entrada, negativo = salida
     * @param  BigDecimal|null  $costo  null = se valoriza al costo promedio actual. En una salida, revierte una entrada hecha a ese costo
     */
    public function mover(Stock $stock, BigDecimal $delta, string $motivo, Model $documento, ?int $userId, ?BigDecimal $costo = null): MovimientoInventario
    {
        if ($delta->isZero()) {
            throw new \LogicException('Un movimiento no puede ser de cantidad cero.');
        }
        $anterior = BigDecimal::of($stock->cantidad);
        $saldo = $anterior->plus($delta);
        if ($saldo->isNegative()) {
            throw ValidationException::withMessages(['stock' => 'Stock insuficiente: hay '.self::legible($anterior).'.']);
        }

        $promedio = $stock->costo_promedio === null ? null : BigDecimal::of($stock->costo_promedio);
        $entrada = $delta->isPositive();
        $unitario = $entrada ? ($costo ?? $promedio) : $promedio;
        if ($entrada && $costo !== null) {
            // Con saldo cero, o con saldo sin costo conocido, el costo de esta entrada pasa a ser el promedio.
            $promedio = $promedio === null || $anterior->isZero()
                ? $costo
                : $anterior->multipliedBy($promedio)->plus($delta->multipliedBy($costo))->dividedBy($saldo, self::DECIMALES, RoundingMode::HalfUp);
        }

        if (! $entrada && $costo !== null && $promedio !== null) {
            // Se quita justo el valor que entró; si ya se vendió a otro promedio y no alcanza, sale al promedio.
            $valor = $anterior->multipliedBy($promedio)->minus($delta->abs()->multipliedBy($costo));
            if (! $valor->isNegative()) {
                $unitario = $costo;
                $promedio = $saldo->isZero() ? $promedio : $valor->dividedBy($saldo, self::DECIMALES, RoundingMode::HalfUp);
            }
        }

        $stock->update(['cantidad' => (string) $saldo, 'costo_promedio' => $promedio === null ? null : (string) $promedio]);

        return MovimientoInventario::create([
            'almacen_id' => $stock->almacen_id,
            'producto_id' => $stock->producto_id,
            'tipo' => $entrada ? 'entrada' : 'salida',
            'motivo' => $motivo,
            'cantidad' => (string) $delta->abs(),
            'costo_unitario' => $unitario === null ? null : (string) $unitario,
            'costo_total' => $unitario === null ? null : (string) $delta->abs()->multipliedBy($unitario)->toScale(self::DECIMALES, RoundingMode::HalfUp),
            'saldo_cantidad' => (string) $saldo,
            'saldo_costo_promedio' => $promedio === null ? null : (string) $promedio,
            'documento_type' => $documento->getMorphClass(),
            'documento_id' => $documento->getKey(),
            'user_id' => $userId,
        ]);
    }

    /** "10.500000" => "10.5" */
    public static function legible(BigDecimal|string $n): string
    {
        $s = (string) $n;

        return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
    }
}
