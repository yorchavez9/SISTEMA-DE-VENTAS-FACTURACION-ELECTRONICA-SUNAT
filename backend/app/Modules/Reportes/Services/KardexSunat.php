<?php

namespace App\Modules\Reportes\Services;

use App\Models\Compra;
use App\Models\Comprobante;
use App\Models\LiquidacionCompra;
use App\Models\MovimientoInventario;
use App\Models\OperacionInventario;
use App\Models\Producto;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Collection;

/**
 * Registro de inventario permanente valorizado (Formato 13.1 SUNAT) de un almacén en un mes, desde el kardex.
 * Método de valuación: promedio ponderado, el mismo del kardex. Cada producto empieza con su saldo anterior.
 */
final class KardexSunat
{
    /**
     * Tipo de operación (Tabla 12). Solo códigos seguros; el resto va como 99 «Otros» con su descripción.
     * Pendiente de revisión por un contador.
     */
    private const OPERACIONES = [
        'venta' => ['01', 'Venta'],
        'compra' => ['02', 'Compra'],
        'nota_credito' => ['05', 'Devolución recibida'],
        OperacionInventario::TRANSFERENCIA => ['11', 'Transferencia entre almacenes'],
        OperacionInventario::INICIAL => ['16', 'Saldo inicial'],
        'correccion_venta' => ['99', 'Corrección de venta'],
        'anulacion_venta' => ['99', 'Anulación de venta'],
        'anulacion_compra' => ['99', 'Anulación de compra'],
        OperacionInventario::CONTEO => ['99', 'Ajuste por conteo físico'],
        OperacionInventario::ENTRADA => ['99', 'Otras entradas'],
        OperacionInventario::SALIDA => ['99', 'Otras salidas'],
    ];

    /** Tabla 10: los comprobantes que no son 01, 03, 07 ni 08 (notas de venta, operaciones internas) van con 00. */
    private const COMPROBANTES = ['01', '03', '07', '08'];

    /**
     * Filas del mes por producto: primero el saldo anterior, luego cada movimiento con su saldo.
     *
     * @return list<array<string, string|null>>
     */
    public function filas(string $periodo, int $almacenId, ?int $productoId, int $limite): array
    {
        $desde = CarbonImmutable::createFromFormat('Y-m-d', "{$periodo}-01")->startOfDay();
        $hasta = $desde->endOfMonth();

        $movimientos = MovimientoInventario::query()->where('almacen_id', $almacenId)
            ->when($productoId, fn ($q) => $q->where('producto_id', $productoId))
            ->whereBetween('created_at', [$desde, $hasta])
            ->with(['documento' => fn (MorphTo $m) => $m->constrain([
                Comprobante::class => fn ($q) => $q->select(['id', 'tipo_comprobante', 'serie', 'correlativo']),
                Compra::class => fn ($q) => $q->select(['id', 'tipo_comprobante', 'serie', 'correlativo']),
                LiquidacionCompra::class => fn ($q) => $q->select(['id', 'serie', 'correlativo']),
                OperacionInventario::class => fn ($q) => $q->select(['id', 'numero']),
            ])])
            ->orderBy('producto_id')->orderBy('id')->limit($limite + 1)->get()->groupBy('producto_id');
        $anteriores = $this->saldosAnteriores($almacenId, $productoId, $desde);

        $ids = $movimientos->keys()->merge($anteriores->keys())->unique();
        $productos = Producto::query()->whereIn('id', $ids)->orderBy('sku')->orderBy('nombre')->get(['id', 'sku', 'nombre', 'unidad']);

        $filas = [];
        foreach ($productos as $p) {
            $base = ['codigo' => $p->sku ?: (string) $p->id, 'descripcion' => $p->nombre, 'unidad' => $p->unidad];
            if ($a = $anteriores->get($p->id)) {
                $filas[] = [...$base, 'fecha' => $desde->toDateString(), 'tipo_operacion' => '', 'operacion' => 'Saldo anterior',
                    ...$this->saldo($a->saldo_cantidad, $a->saldo_costo_promedio)];
            }
            foreach ($movimientos->get($p->id, collect()) as $m) {
                $filas[] = [...$base, ...$this->movimiento($m)];
                if (count($filas) > $limite) {
                    return $filas;
                }
            }
        }

        return $filas;
    }

    /** @return Collection<int, MovimientoInventario> último movimiento antes del mes, si quedó saldo */
    private function saldosAnteriores(int $almacenId, ?int $productoId, CarbonImmutable $desde): Collection
    {
        $ultimos = MovimientoInventario::query()->where('almacen_id', $almacenId)->where('created_at', '<', $desde)
            ->when($productoId, fn ($q) => $q->where('producto_id', $productoId))
            ->groupBy('producto_id')->selectRaw('MAX(id) as id');

        return MovimientoInventario::query()->whereIn('id', $ultimos)->where('saldo_cantidad', '>', 0)
            ->get(['id', 'producto_id', 'saldo_cantidad', 'saldo_costo_promedio'])->keyBy('producto_id');
    }

    /** @return array<string, string|null> */
    private function movimiento(MovimientoInventario $m): array
    {
        [$codigo, $operacion] = self::OPERACIONES[$m->motivo] ?? ['99', 'Otros'];
        $d = $m->documento;
        [$tipo, $serie, $numero] = match (true) {
            $d instanceof Comprobante, $d instanceof Compra => [in_array($d->tipo_comprobante, self::COMPROBANTES, true) ? $d->tipo_comprobante : '00', $d->serie, $d->correlativo],
            $d instanceof LiquidacionCompra => [LiquidacionCompra::TIPO, $d->serie, (string) $d->correlativo],
            $d instanceof OperacionInventario => ['00', '', (string) $d->numero],
            default => ['00', '', ''],
        };
        $entrada = $m->tipo === 'entrada';
        $lado = ['cantidad' => $m->cantidad, 'costo_unitario' => $m->costo_unitario, 'costo_total' => $m->costo_total];

        return [
            'fecha' => $m->created_at->toDateString(), 'tipo_documento' => $tipo, 'serie' => $serie, 'numero' => $numero,
            'tipo_operacion' => $codigo, 'operacion' => $operacion,
            ...$this->prefijar('entrada_', $entrada ? $lado : []), ...$this->prefijar('salida_', $entrada ? [] : $lado),
            ...$this->saldo($m->saldo_cantidad, $m->saldo_costo_promedio),
        ];
    }

    /** @return array<string, string|null> */
    private function saldo(string $cantidad, ?string $promedio): array
    {
        return ['saldo_cantidad' => $cantidad, 'saldo_costo_unitario' => $promedio,
            'saldo_costo_total' => $promedio === null ? null : (string) BigDecimal::of($cantidad)->multipliedBy($promedio)->toScale(2, RoundingMode::HalfUp)];
    }

    /**
     * @param  array<string, string|null>  $lado
     * @return array<string, string|null>
     */
    private function prefijar(string $prefijo, array $lado): array
    {
        return collect(['cantidad', 'costo_unitario', 'costo_total'])->mapWithKeys(fn ($k) => [$prefijo.$k => $lado[$k] ?? null])->all();
    }
}
