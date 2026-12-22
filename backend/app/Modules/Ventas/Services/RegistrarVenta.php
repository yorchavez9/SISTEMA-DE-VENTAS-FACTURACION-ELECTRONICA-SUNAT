<?php

namespace App\Modules\Ventas\Services;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Comprobante;
use App\Models\Cotizacion;
use App\Models\Empresa;
use App\Models\EmpresaIntegracion;
use App\Models\Guia;
use App\Models\MovimientoInventario;
use App\Models\Serie;
use App\Models\User;
use App\Modules\Caja\Services\Tesoreria;
use App\Modules\Cuentas\Services\Cobranzas;
use App\Modules\Inventario\Services\Kardex;
use App\Modules\Saas\Support\LimitesPlan;
use App\Modules\Ventas\Jobs\EmitirComprobante;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Guarda la venta (número, importes y salida de stock) en una transacción; el envío a SUNAT va después, en cola. */
final class RegistrarVenta
{
    public function __construct(
        private readonly EmpresaContext $context,
        private readonly PreparadorVenta $preparador,
        private readonly Kardex $kardex,
        private readonly LimitesPlan $limites,
        private readonly EmisorSunat $emisor,
        private readonly Tesoreria $tesoreria,
        private readonly Cobranzas $cobranzas,
        private readonly Anticipos $anticipos,
        private readonly RegistroInterno $registro,
    ) {}

    /**
     * @param  array<string, mixed>  $entrada
     * @param  bool  $interna  true = nota de venta: mueve stock y caja, pero no va a SUNAT
     */
    public function emitir(array $entrada, User $user, bool $interna = false): Comprobante
    {
        $empresa = $this->context->require();
        $venta = $this->preparador->preparar($entrada, $user, interna: $interna);
        if (! $interna) {
            $this->exigirEmisionElectronica($venta['serie']);
        }

        // Con la caja abierta, toda venta al contado se registra en ella; si no, el arqueo no cuadraría.
        if ($turno = $this->tesoreria->turnoAbierto($user)) {
            if ($venta['pagos'] === null) {
                throw ValidationException::withMessages(['pagos' => 'Indique cómo se cobró la venta.']);
            }
            if ($venta['pagos'] !== [] && $turno->caja()->value('sucursal_id') !== $venta['cabecera']['sucursal_id']) {
                throw ValidationException::withMessages([$interna ? 'almacen_id' : 'serie_id' => ($interna ? 'El almacén' : 'La serie').' debe ser de la misma sucursal que su caja abierta.']);
            }
        }

        $comprobante = DB::transaction(function () use ($empresa, $venta, $user, $interna): Comprobante {
            if (! $interna) {
                $this->limites->exigirComprobante($empresa);
            }
            $this->exigirCredito($venta, null, $user);
            if ($cotizacionId = $venta['cabecera']['cotizacion_id'] ?? null) {
                // Dos cajeros no pueden facturar la misma cotización.
                $cotizacion = Cotizacion::query()->lockForUpdate()->findOrFail($cotizacionId);
                abort_if(($impedimento = $cotizacion->impedimento()) !== null, 422, (string) $impedimento);
                $cotizacion->update(['estado' => 'aceptada']); // el cliente la aceptó: se vende
            }

            $c = Comprobante::create([
                ...$venta['cabecera'], ...($interna ? $this->numerarNotaVenta($empresa) : $this->numerar($venta['serie'])), 'fecha_emision' => today()->toDateString(),
                'user_id' => $user->id,
            ]);
            $c->items()->createMany($venta['items']);
            $c->cuotas()->createMany($venta['cuotas']);
            $this->aplicarAnticipos($c, $venta);
            $this->declararGuias($c, $venta['guias'] ?? []);
            $this->ajustarStock($c, $venta, 'venta', $user->id);
            $this->tesoreria->ajustarCobro($c, $venta['pagos'] ?? [], 'venta', $user);

            return $c;
        }, 3);

        // La venta ya está guardada: si la cola falla no se devuelve error (se repetiría la venta); lo retoma ventas:pendientes.
        if (! $interna) {
            rescue(fn () => Bus::dispatch(new EmitirComprobante($empresa->id, $comprobante->id)));
        } else {
            rescue(fn () => $this->registro->notaVenta($comprobante));
        }
        if ($comprobante->cotizacion_id !== null) {
            rescue(fn () => $this->registro->estadoCotizacion(Cotizacion::query()->findOrFail($comprobante->cotizacion_id)));
        }

        return $comprobante->refresh();
    }

    /**
     * La nota de venta pasa a ser la boleta o factura. Es la misma venta: el stock y el cobro ya registrados no se tocan.
     *
     * @param  array<string, mixed>  $entrada
     */
    public function convertir(int $id, array $entrada): Comprobante
    {
        $empresa = $this->context->require();
        $c = DB::transaction(function () use ($id, $entrada, $empresa): array {
            $c = Comprobante::query()->lockForUpdate()->findOrFail($id);
            abort_unless($c->tipo_comprobante === Comprobante::NOTA_VENTA && $c->estado === 'emitido', 422, 'Solo se convierte una nota de venta vigente.');
            $datos = $this->preparador->convertir($c, $entrada);
            $this->exigirEmisionElectronica($datos['serie']);
            $this->limites->exigirComprobante($empresa);
            $antes = $c->numero;
            $c->update([
                ...$datos['cabecera'], ...$this->numerar($datos['serie']),
                'fecha_emision' => today()->toDateString(), 'sunat_estado' => Comprobante::POR_ENVIAR,
            ]);
            activity('ventas')->performedOn($c)->log("Nota de venta {$antes} convertida en {$c->numero}");

            return [$c, $antes];
        }, 3);
        [$c, $antes] = $c;
        rescue(fn () => Bus::dispatch(new EmitirComprobante($empresa->id, $c->id)));
        rescue(fn () => $this->registro->notaVentaConvertida($c->refresh(), $antes));

        return $c->refresh();
    }

    private function exigirEmisionElectronica(Serie $serie): void
    {
        abort_unless((bool) EmpresaIntegracion::query()->first()?->estaVerificada(), 422,
            'Conecte la API de facturación en Configuración > Facturación electrónica antes de emitir.');
        if ($serie->api_serie_id === null) {
            throw ValidationException::withMessages(['serie_id' => 'La serie no está sincronizada con la API. Sincronícela en Sucursales y series.']);
        }
    }

    /**
     * El bloqueo de la serie garantiza números consecutivos y sin repetir.
     *
     * @return array<string, mixed>
     */
    private function numerar(Serie $serie): array
    {
        $serie = Serie::query()->lockForUpdate()->findOrFail($serie->id);
        $serie->correlativo_actual++;
        $serie->saveQuietly();

        return [
            'serie_id' => $serie->id, 'serie' => $serie->serie, 'correlativo' => $serie->correlativo_actual,
            'numero' => "{$serie->serie}-{$serie->correlativo_actual}",
        ];
    }

    /** @return array<string, mixed> */
    private function numerarNotaVenta(Empresa $empresa): array
    {
        Empresa::query()->lockForUpdate()->findOrFail($empresa->id);
        $n = (int) Comprobante::query()->max('nota_venta') + 1; // cuenta también las ya convertidas

        return [
            'serie_id' => null, 'serie' => Comprobante::NOTA_VENTA, 'correlativo' => $n, 'numero' => "NV-{$n}", 'nota_venta' => $n,
            'sunat_estado' => Comprobante::INTERNO,
        ];
    }

    /**
     * Reemplaza cliente, productos y pago de uno que SUNAT no aceptó. Conserva número, fecha, serie y almacén.
     *
     * @param  array<string, mixed>  $entrada
     */
    public function corregir(int $id, array $entrada, User $user): Comprobante
    {
        $previo = Comprobante::findOrFail($id);
        $this->exigirCorregible($previo);
        // La moneda no cambia al corregir, y el tipo de cambio es el de la emisión: lo ya cobrado conserva su valor.
        $venta = $this->preparador->preparar([...$entrada, 'serie_id' => $previo->serie_id, 'almacen_id' => $previo->almacen_id, 'envio_modo' => null, 'cotizacion_id' => null,
            'moneda' => $previo->moneda], $user, exceptoVenta: $previo->id, tipoCambio: $previo->tipo_cambio);

        $porCobrar = $this->tesoreria->tieneCobros($previo) || ($previo->forma_pago === 'credito' && $this->tesoreria->turnoAbierto($user) !== null);
        if ($venta['pagos'] === null && $porCobrar) {
            throw ValidationException::withMessages(['pagos' => 'Indique cómo se cobró la venta.']);
        }

        $c = DB::transaction(function () use ($id, $venta, $user): Comprobante {
            $c = Comprobante::query()->lockForUpdate()->findOrFail($id);
            $this->exigirCorregible($c);
            $antes = $c->only(['cliente_num_doc', 'total']);
            $this->exigirCredito($venta, $c->id, $user);
            // Si sigue al crédito, lo que el cliente ya pagó se conserva.
            $sigueAlCredito = $c->forma_pago === 'credito' && $venta['cabecera']['forma_pago'] === 'credito';
            if ($sigueAlCredito && $this->tesoreria->totalCobrado($c)->isGreaterThan($this->porCobrar($venta))) {
                throw ValidationException::withMessages(['cuotas' => 'El cliente ya pagó más que el nuevo total. Anule la venta y emita otra.']);
            }
            $c->update([
                ...$venta['cabecera'],
                // Al corregir, la API reenvía el comprobante por separado, aunque antes fuera en un resumen.
                'envio_modo' => $c->envio_modo === 'resumen' && $c->api_id !== null ? 'individual' : $c->envio_modo,
                'resumen_id' => null, 'sunat_estado' => Comprobante::POR_ENVIAR, 'sunat_codigo' => null, 'sunat_mensaje' => null,
                'sunat_notas' => null, 'hash_cpe' => null, 'api_total' => null, 'envio_error' => null,
            ]);
            $c->items()->delete();
            $c->cuotas()->delete();
            $c->items()->createMany($venta['items']);
            $c->cuotas()->createMany($venta['cuotas']);
            $c->anticiposAplicados()->delete();
            $this->aplicarAnticipos($c, $venta);
            $this->ajustarStock($c, $venta, 'correccion_venta', $user->id);
            if (! $sigueAlCredito) {
                $this->tesoreria->ajustarCobro($c, $venta['pagos'] ?? [], 'correccion', $user);
            }
            activity('ventas')->performedOn($c)->withProperties(['antes' => $antes, 'ahora' => $c->only(array_keys($antes))])->log("Corrección de {$c->numero}");

            return $c;
        }, 3);
        rescue(fn () => Bus::dispatch(new EmitirComprobante($c->empresa_id, $c->id)));

        return $c->refresh();
    }

    /** Solo para comprobantes que SUNAT no aceptó: los aceptados necesitan nota de crédito o baja. Devuelve el stock y lo cobrado. */
    public function anular(int $id, User $user): Comprobante
    {
        $previo = Comprobante::findOrFail($id);
        $this->exigirAnulable($previo);
        $this->tesoreria->exigirDevolucionPosible($previo, $user);
        if ($previo->api_id !== null) {
            $this->emisor->retirar($previo);
        }

        $c = DB::transaction(function () use ($id, $user): Comprobante {
            $c = Comprobante::query()->lockForUpdate()->findOrFail($id);
            $this->exigirAnulable($c);
            $this->ajustarStock($c, ['items' => [], 'controla_stock' => []], 'anulacion_venta', $user->id);
            $this->tesoreria->ajustarCobro($c, [], 'anulacion', $user);
            $c->update(['estado' => 'anulado', 'sunat_estado' => Comprobante::ANULADO, 'resumen_id' => null]);
            $this->liberarGuias($c);
            activity('ventas')->performedOn($c)->log("Anulación de {$c->numero}".($c->tipo_comprobante === Comprobante::NOTA_VENTA ? '' : ' (no aceptado por SUNAT)'));

            return $c;
        }, 3);
        $this->reflejarPagos($c);

        return $c;
    }

    /** Lo cobrado por una nota de venta también se lleva en la API. */
    private function reflejarPagos(Comprobante $c): void
    {
        if ($c->tipo_comprobante === Comprobante::NOTA_VENTA) {
            rescue(fn () => $this->registro->notaVenta($c));
        }
    }

    /** SUNAT aceptó la baja: devuelve el stock. El dinero lo devuelve después un cajero, porque sale de su turno. */
    public function anularAceptado(int $id, ?int $userId): void
    {
        DB::transaction(function () use ($id, $userId): void {
            $c = Comprobante::query()->lockForUpdate()->findOrFail($id);
            if ($c->estado === 'anulado') {
                return;
            }
            $this->ajustarStock($c, ['items' => [], 'controla_stock' => []], 'anulacion_venta', $userId);
            $c->update(['estado' => 'anulado', 'sunat_estado' => Comprobante::ANULADO]);
            $this->liberarGuias($c);
            activity('ventas')->performedOn($c)->log("Baja de {$c->numero} aceptada por SUNAT");
        }, 3);
    }

    /** Registra en la caja del usuario la devolución de lo cobrado por una venta ya anulada. */
    public function devolverCobro(int $id, User $user): void
    {
        DB::transaction(function () use ($id, $user): void {
            $c = Comprobante::query()->lockForUpdate()->findOrFail($id);
            abort_unless($c->estado === 'anulado' && $this->tesoreria->tieneCobros($c), 422, 'Esta venta no tiene dinero por devolver.');
            $this->tesoreria->ajustarCobro($c, [], 'anulacion', $user);
        }, 3);
        $this->reflejarPagos(Comprobante::query()->findOrFail($id));
    }

    /** @param array<string, mixed> $venta */
    private function exigirCredito(array $venta, ?int $comprobanteId, User $user): void
    {
        if ($venta['cabecera']['forma_pago'] === 'credito') {
            // El límite de crédito está en soles.
            $tc = $venta['cabecera']['tipo_cambio'] ?? null;
            $nueva = $tc === null ? $this->porCobrar($venta) : $this->porCobrar($venta)->multipliedBy($tc)->toScale(2, RoundingMode::HalfUp);
            $this->cobranzas->exigirCredito($venta['cabecera']['tercero_id'], (string) $nueva, $comprobanteId, $user);
        }
    }

    /** @param array<string, mixed> $venta */
    private function porCobrar(array $venta): BigDecimal
    {
        return array_reduce($venta['cuotas'], fn (BigDecimal $s, array $q) => $s->plus($q['monto']), BigDecimal::zero());
    }

    /**
     * Vuelve a comprobar el saldo con los anticipos bloqueados: dos ventas no aplican el mismo saldo.
     *
     * @param  array<string, mixed>  $venta
     */
    private function declararGuias(Comprobante $c, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $guias = Guia::query()->lockForUpdate()->whereIn('id', $ids)->get()->keyBy('id');
        foreach ($ids as $n => $id) {
            $g = $guias[$id] ?? null;
            if ($g === null || $g->comprobante_id !== null || $g->cod_traslado !== Guia::VENTA || $g->tercero_id !== $c->tercero_id
                || ! in_array($g->sunat_estado, [Guia::ENVIADO, Guia::ACEPTADO], true) || $g->correlativo === null) {
                throw ValidationException::withMessages(["guias.{$n}" => 'La guía '.($g?->numero ?? $id).' no se puede declarar: debe ser de este cliente, por venta, sin otra venta y ya enviada a SUNAT.']);
            }
        }
        Guia::query()->whereIn('id', $ids)->update(['comprobante_id' => $c->id, 'en_factura' => true]);
    }

    /** Las guías que declaraba una factura anulada quedan libres para otra. */
    private function liberarGuias(Comprobante $c): void
    {
        Guia::query()->where('comprobante_id', $c->id)->where('en_factura', true)->update(['comprobante_id' => null, 'en_factura' => false]);
    }

    /**
     * @param  array<string, mixed>  $venta
     */
    private function aplicarAnticipos(Comprobante $c, array $venta): void
    {
        if ($venta['anticipos'] === []) {
            return;
        }
        $pedidos = array_map(fn (array $a) => ['comprobante_id' => $a['anticipo_id'], 'monto' => $a['monto']], $venta['anticipos']);
        $aplicados = $this->anticipos->validar($pedidos, $c->tipo_comprobante, $c->tercero_id, $c->id, bloquear: true);
        $c->anticiposAplicados()->createMany(array_map(fn (array $a) => ['anticipo_id' => $a['anticipo_id'], 'monto' => $a['monto']], $aplicados));
    }

    private function exigirCorregible(Comprobante $c): void
    {
        abort_if(in_array($c->tipo_comprobante, [Comprobante::NOTA_CREDITO, Comprobante::NOTA_DEBITO], true), 422, 'Una nota no se corrige: anúlela y emita otra.');
        abort_unless($c->estado === 'emitido' && in_array($c->sunat_estado, [Comprobante::ERROR, Comprobante::RECHAZADO], true), 422,
            'Solo se corrige un comprobante con error o rechazado por SUNAT.');
    }

    private function exigirAnulable(Comprobante $c): void
    {
        $boletaPendiente = $c->sunat_estado === Comprobante::PENDIENTE
            && ResumenBoletas::pendientes(Comprobante::query())->whereKey($c->id)->exists();
        abort_unless($c->estado === 'emitido' && ($boletaPendiente || in_array($c->sunat_estado, [Comprobante::INTERNO, Comprobante::ERROR, Comprobante::RECHAZADO], true)), 422,
            'Solo se puede anular aquí un comprobante con error, rechazado o una boleta aún sin enviar.');
    }

    /**
     * Mueve la diferencia entre lo que ya salió por este comprobante y lo que debe salir ahora.
     *
     * @param  array{items: list<array<string, mixed>>, controla_stock: list<bool>}  $venta
     */
    private function ajustarStock(Comprobante $c, array $venta, string $motivo, ?int $userId): void
    {
        /** @var array<int, array{indice: int|null, sale: BigDecimal, costo: BigDecimal|null}> $cambios por producto */
        $cambios = [];
        foreach ($c->movimientos()->get()->groupBy('producto_id') as $producto => $movimientos) {
            $neto = fn (string $campo) => $movimientos->reduce(fn (BigDecimal $s, MovimientoInventario $m) => $m->tipo === 'salida'
                ? $s->plus($m->{$campo}) : $s->minus($m->{$campo}), BigDecimal::zero());
            $salio = $neto('cantidad');
            $conCosto = $salio->isPositive() && $movimientos->every(fn (MovimientoInventario $m) => $m->costo_total !== null);
            $cambios[$producto] = [
                'indice' => null, 'sale' => $salio->negated(),
                'costo' => $conCosto ? $neto('costo_total')->dividedBy($salio, 6, RoundingMode::HalfUp) : null, // vuelve al costo con que salió
            ];
        }
        foreach ($venta['items'] as $i => $item) {
            if ($venta['controla_stock'][$i]) {
                $previo = $cambios[$item['producto_id']] ?? ['sale' => BigDecimal::zero(), 'costo' => null];
                $cambios[$item['producto_id']] = ['indice' => $i, 'sale' => $previo['sale']->plus($item['cantidad']), 'costo' => $previo['costo']];
            }
        }
        $cambios = array_filter($cambios, fn (array $x) => ! $x['sale']->isZero());
        $stocks = $this->kardex->bloquear(array_map(fn (int $p) => [$c->almacen_id, $p], array_keys($cambios)));

        $errores = [];
        foreach ($cambios as $producto => $x) {
            $hay = BigDecimal::of($stocks["{$c->almacen_id}-{$producto}"]->cantidad);
            if ($hay->isLessThan($x['sale'])) {
                $errores["items.{$x['indice']}.cantidad"] = 'Stock insuficiente: hay '.Kardex::legible($hay).'.';
            }
        }
        if ($errores !== []) {
            throw ValidationException::withMessages($errores);
        }
        foreach ($cambios as $producto => $x) {
            $this->kardex->mover($stocks["{$c->almacen_id}-{$producto}"], $x['sale']->negated(), $motivo, $c, $userId,
                $x['sale']->isNegative() ? $x['costo'] : null);
        }
    }
}
