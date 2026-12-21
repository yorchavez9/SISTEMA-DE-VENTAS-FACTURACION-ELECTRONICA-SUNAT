<?php

namespace App\Modules\Cuentas\Services;

use App\Core\Tenancy\EmpresaContext;
use App\Models\CajaMovimiento;
use App\Models\Compra;
use App\Models\Retencion;
use App\Models\RetencionDocumento;
use App\Models\TasaTributaria;
use App\Models\Tercero;
use App\Models\User;
use App\Modules\Caja\Services\Tesoreria;
use App\Modules\Cuentas\Jobs\ProcesarRetencion;
use App\Modules\Cuentas\Support\SerieTributaria;
use App\Modules\Organizacion\Enums\TipoSerie;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Lo que se debe a los proveedores. Como en Cobranzas, el saldo se calcula: total menos lo pagado en caja
 * y menos lo retenido, si la empresa es agente de retención (§11.1).
 */
final class Pagos
{
    /** Motivos por los que una operación no lleva retención aunque el proveedor esté sujeto. */
    public const EXCLUSIONES = ['detraccion' => 'La operación está sujeta a detracción', 'percepcion' => 'La operación está sujeta a percepción'];

    public function __construct(private readonly Tesoreria $tesoreria, private readonly EmpresaContext $context) {}

    /** @return Builder<Compra> compras con saldo; agrega pagado (incluye lo retenido) */
    public function pendientes(): Builder
    {
        $compras = Compra::query()->select('compras.*')->where('estado', 'registrada')
            ->selectRaw("(select coalesce(sum(case when m.tipo = 'egreso' then m.monto else -m.monto end), 0) from caja_movimientos m where m.compra_id = compras.id)
                + (select coalesce(sum(d.monto), 0) from retencion_documentos d join retenciones r on r.id = d.retencion_id where d.compra_id = compras.id and r.sunat_estado <> ?) as pagado", [Retencion::ANULADO]);

        // Medio céntimo de margen: SQLite suma con decimales binarios.
        return Compra::query()->fromSub($compras, 'compras')->whereRaw('total - pagado > 0.005');
    }

    /** @return array{total: string, vencido: string, documentos: int, proveedores: int, tramos: array<string, string>} */
    public function resumen(): array
    {
        $q = $this->pendientes()->toBase()->selectRaw('count(*) as documentos, count(distinct tercero_id) as proveedores, coalesce(sum(total - pagado), 0) as total');
        foreach ([0, 30, 60] as $dias) {
            $q->selectRaw("coalesce(sum(case when fecha_vencimiento < ? then total - pagado else 0 end), 0) as v{$dias}", [today()->subDays($dias)->toDateString()]);
        }
        $f = $q->first();
        $n = fn (string $campo) => Cobranzas::soles($f->{$campo});

        return [
            'total' => (string) $n('total'), 'vencido' => (string) $n('v0'), 'documentos' => (int) $f->documentos, 'proveedores' => (int) $f->proveedores,
            'tramos' => [
                'por_vencer' => (string) $n('total')->minus($n('v0')), '1_30' => (string) $n('v0')->minus($n('v30')),
                '31_60' => (string) $n('v30')->minus($n('v60')), 'mas_60' => (string) $n('v60'),
            ],
        ];
    }

    public function saldo(Compra $c): BigDecimal
    {
        $retenido = (string) RetencionDocumento::query()->where('compra_id', $c->id)
            ->whereHas('retencion', fn ($q) => $q->where('sunat_estado', '<>', Retencion::ANULADO))->sum('monto');

        return array_reduce($this->tesoreria->pagado($c), fn (BigDecimal $s, BigDecimal $m) => $s->minus($m), BigDecimal::of($c->total))
            ->minus($retenido)->toScale(2);
    }

    /**
     * Tasa de retención si corresponde: empresa agente; factura mayor al umbral; proveedor que no es agente de retención
     * ni buen contribuyente.
     */
    public function tasaRetencion(Compra $c): ?TasaTributaria
    {
        if (! $this->context->require()->es_agente_retencion || $c->tipo_comprobante !== Compra::FACTURA) {
            return null;
        }
        $p = Tercero::query()->find($c->tercero_id, ['id', 'tipo_doc', 'es_agente_retencion', 'es_buen_contribuyente']);
        if ($p === null || $p->tipo_doc !== Tercero::RUC || $p->es_agente_retencion || $p->es_buen_contribuyente) {
            return null;
        }
        $tasa = TasaTributaria::query()->where('tipo', 'retencion')->where('codigo', '01')->where('activo', true)->first();

        return $tasa && BigDecimal::of($c->total)->isGreaterThan((string) ($tasa->umbral ?? 0)) ? $tasa : null;
    }

    /**
     * Paga la compra. Con retención, $importe es lo que se cancela de la deuda: se entrega el importe menos lo retenido
     * y se emite el comprobante de retención.
     *
     * @param  string|null  $exclusion  clave de EXCLUSIONES: el usuario indica que esta operación no lleva retención
     */
    public function pagar(int $id, string $metodo, string $importe, ?string $referencia, User $user, ?string $exclusion = null): CajaMovimiento
    {
        $retencion = null;
        $movimiento = DB::transaction(function () use ($id, $metodo, $importe, $referencia, $user, $exclusion, &$retencion): CajaMovimiento {
            $c = Compra::query()->lockForUpdate()->findOrFail($id);
            abort_unless($c->estado === 'registrada', 422, 'Esta compra está anulada.');
            $saldo = $this->saldo($c);
            if ($saldo->isLessThan($importe)) {
                throw ValidationException::withMessages(['monto' => "Solo se debe S/ {$saldo}."]);
            }

            [$movimiento, $retencion] = $this->aplicar($c, $metodo, BigDecimal::of($importe), $referencia, $user, 'metodo', $exclusion);

            return $movimiento;
        }, 3);
        $this->despachar($retencion);

        return $movimiento;
    }

    /**
     * Paga a la vez varias facturas de un mismo proveedor; las que llevan retención van en un solo comprobante.
     *
     * @param  list<array{id: int, importe: string}>  $items
     * @return list<CajaMovimiento>
     */
    public function pagarVarias(array $items, string $metodo, ?string $referencia, User $user, ?string $exclusion = null): array
    {
        $retencion = null;
        $movimientos = DB::transaction(function () use ($items, $metodo, $referencia, $user, $exclusion, &$retencion): array {
            $compras = Compra::query()->whereKey(array_column($items, 'id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $proveedor = $compras->first()?->tercero_id;
            $pagos = [];
            foreach ($items as $i => $item) {
                $c = $compras[$item['id']];
                if ($c->tercero_id !== $proveedor) {
                    throw ValidationException::withMessages(["compras.{$i}.id" => 'Todas las facturas deben ser del mismo proveedor.']);
                }
                abort_unless($c->estado === 'registrada', 422, "La compra {$c->numero} está anulada.");
                $saldo = $this->saldo($c);
                if ($saldo->isLessThan($item['importe'])) {
                    throw ValidationException::withMessages(["compras.{$i}.importe" => "De {$c->numero} solo se debe S/ {$saldo}."]);
                }
                $pagos[] = [$c, BigDecimal::of($item['importe'])];
            }
            [$movimientos, $retencion] = $this->aplicarVarias($pagos, $metodo, $referencia, $user, 'metodo', $exclusion);

            return $movimientos;
        }, 3);
        $this->despachar($retencion);

        return $movimientos;
    }

    /**
     * Registra el pago dentro de la transacción de quien llama. Después de confirmarla, llame a despachar().
     *
     * @return array{0: CajaMovimiento, 1: Retencion|null}
     */
    public function aplicar(Compra $c, string $metodo, BigDecimal $importe, ?string $referencia, User $user, string $campo, ?string $exclusion): array
    {
        [$movimientos, $retencion] = $this->aplicarVarias([[$c, $importe]], $metodo, $referencia, $user, $campo, $exclusion);

        return [$movimientos[0], $retencion];
    }

    /**
     * Un movimiento de caja por factura. A las que corresponde retención se les entrega el importe menos lo retenido,
     * y todas ellas van en un solo comprobante de retención.
     *
     * @param  list<array{0: Compra, 1: BigDecimal}>  $pagos  facturas del mismo proveedor y lo que se cancela de cada una
     * @return array{0: list<CajaMovimiento>, 1: Retencion|null}
     */
    public function aplicarVarias(array $pagos, string $metodo, ?string $referencia, User $user, string $campo, ?string $exclusion): array
    {
        $movimientos = [];
        $retenidas = [];
        foreach ($pagos as [$c, $importe]) {
            $tasa = $exclusion === null ? $this->tasaRetencion($c) : null;
            if ($exclusion !== null) {
                activity('compras')->performedOn($c)->withProperties(['motivo' => $exclusion])
                    ->log("Pago de {$c->numero} sin retención: ".self::EXCLUSIONES[$exclusion]);
            }
            $monto = $tasa ? $importe->multipliedBy((string) $tasa->porcentaje)->dividedBy(100, 2, RoundingMode::HalfUp) : BigDecimal::zero();
            $movimiento = $this->tesoreria->registrarPago($c, $metodo, $importe->minus($monto), $referencia, $user, $campo);
            $movimientos[] = $movimiento;
            if ($tasa) {
                $retenidas[] = ['compra' => $c, 'movimiento' => $movimiento, 'importe' => $importe, 'monto' => $monto, 'tasa' => $tasa];
            }
        }
        if ($retenidas === []) {
            return [$movimientos, null];
        }

        $primera = $retenidas[0];
        $serie = SerieTributaria::exigir(TipoSerie::Retencion, $primera['compra']->almacen()->value('sucursal_id'), $campo);
        $suma = fn (string $k) => (string) array_reduce($retenidas, fn (BigDecimal $s, array $r) => $s->plus($r[$k]), BigDecimal::zero()->toScale(2));
        $retencion = Retencion::create([
            'compra_id' => $primera['compra']->id, 'caja_movimiento_id' => $primera['movimiento']->id, 'serie_id' => $serie->id, 'serie' => $serie->serie,
            'fecha_emision' => today(), 'importe' => $suma('importe'), 'porcentaje' => (string) $primera['tasa']->porcentaje, 'monto' => $suma('monto'),
            'sunat_estado' => Retencion::POR_ENVIAR, 'user_id' => $user->id,
        ]);
        $retencion->documentos()->createMany(array_map(fn (array $r) => [
            'compra_id' => $r['compra']->id, 'caja_movimiento_id' => $r['movimiento']->id, 'importe' => (string) $r['importe'], 'monto' => (string) $r['monto'],
        ], $retenidas));
        foreach ($retenidas as $r) {
            activity('compras')->performedOn($r['compra'])->log("Retención de S/ {$r['monto']} al pagar {$r['compra']->numero}");
        }

        return [$movimientos, $retencion];
    }

    public function despachar(?Retencion $r): void
    {
        if ($r !== null) {
            ProcesarRetencion::dispatch($r->empresa_id, $r->id);
        }
    }
}
