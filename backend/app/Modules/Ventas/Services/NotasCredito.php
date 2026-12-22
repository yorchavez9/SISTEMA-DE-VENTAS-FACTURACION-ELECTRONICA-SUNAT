<?php

namespace App\Modules\Ventas\Services;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Baja;
use App\Models\Comprobante;
use App\Models\ComprobanteItem;
use App\Models\Serie;
use App\Models\User;
use App\Modules\Caja\Services\Tesoreria;
use App\Modules\Cuentas\Services\Cobranzas;
use App\Modules\Inventario\Services\Kardex;
use App\Modules\Saas\Support\LimitesPlan;
use App\Modules\Ventas\Jobs\EmitirComprobante;
use App\Modules\Ventas\Support\CalculadoraComprobante;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Notas de crédito sobre facturas y boletas aceptadas. El stock vuelve cuando SUNAT acepta la nota. */
final class NotasCredito
{
    public const ANULACION = '01';

    public const DESCUENTO = '04';

    public const DEVOLUCION_TOTAL = '06';

    public const DEVOLUCION_ITEMS = '07';

    /** Cat.09: los motivos que se usan aquí. */
    public const MOTIVOS = [
        self::ANULACION => 'Anulación de la operación',
        self::DEVOLUCION_TOTAL => 'Devolución total',
        self::DEVOLUCION_ITEMS => 'Devolución por ítem',
        self::DESCUENTO => 'Descuento global',
    ];

    public function __construct(
        private readonly EmpresaContext $context,
        private readonly CalculadoraComprobante $calculadora,
        private readonly Kardex $kardex,
        private readonly LimitesPlan $limites,
        private readonly Tesoreria $tesoreria,
        private readonly Cobranzas $cobranzas,
    ) {}

    /**
     * Lo que todavía se puede acreditar.
     *
     * @return array{serie: string|null, motivos: array<string, string>, saldo: string, items: list<array<string, mixed>>}
     */
    public function opciones(int $comprobanteId): array
    {
        $c = Comprobante::query()->with('items')->findOrFail($comprobanteId);
        $this->exigirAcreditable($c);
        $devueltas = $this->devueltas($c);

        return [
            'serie' => $this->serie($c)?->serie,
            'motivos' => $this->notas($c)->exists() ? array_diff_key(self::MOTIVOS, array_flip([self::ANULACION, self::DEVOLUCION_TOTAL])) : self::MOTIVOS,
            'saldo' => (string) $this->saldo($c),
            'items' => $c->items->map(fn (ComprobanteItem $i) => [
                ...$i->only(['id', 'codigo', 'descripcion', 'unidad']),
                'precio_unitario' => (string) $this->precioCobrado($i), 'icbper' => $i->factor_icbper ?? '0',
                'disponible' => (string) BigDecimal::of($i->cantidad)->minus($devueltas[$i->id] ?? 0),
            ])->values()->all(),
        ];
    }

    /** @param array{cod_motivo: string, des_motivo: string, monto?: string|null, items?: list<array{id: int, cantidad: string}>|null} $d */
    public function emitir(int $comprobanteId, array $d, User $user): Comprobante
    {
        $empresa = $this->context->require();
        $nota = DB::transaction(function () use ($comprobanteId, $d, $user, $empresa): Comprobante {
            // El bloqueo impide que dos notas simultáneas acrediten lo mismo.
            $c = Comprobante::query()->with('items')->lockForUpdate()->findOrFail($comprobanteId);
            $this->exigirAcreditable($c);
            $lineas = match ($d['cod_motivo']) {
                self::DESCUENTO => [$this->lineaDescuento($c, (string) $d['monto'], $d['des_motivo'])],
                self::DEVOLUCION_ITEMS => $this->lineasDevueltas($c, $d['items'] ?? []),
                default => $this->todas($c),
            };
            $calculo = $this->calculadora->calcular($lineas, $c->tasa_igv);
            $total = $calculo['totales']['total'];
            if ($this->saldo($c)->isLessThan($total)) {
                $this->error('monto', "La nota sería de S/ {$total} y solo quedan S/ {$this->saldo($c)} por acreditar.");
            }

            $this->limites->exigirComprobante($empresa);
            $id = $this->serie($c)?->id ?? $this->error('cod_motivo', 'La sucursal no tiene una serie de nota de crédito '
                .($c->tipo_comprobante === Comprobante::FACTURA ? 'para facturas (FC01)' : 'para boletas (BC01)').' activa y sincronizada con la API.');
            $serie = Serie::query()->lockForUpdate()->findOrFail($id);
            $serie->correlativo_actual++;
            $serie->saveQuietly();

            $nota = Comprobante::create([
                ...$c->only(['sucursal_id', 'almacen_id', 'moneda', 'tipo_cambio', 'forma_pago', 'tercero_id', 'cliente_tipo_doc', 'cliente_num_doc', 'cliente_nombre', 'cliente_direccion', 'tasa_igv']),
                ...array_intersect_key($calculo['totales'], array_flip(['gravadas', 'exoneradas', 'inafectas', 'exportacion', 'descuentos', 'isc', 'igv', 'icbper', 'total'])),
                'tipo_comprobante' => Comprobante::NOTA_CREDITO, 'afectado_id' => $c->id, 'cod_motivo' => $d['cod_motivo'], 'des_motivo' => $d['des_motivo'],
                'serie_id' => $serie->id, 'serie' => $serie->serie, 'correlativo' => $serie->correlativo_actual,
                'numero' => "{$serie->serie}-{$serie->correlativo_actual}", 'fecha_emision' => today()->toDateString(),
                'envio_modo' => $empresa->envio_diferido ? 'diferido' : 'individual', 'user_id' => $user->id,
            ]);
            $nota->items()->createMany(array_map(fn (array $l, array $x) => [...$l, ...$x], $lineas, $calculo['lineas']));
            activity('ventas')->performedOn($nota)->withProperties(['motivo' => $d['des_motivo'], 'total' => $total])->log("Nota de crédito {$nota->numero} sobre {$c->numero}");

            return $nota;
        }, 3);
        rescue(fn () => Bus::dispatch(new EmitirComprobante($empresa->id, $nota->id)));

        return $nota->refresh();
    }

    /** SUNAT aceptó la nota: vuelve la mercadería, al costo con que salió. Repetirlo no duplica. */
    public function devolverStock(Comprobante $nota): void
    {
        DB::transaction(function () use ($nota): void {
            $nota = Comprobante::query()->with('items.producto')->lockForUpdate()->findOrFail($nota->id);
            $items = $nota->items->filter(fn (ComprobanteItem $i) => $i->producto?->tipo === 'bien');
            if ($items->isEmpty() || $nota->movimientos()->exists()) {
                return;
            }
            $salidas = $nota->afectado()->firstOrFail()->movimientos()->where('tipo', 'salida')->get()->groupBy('producto_id');
            $stocks = $this->kardex->bloquear($items->map(fn ($i) => [$nota->almacen_id, $i->producto_id])->values()->all());
            foreach ($items as $i) {
                $s = $salidas[$i->producto_id] ?? collect();
                $costo = $s->isNotEmpty() && $s->every(fn ($m) => $m->costo_total !== null)
                    ? BigDecimal::of((string) $s->reduce(fn (BigDecimal $t, $m) => $t->plus($m->costo_total), BigDecimal::zero()))
                        ->dividedBy($s->reduce(fn (BigDecimal $t, $m) => $t->plus($m->cantidad), BigDecimal::zero()), 6, RoundingMode::HalfUp)
                    : null;
                $this->kardex->mover($stocks["{$nota->almacen_id}-{$i->producto_id}"], BigDecimal::of($i->cantidad), 'nota_credito', $nota, $nota->user_id, $costo);
            }
        }, 3);
    }

    /** Dinero que corresponde devolver al cliente: hasta el total de la nota, sin pasar de lo que se le cobró. */
    public function porDevolver(Comprobante $nota): BigDecimal
    {
        $cero = BigDecimal::zero()->toScale(2);
        if ($nota->estado !== 'emitido' || $nota->sunat_estado !== Comprobante::ACEPTADO || $this->tesoreria->tieneCobros($nota)) {
            return $cero;
        }
        // Al crédito, la nota reduce primero la deuda; solo se devuelve lo que el cliente haya pagado de más.
        $aFavor = BigDecimal::max($this->cobranzas->saldo($nota->afectado()->firstOrFail())->negated(), $cero);

        return BigDecimal::min($aFavor, $nota->total)->toScale(2);
    }

    public function devolverDinero(int $notaId, string $metodo, ?string $referencia, User $user): void
    {
        $afectado = Comprobante::query()->where('tipo_comprobante', Comprobante::NOTA_CREDITO)->findOrFail($notaId)->afectado_id;
        DB::transaction(function () use ($afectado, $notaId, $metodo, $referencia, $user): void {
            Comprobante::query()->lockForUpdate()->findOrFail($afectado); // una devolución a la vez por venta
            $nota = Comprobante::findOrFail($notaId);
            $monto = $this->porDevolver($nota);
            abort_unless($monto->isPositive(), 422, 'Esta nota no tiene dinero por devolver.');
            $this->tesoreria->registrarDevolucion($nota, $metodo, $monto, $referencia, $user);
        }, 3);
    }

    private function exigirAcreditable(Comprobante $c): void
    {
        abort_unless(in_array($c->tipo_comprobante, [Comprobante::FACTURA, Comprobante::BOLETA], true) && $c->estado === 'emitido'
            && $c->sunat_estado === Comprobante::ACEPTADO, 422, 'La nota de crédito solo se emite sobre una factura o boleta aceptada por SUNAT.');
        abort_if($c->bajas()->whereIn('estado', Baja::EN_CURSO)->exists(), 422, 'Este comprobante tiene una baja en proceso.');
        abort_if($c->aplicaciones()->whereHas('comprobante', fn ($q) => $q->where('estado', 'emitido'))->exists(), 422,
            'Este anticipo ya se descontó en una venta: anule antes esa venta.');
    }

    /** Todas las que cuentan, incluso las que SUNAT aún no acepta. Una rechazada deja de contar al anularla. */
    private function notas(Comprobante $c)
    {
        return $c->notasCredito()->where('estado', 'emitido');
    }

    private function saldo(Comprobante $c): BigDecimal
    {
        return BigDecimal::of($c->total)->minus((string) $this->notas($c)->sum('total'))->toScale(2, RoundingMode::HalfUp);
    }

    /** @return array<int, string> cantidad ya devuelta por línea del comprobante */
    private function devueltas(Comprobante $c): array
    {
        return ComprobanteItem::query()->whereIn('comprobante_id', $this->notas($c)->select('id'))->whereNotNull('afectado_item_id')->get()
            ->groupBy('afectado_item_id')->map(fn ($g) => (string) $g->reduce(fn (BigDecimal $s, $i) => $s->plus($i->cantidad), BigDecimal::zero()))->all();
    }

    /** La primera serie de notas de la sucursal para ese tipo: FC… para facturas y BC… para boletas. */
    private function serie(Comprobante $c): ?Serie
    {
        return Serie::query()->where('sucursal_id', $c->sucursal_id)->where('tipo_comprobante', Comprobante::NOTA_CREDITO)
            ->where('serie', 'like', ($c->tipo_comprobante === Comprobante::FACTURA ? 'F' : 'B').'%')
            ->where('activo', true)->whereNotNull('api_serie_id')->orderBy('id')->first();
    }

    /** Lo que pagó por unidad, ya con su descuento y sin ICBPER. */
    private function precioCobrado(ComprobanteItem $i): BigDecimal
    {
        return BigDecimal::of($i->total)->minus($i->icbper)->dividedBy($i->cantidad, 6, RoundingMode::HalfUp);
    }

    /** @return list<array<string, mixed>> */
    private function todas(Comprobante $c): array
    {
        if ($this->notas($c)->exists()) {
            $this->error('cod_motivo', 'Ya tiene otra nota de crédito: use la devolución por ítem para lo que queda.');
        }

        return $c->items->map(fn (ComprobanteItem $i) => $this->linea($i, $i->cantidad))->values()->all();
    }

    /**
     * @param  list<array{id: int, cantidad: string}>  $pedidos
     * @return list<array<string, mixed>>
     */
    private function lineasDevueltas(Comprobante $c, array $pedidos): array
    {
        $devueltas = $this->devueltas($c);
        $lineas = [];
        foreach ($pedidos as $n => $p) {
            $i = $c->items->firstWhere('id', $p['id']) ?? $this->error("items.{$n}.id", 'Ese producto no es de este comprobante.');
            $disponible = BigDecimal::of($i->cantidad)->minus($devueltas[$i->id] ?? 0);
            $cantidad = BigDecimal::of((string) $p['cantidad']);
            if ($cantidad->isGreaterThan($disponible)) {
                $this->error("items.{$n}.cantidad", 'Solo se pueden devolver '.Kardex::legible($disponible).'.');
            }
            if ($i->factor_icbper !== null && ! $cantidad->isEqualTo($cantidad->toScale(0, RoundingMode::Down))) {
                $this->error("items.{$n}.cantidad", 'Las bolsas se devuelven por unidades enteras.');
            }
            $lineas[] = $this->linea($i, (string) $cantidad);
        }

        return $lineas;
    }

    /** @return array<string, mixed> */
    private function linea(ComprobanteItem $i, string $cantidad): array
    {
        return [
            ...$i->only(['producto_id', 'codigo', 'cod_producto_sunat', 'descripcion', 'unidad', 'tip_afe_igv', 'tip_sis_isc', 'porcentaje_isc', 'factor_icbper']),
            'cantidad' => $cantidad, 'precio_unitario' => (string) $this->precioCobrado($i), 'descuento' => '0', 'afectado_item_id' => $i->id,
        ];
    }

    /** @return array<string, mixed> */
    private function lineaDescuento(Comprobante $c, string $monto, string $motivo): array
    {
        if ($c->items->pluck('tip_afe_igv')->unique()->count() > 1 || $c->items->contains(fn ($i) => $i->tip_sis_isc !== null)) {
            $this->error('cod_motivo', 'No se puede acreditar un descuento global si hay productos con impuestos distintos o con ISC.');
        }

        return [
            'producto_id' => null, 'codigo' => 'DSCTO', 'cod_producto_sunat' => null, 'descripcion' => $motivo, 'unidad' => 'NIU', 'cantidad' => '1',
            'precio_unitario' => $monto, 'descuento' => '0', 'tip_afe_igv' => $c->items->first()->tip_afe_igv,
            'tip_sis_isc' => null, 'porcentaje_isc' => null, 'factor_icbper' => null, 'afectado_item_id' => null,
        ];
    }

    private function error(string $campo, string $mensaje): never
    {
        throw ValidationException::withMessages([$campo => $mensaje]);
    }
}
