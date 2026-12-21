<?php

namespace App\Modules\Ventas\Services;

use App\Models\Comprobante;
use App\Models\ComprobanteAnticipo;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Anticipos: una factura o boleta emitida por un pago adelantado, que luego se descuenta de la venta final.
 * Se aplica en el mismo tipo de comprobante (Cat. 12: 02 en factura, 03 en boleta) y al mismo cliente.
 * Su saldo es el total menos sus notas de crédito y lo aplicado en ventas vigentes.
 */
final class Anticipos
{
    /** @return Collection<int, array{id: int, numero: string, fecha_emision: string, total: string, disponible: string}> */
    public function disponibles(int $terceroId, string $tipo): Collection
    {
        return Comprobante::query()->where('es_anticipo', true)->where('tercero_id', $terceroId)->where('tipo_comprobante', $tipo)
            ->where('estado', 'emitido')->where('sunat_estado', Comprobante::ACEPTADO)->orderBy('id')->get()
            ->map(fn (Comprobante $a) => [...$a->only(['id', 'numero', 'total']), 'fecha_emision' => $a->fecha_emision->toDateString(), 'disponible' => (string) $this->saldo($a)])
            ->filter(fn (array $a) => BigDecimal::of($a['disponible'])->isPositive())->values();
    }

    public function saldo(Comprobante $a, ?int $exceptoVenta = null): BigDecimal
    {
        $aplicado = ComprobanteAnticipo::query()->where('anticipo_id', $a->id)
            ->whereHas('comprobante', fn ($q) => $q->where('estado', 'emitido')->when($exceptoVenta, fn ($w, $id) => $w->whereKeyNot($id)))->sum('monto');
        $acreditado = $a->notasCredito()->where('estado', 'emitido')->sum('total');

        return BigDecimal::of($a->total)->minus((string) $aplicado)->minus((string) $acreditado)->toScale(2, RoundingMode::HalfUp);
    }

    /**
     * Comprueba los anticipos pedidos para una venta. Con $bloquear, dentro de la transacción que la guarda.
     *
     * @param  list<array{comprobante_id: int, monto: string|float}>  $pedidos
     * @return list<array{anticipo_id: int, monto: string, anticipo: Comprobante}>
     */
    public function validar(array $pedidos, string $tipo, ?int $terceroId, ?int $exceptoVenta = null, bool $bloquear = false): array
    {
        $aplicados = [];
        foreach ($pedidos as $n => $p) {
            $a = Comprobante::query()->when($bloquear, fn ($q) => $q->lockForUpdate())->find($p['comprobante_id']);
            if ($a === null || ! $a->es_anticipo || $a->estado !== 'emitido' || $a->sunat_estado !== Comprobante::ACEPTADO) {
                $this->error("anticipos.{$n}.comprobante_id", 'Debe ser una factura o boleta de anticipo aceptada por SUNAT.');
            }
            if ($a->tercero_id !== $terceroId) {
                $this->error("anticipos.{$n}.comprobante_id", "El anticipo {$a->numero} es de otro cliente.");
            }
            if ($a->tipo_comprobante !== $tipo) {
                $this->error("anticipos.{$n}.comprobante_id", 'Un anticipo con '.($a->tipo_comprobante === Comprobante::FACTURA ? 'factura se aplica en una factura' : 'boleta se aplica en una boleta').'.');
            }
            $monto = BigDecimal::of((string) $p['monto']);
            $saldo = $this->saldo($a, $exceptoVenta);
            if ($monto->isGreaterThan($saldo)) {
                $this->error("anticipos.{$n}.monto", "Del anticipo {$a->numero} quedan S/ {$saldo}.");
            }
            $aplicados[] = ['anticipo_id' => $a->id, 'monto' => (string) $monto->toScale(2), 'anticipo' => $a];
        }

        return $aplicados;
    }

    /** Cat. 12: documento que sustenta el anticipo. */
    public static function tipoDocumento(Comprobante $anticipo): string
    {
        return $anticipo->tipo_comprobante === Comprobante::FACTURA ? '02' : '03';
    }

    private function error(string $campo, string $mensaje): never
    {
        throw ValidationException::withMessages([$campo => $mensaje]);
    }
}
