<?php

namespace App\Modules\Cuentas\Services;

use App\Models\CajaMovimiento;
use App\Models\Comprobante;
use App\Models\ComprobanteCuota;
use App\Models\Tercero;
use App\Models\User;
use App\Modules\Caja\Services\Tesoreria;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Lo que deben los clientes por ventas al crédito. El saldo no se guarda: sale de las cuotas, los cobros en caja y las
 * notas de crédito aceptadas. Lo abonado cubre primero la cuota más antigua.
 */
final class Cobranzas
{
    /** Neto en caja de la venta y de sus notas de crédito (devoluciones). */
    private const COBRADO = "(select coalesce(sum(case when m.tipo = 'ingreso' then m.monto else -m.monto end), 0) from caja_movimientos m
        where m.comprobante_id = comprobantes.id or m.comprobante_id in (select n.id from comprobantes n where n.afectado_id = comprobantes.id))";

    private const ACREDITADO = "(select coalesce(sum(n.total), 0) from comprobantes n
        where n.afectado_id = comprobantes.id and n.estado = 'emitido' and n.sunat_estado = 'aceptado')";

    private const EXIGIBLE = '(select coalesce(sum(q.monto), 0) from comprobante_cuotas q where q.comprobante_id = comprobantes.id and q.fecha_pago < ?)';

    public function __construct(private readonly Tesoreria $tesoreria) {}

    /**
     * Ventas al crédito con saldo. Agrega por_cobrar, abonado y lo ya vencido a hoy, hace 30 y hace 60 días.
     *
     * @return Builder<Comprobante>
     */
    public function pendientes(): Builder
    {
        $ventas = Comprobante::query()->select('comprobantes.*')
            ->where('forma_pago', 'credito')->where('estado', 'emitido')->whereIn('tipo_comprobante', [Comprobante::FACTURA, Comprobante::BOLETA])
            ->selectRaw('(select coalesce(sum(q.monto), 0) from comprobante_cuotas q where q.comprobante_id = comprobantes.id) as por_cobrar')
            ->selectRaw(self::COBRADO.' + '.self::ACREDITADO.' as abonado');
        foreach ([0, 30, 60] as $dias) {
            $ventas->selectRaw(self::EXIGIBLE." as exigible_{$dias}", [today()->subDays($dias)->toDateString()]);
        }

        // Medio céntimo de margen: SQLite suma con decimales binarios.
        return Comprobante::query()->fromSub($ventas, 'comprobantes')->whereRaw('por_cobrar - abonado > 0.005');
    }

    /** @return array{total: string, vencido: string, documentos: int, clientes: int, tramos: array<string, string>} */
    public function resumen(?int $terceroId = null): array
    {
        $vencido = fn (int $dias) => "coalesce(sum(case when exigible_{$dias} > abonado then exigible_{$dias} - abonado else 0 end), 0)";
        $f = $this->pendientes()->when($terceroId, fn ($q) => $q->where('tercero_id', $terceroId))->toBase()
            ->selectRaw('count(*) as documentos, count(distinct tercero_id) as clientes, coalesce(sum(por_cobrar - abonado), 0) as total')
            ->selectRaw("{$vencido(0)} as v0, {$vencido(30)} as v30, {$vencido(60)} as v60")->first();
        $n = fn (string $campo) => self::soles($f->{$campo});

        return [
            'total' => (string) $n('total'), 'vencido' => (string) $n('v0'), 'documentos' => (int) $f->documentos, 'clientes' => (int) $f->clientes,
            'tramos' => [
                'por_vencer' => (string) $n('total')->minus($n('v0')), '1_30' => (string) $n('v0')->minus($n('v30')),
                '31_60' => (string) $n('v30')->minus($n('v60')), 'mas_60' => (string) $n('v60'),
            ],
        ];
    }

    /** Positivo: lo que debe el cliente. Negativo: lo que hay que devolverle. Vale también para ventas al contado. */
    public function saldo(Comprobante $c): BigDecimal
    {
        $notas = $c->notas()->get();
        $debe = $c->forma_pago === 'credito'
            ? self::soles($c->cuotas()->sum('monto'))
            : BigDecimal::of($c->total)->minus($c->detraccion['monto'] ?? 0)->plus($c->percepcion['monto'] ?? 0);

        return $notas->reduce(fn (BigDecimal $s, Comprobante $n) => $s
            ->minus($n->estado === 'emitido' && $n->sunat_estado === Comprobante::ACEPTADO ? $n->total : 0)
            ->minus($this->tesoreria->totalCobrado($n)), $debe->minus($this->tesoreria->totalCobrado($c)));
    }

    /** @return list<array{numero: int, monto: string, fecha_pago: string, saldo: string, dias_atraso: int}> */
    public function cuotas(Comprobante $c): array
    {
        $cuotas = $c->cuotas()->get();
        $abonado = $cuotas->reduce(fn (BigDecimal $s, ComprobanteCuota $q) => $s->plus($q->monto), BigDecimal::zero())->minus($this->saldo($c));

        return $cuotas->map(function (ComprobanteCuota $q) use (&$abonado): array {
            $cubre = BigDecimal::max(BigDecimal::min($abonado, $q->monto), BigDecimal::zero());
            $abonado = $abonado->minus($cubre);
            $saldo = BigDecimal::of($q->monto)->minus($cubre);

            return [
                'numero' => $q->numero, 'monto' => $q->monto, 'fecha_pago' => $q->fecha_pago->toDateString(), 'saldo' => (string) $saldo->toScale(2),
                'dias_atraso' => $saldo->isPositive() && $q->fecha_pago->lt(today()) ? (int) $q->fecha_pago->diffInDays(today()) : 0,
            ];
        })->all();
    }

    public function cobrar(int $id, string $metodo, string $monto, ?string $referencia, User $user): CajaMovimiento
    {
        return DB::transaction(function () use ($id, $metodo, $monto, $referencia, $user): CajaMovimiento {
            $c = Comprobante::query()->lockForUpdate()->findOrFail($id);
            abort_unless($c->forma_pago === 'credito' && $c->estado === 'emitido' && $c->tipo_comprobante !== Comprobante::NOTA_CREDITO, 422,
                'Este comprobante no tiene cuotas por cobrar.');
            $saldo = $this->saldo($c);
            if ($saldo->isLessThan($monto)) {
                throw ValidationException::withMessages(['monto' => 'El cliente debe S/ '.BigDecimal::max($saldo, 0)->toScale(2).'.']);
            }

            return $this->tesoreria->registrarCobranza($c, $metodo, BigDecimal::of($monto), $referencia, $user);
        }, 3);
    }

    /** Debe llamarse dentro de una transacción: bloquea al cliente para que dos ventas a la vez no superen el límite. */
    public function exigirCredito(int $terceroId, string $nueva, ?int $exceptoId, User $user): void
    {
        $t = Tercero::query()->lockForUpdate()->findOrFail($terceroId);
        if ($t->limite_credito === null || $user->can('ventas.override_credito')) {
            return;
        }
        $debe = self::soles($this->pendientes()->where('tercero_id', $terceroId)->when($exceptoId, fn ($q) => $q->where('id', '!=', $exceptoId))
            ->toBase()->selectRaw('coalesce(sum(por_cobrar - abonado), 0) as debe')->value('debe'));
        if ($debe->plus($nueva)->isGreaterThan($t->limite_credito)) {
            throw ValidationException::withMessages(['tercero_id' => "Supera su límite de crédito de S/ {$t->limite_credito}: ya debe S/ {$debe}."]);
        }
    }

    public static function soles(string|int|float|null $n): BigDecimal
    {
        return BigDecimal::of((string) ($n ?? 0))->toScale(2, RoundingMode::HalfUp);
    }
}
