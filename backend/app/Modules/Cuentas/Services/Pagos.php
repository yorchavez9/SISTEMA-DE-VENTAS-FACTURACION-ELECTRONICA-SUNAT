<?php

namespace App\Modules\Cuentas\Services;

use App\Core\Tenancy\EmpresaContext;
use App\Models\CajaMovimiento;
use App\Models\Compra;
use App\Models\EmpresaIntegracion;
use App\Models\Retencion;
use App\Models\Serie;
use App\Models\TasaTributaria;
use App\Models\Tercero;
use App\Models\User;
use App\Modules\Caja\Services\Tesoreria;
use App\Modules\Cuentas\Jobs\ProcesarRetencion;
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
                + (select coalesce(sum(r.monto), 0) from retenciones r where r.compra_id = compras.id and r.sunat_estado <> ?) as pagado", [Retencion::ANULADO]);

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
        $retenido = (string) $c->retenciones()->where('sunat_estado', '<>', Retencion::ANULADO)->sum('monto');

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
     * Registra el pago dentro de la transacción de quien llama. Después de confirmarla, llame a despachar().
     *
     * @return array{0: CajaMovimiento, 1: Retencion|null}
     */
    public function aplicar(Compra $c, string $metodo, BigDecimal $importe, ?string $referencia, User $user, string $campo, ?string $exclusion): array
    {
        $tasa = $exclusion === null ? $this->tasaRetencion($c) : null;
        if ($exclusion !== null) {
            activity('compras')->performedOn($c)->withProperties(['motivo' => $exclusion])
                ->log("Pago de {$c->numero} sin retención: ".self::EXCLUSIONES[$exclusion]);
        }
        if ($tasa === null) {
            return [$this->tesoreria->registrarPago($c, $metodo, $importe, $referencia, $user, $campo), null];
        }

        $serie = $this->serieRetencion($c, $campo);
        $monto = $importe->multipliedBy((string) $tasa->porcentaje)->dividedBy(100, 2, RoundingMode::HalfUp);
        $movimiento = $this->tesoreria->registrarPago($c, $metodo, $importe->minus($monto), $referencia, $user, $campo);
        $retencion = $c->retenciones()->create([
            'caja_movimiento_id' => $movimiento->id, 'serie_id' => $serie->id, 'serie' => $serie->serie, 'fecha_emision' => today(),
            'importe' => (string) $importe, 'porcentaje' => (string) $tasa->porcentaje, 'monto' => (string) $monto,
            'sunat_estado' => Retencion::POR_ENVIAR, 'user_id' => $user->id,
        ]);
        activity('compras')->performedOn($c)->log("Retención de S/ {$monto} al pagar {$c->numero}");

        return [$movimiento, $retencion];
    }

    public function despachar(?Retencion $r): void
    {
        if ($r !== null) {
            ProcesarRetencion::dispatch($r->empresa_id, $r->id);
        }
    }

    private function serieRetencion(Compra $c, string $campo): Serie
    {
        if (! EmpresaIntegracion::query()->first()?->estaVerificada()) {
            throw ValidationException::withMessages([$campo => 'Este pago lleva retención: conecte la API de facturación en Configuración > Facturación electrónica.']);
        }
        $sucursal = $c->almacen()->value('sucursal_id');
        $serie = Serie::query()->where('tipo_comprobante', TipoSerie::Retencion->value)->where('activo', true)->whereNotNull('api_serie_id')
            ->orderByRaw('case when sucursal_id = ? then 0 else 1 end', [$sucursal])->orderBy('id')->first();
        if ($serie === null) {
            throw ValidationException::withMessages([$campo => 'Este pago lleva retención: cree y sincronice una serie de comprobante de retención (R001) en Sucursales y series.']);
        }

        return $serie;
    }
}
