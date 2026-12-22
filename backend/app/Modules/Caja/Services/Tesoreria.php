<?php

namespace App\Modules\Caja\Services;

use App\Models\Caja;
use App\Models\CajaMovimiento;
use App\Models\CajaTurno;
use App\Models\Compra;
use App\Models\Comprobante;
use App\Models\LiquidacionCompra;
use App\Models\Percepcion;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Turnos de caja y todo el dinero que entra o sale en ellos. */
final class Tesoreria
{
    public function turnoAbierto(User $user, bool $bloquear = false): ?CajaTurno
    {
        return CajaTurno::query()->where('usuario_abierto_id', $user->id)->when($bloquear, fn ($q) => $q->lockForUpdate())->first();
    }

    public function abrir(int $cajaId, string $monto, User $user): CajaTurno
    {
        $caja = Caja::query()->where('activo', true)->findOrFail($cajaId);
        try {
            $turno = CajaTurno::create([
                'caja_id' => $caja->id, 'caja_abierta_id' => $caja->id, 'user_id' => $user->id, 'usuario_abierto_id' => $user->id,
                'abierto_at' => now(), 'monto_apertura' => $monto,
            ]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['caja_id' => $this->turnoAbierto($user) !== null
                ? 'Ya tiene un turno abierto.' : 'Esa caja ya tiene un turno abierto por otro usuario.']);
        }
        activity('caja')->performedOn($turno)->withProperties(['monto_apertura' => $monto])->log("Apertura de {$caja->nombre}");

        return $turno->refresh();
    }

    public function cerrar(int $turnoId, string $declarado, ?string $observacion, User $user): CajaTurno
    {
        return DB::transaction(function () use ($turnoId, $declarado, $observacion, $user): CajaTurno {
            $turno = CajaTurno::query()->with('caja')->lockForUpdate()->findOrFail($turnoId);
            abort_if($turno->cerrado_at !== null, 422, 'Este turno ya está cerrado.');
            abort_unless($turno->user_id === $user->id || $user->can('caja.cerrar_ajeno'), 403, 'Solo puede cerrar su propio turno.');

            $esperado = $this->efectivo($turno);
            $diferencia = BigDecimal::of($declarado)->minus($esperado);
            if (! $diferencia->isZero() && blank($observacion)) {
                throw ValidationException::withMessages(['observacion' => 'Explique la diferencia de S/ '.$diferencia->toScale(2).'.']);
            }
            $turno->update([
                'cerrado_at' => now(), 'cerrado_por' => $user->id, 'monto_esperado' => (string) $esperado, 'monto_declarado' => $declarado,
                'diferencia' => (string) $diferencia, 'observacion' => $observacion, 'caja_abierta_id' => null, 'usuario_abierto_id' => null,
            ]);
            activity('caja')->performedOn($turno)->withProperties($turno->only(['monto_esperado', 'monto_declarado', 'diferencia', 'observacion']))
                ->log("Cierre de {$turno->caja->nombre}");

            return $turno;
        }, 3);
    }

    /** @param array{tipo: string, metodo: string, monto: string, concepto: string, referencia?: string|null} $datos */
    public function registrarManual(array $datos, User $user): CajaMovimiento
    {
        return DB::transaction(function () use ($datos, $user): CajaMovimiento {
            $turno = $this->exigirTurno($user, true);
            if ($datos['tipo'] === 'egreso' && $datos['metodo'] === CajaMovimiento::EFECTIVO) {
                $this->exigirEfectivo($turno, BigDecimal::of($datos['monto']), 'monto');
            }

            return $turno->movimientos()->create([...$datos, 'origen' => 'manual', 'user_id' => $user->id]);
        }, 3);
    }

    /**
     * Deja lo cobrado por un comprobante igual a $pagos: registra solo la diferencia por medio de pago.
     * Al anular se pasa [] y se devuelve todo. Debe llamarse dentro de una transacción.
     *
     * @param  list<array{metodo: string, monto: string, referencia: string|null}>  $pagos
     */
    public function ajustarCobro(Comprobante $c, array $pagos, string $origen, User $user): void
    {
        [$turno, $diferencias] = $this->planear($c, $pagos, $user, true);
        $referencias = array_column($pagos, 'referencia', 'metodo');
        $nuevos = [];
        foreach ($diferencias as $metodo => $monto) {
            $nuevos[] = $turno->movimientos()->create([
                'tipo' => $monto->isPositive() ? 'ingreso' : 'egreso', 'origen' => $origen, 'metodo' => $metodo, 'monto' => (string) $monto->abs(),
                'concepto' => ['venta' => 'Venta', 'correccion' => 'Corrección de', 'anulacion' => 'Anulación de'][$origen]." {$c->numero}",
                'referencia' => $referencias[$metodo] ?? null, 'comprobante_id' => $c->id, 'user_id' => $user->id,
                'importe_documento' => $c->tipo_cambio === null ? null : (string) $c->enMoneda($monto->abs()),
            ]);
        }
        $this->cuadrarMoneda($c, $nuevos, $pagos);
    }

    /**
     * En otra moneda, convertir cada movimiento por separado puede dejar un céntimo de diferencia: el último lo absorbe,
     * para que lo cobrado en la moneda del comprobante sea exactamente lo que valen los pagos (o cero si se devolvió todo).
     *
     * @param  list<CajaMovimiento>  $nuevos
     * @param  list<array{monto: string}>  $pagos
     */
    private function cuadrarMoneda(Comprobante $c, array $nuevos, array $pagos): void
    {
        if ($c->tipo_cambio === null || $nuevos === []) {
            return;
        }
        $soles = array_reduce($pagos, fn (BigDecimal $s, array $p) => $s->plus($p['monto']), BigDecimal::zero());
        $diferencia = $c->enMoneda($soles)->minus($this->totalCobrado($c));
        if (! $diferencia->isZero()) {
            $ultimo = end($nuevos);
            $importe = BigDecimal::of($ultimo->importe_documento)->plus($ultimo->tipo === 'ingreso' ? $diferencia : $diferencia->negated());
            $ultimo->update(['importe_documento' => (string) $importe]);
        }
    }

    /** Falla si no se podría devolver lo cobrado. Sirve para comprobarlo antes de llamar a la API. */
    public function exigirDevolucionPosible(Comprobante $c, User $user): void
    {
        $this->planear($c, [], $user, false);
    }

    /**
     * Cobro de una venta al crédito, por $monto en la moneda del comprobante. En dólares entra a caja en soles al tipo
     * de cambio de la venta. Debe llamarse dentro de una transacción.
     */
    public function registrarCobranza(Comprobante $c, string $metodo, BigDecimal $monto, ?string $referencia, User $user): CajaMovimiento
    {
        return $this->exigirTurno($user, true)->movimientos()->create([
            'tipo' => 'ingreso', 'origen' => 'cobranza', 'metodo' => $metodo, 'monto' => (string) $c->aSoles($monto), 'concepto' => "Cobranza de {$c->numero}",
            'importe_documento' => $c->tipo_cambio === null ? null : (string) $monto->toScale(2),
            'referencia' => $referencia, 'comprobante_id' => $c->id, 'user_id' => $user->id,
        ]);
    }

    /** Percepción cobrada junto con una cuota: entra a caja, pero no abona la factura. */
    public function registrarPercepcion(Comprobante $c, string $metodo, BigDecimal $monto, ?string $referencia, User $user): CajaMovimiento
    {
        return $this->exigirTurno($user, true)->movimientos()->create([
            'tipo' => 'ingreso', 'origen' => 'percepcion', 'metodo' => $metodo, 'monto' => (string) $monto,
            'concepto' => "Percepción al cobrar {$c->numero}", 'referencia' => $referencia, 'user_id' => $user->id,
        ]);
    }

    /** Devuelve al cliente lo percibido de una percepción revertida. Debe llamarse dentro de una transacción. */
    public function devolverPercepcion(Percepcion $p, string $metodo, BigDecimal $monto, ?string $referencia, User $user): CajaMovimiento
    {
        $turno = $this->exigirTurno($user, true);
        if ($metodo === CajaMovimiento::EFECTIVO) {
            $this->exigirEfectivo($turno, $monto, 'metodo');
        }

        return $turno->movimientos()->create([
            'tipo' => 'egreso', 'origen' => 'percepcion', 'metodo' => $metodo, 'monto' => (string) $monto,
            'concepto' => "Devolución de percepción {$p->numero}", 'referencia' => $referencia, 'user_id' => $user->id,
        ]);
    }

    /** Pago a un proveedor. Debe llamarse dentro de una transacción. */
    public function registrarPago(Compra $c, string $metodo, BigDecimal $monto, ?string $referencia, User $user, string $campo): CajaMovimiento
    {
        $turno = $this->exigirTurno($user, true);
        if ($metodo === CajaMovimiento::EFECTIVO) {
            $this->exigirEfectivo($turno, $monto, $campo);
        }

        return $turno->movimientos()->create([
            'tipo' => 'egreso', 'origen' => 'pago', 'metodo' => $metodo, 'monto' => (string) $monto, 'concepto' => "Pago de compra {$c->numero}",
            'referencia' => $referencia, 'compra_id' => $c->id, 'user_id' => $user->id,
        ]);
    }

    /** Pago del neto de una liquidación de compra al vendedor. Debe llamarse dentro de una transacción. */
    public function pagarLiquidacion(LiquidacionCompra $l, string $metodo, ?string $referencia, User $user): CajaMovimiento
    {
        $turno = $this->exigirTurno($user, true);
        $monto = BigDecimal::of((string) $l->neto);
        if ($metodo === CajaMovimiento::EFECTIVO) {
            $this->exigirEfectivo($turno, $monto, 'metodo');
        }

        return $turno->movimientos()->create([
            'tipo' => 'egreso', 'origen' => 'pago', 'metodo' => $metodo, 'monto' => (string) $monto, 'concepto' => "Pago de liquidación de compra {$l->numero}",
            'referencia' => $referencia, 'liquidacion_compra_id' => $l->id, 'user_id' => $user->id,
        ]);
    }

    /** Al anular una compra, lo pagado vuelve al turno de quien anula, por los mismos medios. */
    public function devolverPagos(Compra $c, User $user): void
    {
        $pagado = $this->pagado($c);
        if ($pagado === []) {
            return;
        }
        $turno = $this->exigirTurno($user, true);
        foreach ($pagado as $metodo => $monto) {
            $turno->movimientos()->create([
                'tipo' => 'ingreso', 'origen' => 'anulacion', 'metodo' => $metodo, 'monto' => (string) $monto,
                'concepto' => "Anulación de compra {$c->numero}", 'compra_id' => $c->id, 'user_id' => $user->id,
            ]);
        }
    }

    /** @return array<string, BigDecimal> neto pagado por medio, sin los que quedaron en cero */
    public function pagado(Compra $c): array
    {
        return array_map(fn (BigDecimal $m) => $m->negated(), $this->neto($c->pagos()->get()));
    }

    /** Devuelve dinero al cliente por una nota de crédito, $monto en la moneda de la nota. Debe llamarse dentro de una transacción. */
    public function registrarDevolucion(Comprobante $nota, string $metodo, BigDecimal $monto, ?string $referencia, User $user): void
    {
        $turno = $this->exigirTurno($user, true);
        $soles = $nota->aSoles($monto);
        if ($metodo === CajaMovimiento::EFECTIVO) {
            $this->exigirEfectivo($turno, $soles, 'metodo');
        }
        $turno->movimientos()->create([
            'tipo' => 'egreso', 'origen' => 'nota', 'metodo' => $metodo, 'monto' => (string) $soles, 'concepto' => "Devolución por {$nota->numero}",
            'importe_documento' => $nota->tipo_cambio === null ? null : (string) $monto->toScale(2),
            'referencia' => $referencia, 'comprobante_id' => $nota->id, 'user_id' => $user->id,
        ]);
    }

    /** Neto cobrado en la moneda del comprobante; negativo si se devolvió. */
    public function totalCobrado(Comprobante $c): BigDecimal
    {
        return $c->cobros()->get()->reduce(fn (BigDecimal $s, CajaMovimiento $m) => $s->plus(
            ($m->tipo === 'ingreso' ? '' : '-').($m->importe_documento ?? $m->monto)
        ), BigDecimal::zero()->toScale(2));
    }

    public function tieneCobros(Comprobante $c): bool
    {
        return $this->cobrado($c) !== [];
    }

    /**
     * @return array{metodos: array<string, array{ingresos: string, egresos: string}>, efectivo: string}
     */
    public function resumen(CajaTurno $turno): array
    {
        $metodos = [];
        foreach ($turno->movimientos()->toBase()->selectRaw('metodo, tipo, sum(monto) as monto')->groupBy('metodo', 'tipo')->get() as $f) {
            $metodos[$f->metodo] ??= ['ingresos' => '0.00', 'egresos' => '0.00'];
            $metodos[$f->metodo][$f->tipo.'s'] = (string) BigDecimal::of((string) $f->monto)->toScale(2, RoundingMode::HalfUp);
        }

        return ['metodos' => $metodos, 'efectivo' => (string) $this->efectivo($turno)];
    }

    /** Lo que debería haber en el cajón. */
    private function efectivo(CajaTurno $turno): BigDecimal
    {
        $suma = $turno->movimientos()->where('metodo', CajaMovimiento::EFECTIVO)
            ->selectRaw("sum(case when tipo = 'ingreso' then monto else -monto end) as neto")->toBase()->value('neto');

        return BigDecimal::of((string) ($suma ?? 0))->toScale(2, RoundingMode::HalfUp)->plus($turno->monto_apertura);
    }

    /**
     * @param  list<array{metodo: string, monto: string, referencia: string|null}>  $pagos
     * @return array{0: CajaTurno|null, 1: array<string, BigDecimal>} turno null solo si no hay nada que mover
     */
    private function planear(Comprobante $c, array $pagos, User $user, bool $bloquear): array
    {
        $diferencias = array_map(fn (BigDecimal $m) => $m->negated(), $this->cobrado($c));
        foreach ($pagos as $p) {
            $diferencias[$p['metodo']] = ($diferencias[$p['metodo']] ?? BigDecimal::zero())->plus($p['monto']);
        }
        $diferencias = array_filter($diferencias, fn (BigDecimal $m) => ! $m->isZero());
        if ($diferencias === []) {
            return [null, []];
        }
        $turno = $this->exigirTurno($user, $bloquear);
        $efectivo = $diferencias[CajaMovimiento::EFECTIVO] ?? null;
        if ($efectivo?->isNegative()) {
            $this->exigirEfectivo($turno, $efectivo->abs(), 'pagos');
        }

        return [$turno, $diferencias];
    }

    /** @return array<string, BigDecimal> neto cobrado por medio de pago, sin los que quedaron en cero */
    private function cobrado(Comprobante $c): array
    {
        return $this->neto($c->cobros()->get());
    }

    /**
     * @param  iterable<CajaMovimiento>  $movimientos
     * @return array<string, BigDecimal> ingresos menos egresos por medio
     */
    private function neto(iterable $movimientos): array
    {
        $neto = [];
        foreach ($movimientos as $m) {
            $neto[$m->metodo] = ($neto[$m->metodo] ?? BigDecimal::zero())->plus($m->tipo === 'ingreso' ? $m->monto : '-'.$m->monto);
        }

        return array_filter($neto, fn (BigDecimal $m) => ! $m->isZero());
    }

    private function exigirTurno(User $user, bool $bloquear): CajaTurno
    {
        return $this->turnoAbierto($user, $bloquear) ?? throw ValidationException::withMessages(['pagos' => 'Abra un turno de caja para mover dinero.']);
    }

    private function exigirEfectivo(CajaTurno $turno, BigDecimal $sale, string $campo): void
    {
        $hay = $this->efectivo($turno);
        if ($hay->isLessThan($sale)) {
            throw ValidationException::withMessages([$campo => "En su caja solo hay S/ {$hay} en efectivo."]);
        }
    }
}
