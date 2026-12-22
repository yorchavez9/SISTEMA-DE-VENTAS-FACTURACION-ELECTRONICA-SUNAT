<?php

namespace App\Modules\Inventario\Services;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Empresa;
use App\Models\MovimientoInventario;
use App\Models\OperacionInventario;
use App\Models\Stock;
use App\Models\User;
use App\Modules\Organizacion\Support\AlmacenesPermitidos;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RegistrarOperacion
{
    public function __construct(private readonly EmpresaContext $context, private readonly Kardex $kardex, private readonly AlmacenesPermitidos $almacenes) {}

    /** @param array<string, mixed> $d validados por OperacionController */
    public function ejecutar(array $d, User $user): OperacionInventario
    {
        $this->almacenes->exigir($user, (int) $d['almacen_id']);

        // Reintenta si MySQL cancela la transacción por un bloqueo mutuo.
        return DB::transaction(function () use ($d, $user): OperacionInventario {
            $transferencia = $d['tipo'] === OperacionInventario::TRANSFERENCIA;
            $operacion = $this->crear([
                'tipo' => $d['tipo'], 'almacen_id' => $d['almacen_id'], 'observacion' => $d['observacion'] ?? null,
                'almacen_destino_id' => $transferencia ? $d['almacen_destino_id'] : null,
            ], $user);

            $pares = [];
            foreach ($d['items'] as $item) {
                $pares[] = [$d['almacen_id'], $item['producto_id']];
                if ($transferencia) {
                    $pares[] = [$d['almacen_destino_id'], $item['producto_id']];
                }
            }
            $stocks = $this->kardex->bloquear($pares);

            // Primero se revisan todos los ítems, para informar todos los errores juntos.
            $plan = [];
            $errores = [];
            foreach ($d['items'] as $i => $item) {
                $stock = $stocks["{$d['almacen_id']}-{$item['producto_id']}"];
                try {
                    $plan[] = [$stock, $this->delta($d['tipo'], $stock, $item), $this->costo($d['tipo'], $stock, $item, $user), $item['producto_id']];
                } catch (ValidationException $e) {
                    foreach ($e->errors() as $campo => $mensajes) {
                        $errores["items.{$i}.{$campo}"] = $mensajes;
                    }
                }
            }
            if ($errores !== []) {
                throw ValidationException::withMessages($errores);
            }

            foreach ($plan as [$stock, $delta, $costo, $productoId]) {
                if ($delta->isZero()) {
                    continue; // conteo sin diferencia
                }
                $salida = $this->kardex->mover($stock, $delta, $d['tipo'], $operacion, $user->id, $costo);
                if ($transferencia) {
                    $this->kardex->mover($stocks["{$d['almacen_destino_id']}-{$productoId}"], $delta->negated(), $d['tipo'], $operacion, $user->id,
                        $salida->costo_unitario === null ? null : BigDecimal::of($salida->costo_unitario));
                }
            }

            return $operacion;
        }, 3);
    }

    /** @param array<string, mixed> $datos */
    public function crear(array $datos, User $user): OperacionInventario
    {
        // El bloqueo de la empresa evita números repetidos.
        Empresa::query()->whereKey($this->context->require()->id)->lockForUpdate()->first();

        return OperacionInventario::create([
            ...$datos, 'numero' => (int) OperacionInventario::query()->max('numero') + 1, 'user_id' => $user->id,
        ]);
    }

    /** @param array<string, mixed> $item */
    private function delta(string $tipo, Stock $stock, array $item): BigDecimal
    {
        $cantidad = BigDecimal::of((string) $item['cantidad']);
        $actual = BigDecimal::of($stock->cantidad);

        if ($tipo === OperacionInventario::CONTEO) {
            // Si hubo ventas después de contar, fijar la cantidad contada las borraría.
            if (! $actual->isEqualTo((string) $item['cantidad_sistema'])) {
                $this->error('cantidad', 'El stock cambió a '.Kardex::legible($actual).' mientras contaba. Quite el producto, vuelva a agregarlo y verifique la cantidad.');
            }

            return $cantidad->minus($actual);
        }
        if ($tipo === OperacionInventario::INICIAL && $this->tieneMovimientos($stock)) {
            $this->error('cantidad', 'Ya tiene movimientos en este almacén. Use una entrada o un conteo.');
        }
        if (in_array($tipo, [OperacionInventario::SALIDA, OperacionInventario::TRANSFERENCIA], true)) {
            if ($cantidad->isGreaterThan($actual)) {
                $this->error('cantidad', 'Stock insuficiente: hay '.Kardex::legible($actual).'.');
            }

            return $cantidad->negated();
        }

        return $cantidad;
    }

    /** @param array<string, mixed> $item */
    private function costo(string $tipo, Stock $stock, array $item, User $user): ?BigDecimal
    {
        // Quien no puede ver costos registra solo cantidades.
        if (! in_array($tipo, [OperacionInventario::INICIAL, OperacionInventario::ENTRADA], true) || ! $user->can('productos.ver_costos')) {
            return null;
        }
        if (isset($item['costo_unitario'])) {
            return BigDecimal::of((string) $item['costo_unitario']);
        }

        return $stock->costo_promedio === null ? $this->error('costo_unitario', 'Indique el costo: el producto aún no tiene.') : null;
    }

    private function tieneMovimientos(Stock $stock): bool
    {
        return MovimientoInventario::query()->where(['almacen_id' => $stock->almacen_id, 'producto_id' => $stock->producto_id])->exists();
    }

    private function error(string $campo, string $mensaje): never
    {
        throw ValidationException::withMessages([$campo => $mensaje]);
    }
}
