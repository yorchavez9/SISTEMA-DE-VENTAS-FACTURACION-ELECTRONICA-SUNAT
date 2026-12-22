<?php

namespace App\Modules\Cuentas\Services;

use App\Models\CajaMovimiento;
use App\Models\Comprobante;
use App\Models\ComprobanteCuota;
use App\Models\Percepcion;
use App\Models\Tercero;
use App\Models\User;
use App\Modules\Caja\Services\Tesoreria;
use App\Modules\Cuentas\Jobs\ProcesarPercepcion;
use App\Modules\Cuentas\Support\SerieTributaria;
use App\Modules\Organizacion\Enums\TipoSerie;
use App\Modules\Ventas\Services\RegistroInterno;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Lo que deben los clientes por ventas al crédito. El saldo no se guarda: sale de las cuotas, los cobros en caja y las
 * notas de crédito aceptadas. Una nota de débito es una deuda aparte, con su propia cuota. Lo abonado cubre primero la cuota más antigua.
 */
final class Cobranzas
{
    /** Neto en caja de la venta y de sus notas de crédito (devoluciones), en la moneda del comprobante. */
    private const COBRADO = "(select coalesce(sum(case when m.tipo = 'ingreso' then coalesce(m.importe_documento, m.monto) else -coalesce(m.importe_documento, m.monto) end), 0) from caja_movimientos m
        where m.comprobante_id = comprobantes.id or m.comprobante_id in (select n.id from comprobantes n where n.afectado_id = comprobantes.id and n.tipo_comprobante = '07'))";

    private const ACREDITADO = "(select coalesce(sum(n.total), 0) from comprobantes n
        where n.afectado_id = comprobantes.id and n.tipo_comprobante = '07' and n.estado = 'emitido' and n.sunat_estado = 'aceptado')";

    /** Factor a soles de cada comprobante. */
    private const TC = 'coalesce(tipo_cambio, 1)';

    private const EXIGIBLE = '(select coalesce(sum(q.monto), 0) from comprobante_cuotas q where q.comprobante_id = comprobantes.id and q.fecha_pago < ?)';

    public function __construct(private readonly Tesoreria $tesoreria, private readonly RegistroInterno $registro) {}

    /**
     * Ventas al crédito con saldo. Agrega por_cobrar, abonado y lo ya vencido a hoy, hace 30 y hace 60 días.
     *
     * @return Builder<Comprobante>
     */
    public function pendientes(): Builder
    {
        $ventas = Comprobante::query()->select('comprobantes.*')
            ->where('forma_pago', 'credito')->where('estado', 'emitido')->whereIn('tipo_comprobante', [Comprobante::FACTURA, Comprobante::BOLETA, Comprobante::NOTA_DEBITO])
            ->selectRaw('(select coalesce(sum(q.monto), 0) from comprobante_cuotas q where q.comprobante_id = comprobantes.id) as por_cobrar')
            ->selectRaw(self::COBRADO.' + '.self::ACREDITADO.' as abonado');
        foreach ([0, 30, 60] as $dias) {
            $ventas->selectRaw(self::EXIGIBLE." as exigible_{$dias}", [today()->subDays($dias)->toDateString()]);
        }

        // Medio céntimo de margen: SQLite suma con decimales binarios.
        return Comprobante::query()->fromSub($ventas, 'comprobantes')->whereRaw('por_cobrar - abonado > 0.005');
    }

    /** @return array{total: string, vencido: string, documentos: int, clientes: int, tramos: array<string, string>} en soles */
    public function resumen(?int $terceroId = null): array
    {
        // Lo que está en dólares se suma en soles, al tipo de cambio de cada comprobante.
        $vencido = fn (int $dias) => "coalesce(sum(case when exigible_{$dias} > abonado then (exigible_{$dias} - abonado) * ".self::TC.' else 0 end), 0)';
        $f = $this->pendientes()->when($terceroId, fn ($q) => $q->where('tercero_id', $terceroId))->toBase()
            ->selectRaw('count(*) as documentos, count(distinct tercero_id) as clientes, coalesce(sum((por_cobrar - abonado) * '.self::TC.'), 0) as total')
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
        $notas = $c->notasCredito()->get();
        $debe = $c->forma_pago === 'credito'
            ? self::soles($c->cuotas()->sum('monto'))
            : BigDecimal::of($c->total)->minus($c->detraccion['monto'] ?? 0)->plus(($c->percepcion['en_cobro'] ?? false) ? 0 : ($c->percepcion['monto'] ?? 0));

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
        $percepcion = null;
        $movimiento = DB::transaction(function () use ($id, $metodo, $monto, $referencia, $user, &$percepcion): CajaMovimiento {
            $c = Comprobante::query()->lockForUpdate()->findOrFail($id);
            abort_unless($c->forma_pago === 'credito' && $c->estado === 'emitido' && $c->tipo_comprobante !== Comprobante::NOTA_CREDITO, 422,
                'Este comprobante no tiene cuotas por cobrar.');
            $saldo = $this->saldo($c);
            if ($saldo->isLessThan($monto)) {
                throw ValidationException::withMessages(['monto' => 'El cliente debe '.Comprobante::simbolo($c->moneda).' '.BigDecimal::max($saldo, 0)->toScale(2).'.']);
            }

            if (($c->percepcion['en_cobro'] ?? false) && ! $saldo->isEqualTo($monto)) {
                throw ValidationException::withMessages(['monto' => 'Esta factura lleva percepción: se cobra completa en un solo pago de '.Comprobante::simbolo($c->moneda).' '.$saldo->toScale(2).'.']);
            }
            $movimiento = $this->tesoreria->registrarCobranza($c, $metodo, BigDecimal::of($monto), $referencia, $user);
            $percepcion = $this->percibir($c, $metodo, BigDecimal::of($monto), $referencia, $user);

            return $movimiento;
        }, 3);
        if ($percepcion !== null) {
            ProcesarPercepcion::dispatch($percepcion->empresa_id, $percepcion->id);
        }
        // Lo cobrado por una nota de venta también se lleva en la API.
        $c = Comprobante::query()->findOrFail($id);
        if ($c->tipo_comprobante === Comprobante::NOTA_VENTA) {
            rescue(fn () => $this->registro->notaVenta($c));
        }

        return $movimiento;
    }

    /** Lo que se percibe además de un cobro de importe dado; null si la factura no la lleva en sus cobros. */
    public static function percepcionDelCobro(Comprobante $c, BigDecimal $importe): ?BigDecimal
    {
        $p = $c->percepcion;

        return ($p['en_cobro'] ?? false) ? $importe->multipliedBy($p['porcentaje'])->dividedBy(100, 2, RoundingMode::HalfUp) : null;
    }

    /** Factura al crédito sujeta a percepción: el cliente paga además la percepción del cobro y se emite el comprobante 40. */
    private function percibir(Comprobante $c, string $metodo, BigDecimal $importe, ?string $referencia, User $user): ?Percepcion
    {
        $monto = self::percepcionDelCobro($c, $importe);
        if ($monto === null || ! $monto->isPositive()) {
            return null;
        }
        $serie = SerieTributaria::exigir(TipoSerie::Percepcion, $c->sucursal_id, 'metodo');
        $movimiento = $this->tesoreria->registrarPercepcion($c, $metodo, $monto, $referencia, $user);
        $percepcion = $c->percepciones()->create([
            'caja_movimiento_id' => $movimiento->id, 'serie_id' => $serie->id, 'serie' => $serie->serie, 'fecha_emision' => today(),
            'importe' => (string) $importe, 'porcentaje' => (string) $c->percepcion['porcentaje'], 'monto' => (string) $monto,
            'sunat_estado' => Percepcion::POR_ENVIAR, 'user_id' => $user->id,
        ]);
        activity('ventas')->performedOn($c)->log("Percepción de S/ {$monto} al cobrar {$c->numero}");

        return $percepcion;
    }

    /** Debe llamarse dentro de una transacción: bloquea al cliente para que dos ventas a la vez no superen el límite. */
    public function exigirCredito(int $terceroId, string $nueva, ?int $exceptoId, User $user): void
    {
        $t = Tercero::query()->lockForUpdate()->findOrFail($terceroId);
        if ($t->limite_credito === null || $user->can('ventas.override_credito')) {
            return;
        }
        $debe = self::soles($this->pendientes()->where('tercero_id', $terceroId)->when($exceptoId, fn ($q) => $q->where('id', '!=', $exceptoId))
            ->toBase()->selectRaw('coalesce(sum((por_cobrar - abonado) * '.self::TC.'), 0) as debe')->value('debe'));
        if ($debe->plus($nueva)->isGreaterThan($t->limite_credito)) {
            throw ValidationException::withMessages(['tercero_id' => "Supera su límite de crédito de S/ {$t->limite_credito}: ya debe S/ {$debe}."]);
        }
    }

    public static function soles(string|int|float|null $n): BigDecimal
    {
        return BigDecimal::of((string) ($n ?? 0))->toScale(2, RoundingMode::HalfUp);
    }
}
