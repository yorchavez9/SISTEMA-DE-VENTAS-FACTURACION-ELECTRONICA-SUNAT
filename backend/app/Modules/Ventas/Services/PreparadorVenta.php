<?php

namespace App\Modules\Ventas\Services;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Almacen;
use App\Models\CajaMovimiento;
use App\Models\Comprobante;
use App\Models\Cotizacion;
use App\Models\EmpresaIntegracion;
use App\Models\Producto;
use App\Models\Serie;
use App\Models\TasaTributaria;
use App\Models\Tercero;
use App\Models\TipoCambio;
use App\Models\User;
use App\Modules\Organizacion\Support\AlmacenesPermitidos;
use App\Modules\Ventas\Support\CalculadoraComprobante;
use App\Modules\Ventas\Support\RepartidorDescuento;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** Valida una venta y calcula sus importes. No guarda nada: lo usan la vista previa y la emisión. */
final class PreparadorVenta
{
    private const CONSUMIDOR_FINAL = ['cliente_tipo_doc' => '0', 'cliente_num_doc' => '99999999', 'cliente_nombre' => 'CONSUMIDOR FINAL', 'cliente_direccion' => null];

    public function __construct(private readonly EmpresaContext $context, private readonly CalculadoraComprobante $calculadora, private readonly RepartidorDescuento $repartidor, private readonly Anticipos $anticipos, private readonly AlmacenesPermitidos $almacenes) {}

    /** Tasa que aplicará la API al emitir. */
    public function tasaIgv(): string
    {
        return (string) (EmpresaIntegracion::query()->value('tasa_igv_vigente') ?? $this->context->require()->igv_rate_override ?? 18);
    }

    /**
     * @param  array<string, mixed>  $entrada
     * @param  bool  $completa  false en la vista previa: aún pueden faltar cliente y cuotas
     * @param  bool  $interna  nota de venta: sin serie, al contado y sin las reglas de SUNAT
     * @param  int|null  $exceptoVenta  al corregir: la propia venta, cuyos anticipos aplicados no cuentan como usados
     * @return array{serie: Serie|null, cabecera: array<string, mixed>, items: list<array<string, mixed>>, cuotas: list<array<string, mixed>>, pagos: list<array{metodo: string, monto: string, referencia: string|null}>|null, controla_stock: list<bool>, anticipos: list<array{anticipo_id: int, monto: string}>}
     */
    /** @param  string|null  $tipoCambio  el de una venta que se corrige: conserva el de su emisión */
    public function preparar(array $entrada, User $user, bool $completa = true, bool $interna = false, ?int $exceptoVenta = null, ?string $tipoCambio = null): array
    {
        $d = $this->validar($entrada, $interna);
        $serie = $interna ? null : Serie::query()->findOrFail($d['serie_id']);
        $tipo = $serie?->tipo_comprobante->value ?? Comprobante::NOTA_VENTA;
        $factura = $tipo === Comprobante::FACTURA;
        if ($factura && $this->context->require()->tax_regime === 'rus') {
            $this->error('serie_id', 'El Nuevo RUS no emite facturas.');
        }
        $this->almacenes->exigir($user, (int) $d['almacen_id']);
        $sucursalId = Almacen::query()->whereKey($d['almacen_id'])->value('sucursal_id');
        if ($serie !== null && $sucursalId !== $serie->sucursal_id) {
            $this->error('almacen_id', 'El almacén debe ser de la misma sucursal que la serie.');
        }

        $cotizacion = isset($d['cotizacion_id']) ? Cotizacion::query()->with(['items', 'comprobante'])->findOrFail($d['cotizacion_id']) : null;
        if ($impedimento = $cotizacion?->impedimento()) {
            $this->error('cotizacion_id', $impedimento);
        }

        $tc = $this->tipoCambio($d, $tipoCambio);
        [$productos, $items, $t, $tasa] = $this->lineas($d, $user, $cotizacion, $tc);
        $enSoles = fn (string|BigDecimal $n) => $tc === null ? BigDecimal::of((string) $n) : BigDecimal::of((string) $n)->multipliedBy($tc)->toScale(2, RoundingMode::HalfUp);

        $exportacion = $this->exportacion($productos, $factura);
        // Detracción y percepción son del IGV de operaciones internas: no alcanzan a la exportación.
        $detraccion = $factura && ! $exportacion ? $this->detraccion($productos, $enSoles($t['total']), $completa) : null;
        $percepcion = $factura && ! $exportacion ? $this->percepcion($productos, $items, $d['tercero_id'] ?? null, $detraccion) : null;
        if (! $factura && $this->context->require()->es_agente_percepcion && $productos->contains('sujeto_percepcion', true)) {
            // La percepción se emite con la factura o, al crédito, con el comprobante 40 de cada cobro de una factura.
            $this->error('items', 'Hay productos sujetos a percepción: por ahora solo se venden con factura.');
        }
        if ($percepcion && ($d['forma_pago'] ?? null) === 'credito') {
            // Al crédito no va en la factura: se percibe en cada cobro con un comprobante 40, y la API la calcula sobre todo lo cobrado.
            if (BigDecimal::of($percepcion['base'])->isLessThan($t['total'])) {
                $this->error('items', 'Al crédito, la percepción se cobra en cada cuota sobre todo lo cobrado: emita los productos que no están sujetos a percepción en otra factura.');
            }
            // La API calcula lo percibido sobre el total de la factura: se cobra completa en un solo pago (decisión del negocio).
            if (count($d['cuotas'] ?? []) > 1) {
                $this->error('cuotas', 'La factura al crédito con percepción tiene una sola cuota: se cobra completa en un solo pago.');
            }
            $percepcion['en_cobro'] = true;
        }
        $esAnticipo = (bool) ($d['es_anticipo'] ?? false);
        if ($tc !== null) {
            $this->exigirSoloSoles($d, $productos, $detraccion, $percepcion, $esAnticipo, $cotizacion);
        }
        if ($esAnticipo) {
            if ($productos->contains(fn (Producto $p) => $p->tipo !== 'servicio' || $p->tip_afe_igv !== '10' || $p->tip_sis_isc !== null)) {
                $this->error('items', 'Un comprobante de anticipo lleva el servicio o concepto del pago adelantado, gravado con IGV: no productos que muevan stock.');
            }
            if ($detraccion || $percepcion || $exportacion) {
                $this->error('es_anticipo', 'Por ahora un anticipo no lleva detracción, percepción ni exportación.');
            }
            if (($d['forma_pago'] ?? null) === 'credito') {
                $this->error('forma_pago', 'Un anticipo es dinero ya recibido: se emite al contado.');
            }
            if ($completa && ! isset($d['tercero_id'])) {
                $this->error('tercero_id', 'Indique el cliente: el anticipo se le descontará en la venta final.');
            }
        }
        $anticipos = [];
        if (($d['anticipos'] ?? []) !== []) {
            if ($esAnticipo) {
                $this->error('anticipos', 'Un anticipo no aplica otros anticipos.');
            }
            if ($detraccion || $percepcion || $exportacion) {
                $this->error('anticipos', 'Por ahora los anticipos no se aplican en ventas con detracción, percepción o exportación.');
            }
            if (array_filter($items, fn (array $i) => $i['tip_afe_igv'] !== '10' || $i['tip_sis_isc'] !== null) !== []) {
                $this->error('anticipos', 'Por ahora los anticipos solo se aplican en ventas gravadas con IGV y sin ISC.');
            }
            if (! isset($d['tercero_id'])) {
                $this->error('tercero_id', 'Indique el cliente del anticipo.');
            }
            $anticipos = $this->anticipos->validar($d['anticipos'], $tipo, (int) $d['tercero_id'], $exceptoVenta);
            $t = $this->descontarAnticipos($t, $anticipos, $tasa);
        }
        $guias = array_values(array_map('intval', $d['guias'] ?? []));
        if ($guias !== [] && ! $factura) {
            $this->error('guias', 'Solo una factura declara guías de remisión.');
        }
        $cabecera = [
            ...$this->importes($t), 'anticipos' => $t['anticipos'] ?? '0.00', 'es_anticipo' => $esAnticipo,
            'tasa_igv' => $tasa, 'detraccion' => $detraccion, 'percepcion' => $percepcion,
            'moneda' => $tc === null ? Comprobante::SOLES : Comprobante::DOLARES, 'tipo_cambio' => $tc,
        ];
        $cuotas = [];
        $pagos = null;
        if ($completa) {
            $porPagar = BigDecimal::of($t['total'])->minus($detraccion['monto'] ?? 0)->plus(($percepcion['en_cobro'] ?? false) ? 0 : ($percepcion['monto'] ?? 0));
            $cuotas = $this->cuotas($d, $porPagar);
            // Se cobra en soles al tipo de cambio de la venta.
            $pagos = $this->pagos($d, $enSoles($porPagar));
            $cabecera += [
                ...($interna
                    ? $this->datosCliente(isset($d['tercero_id']) ? Tercero::query()->findOrFail($d['tercero_id']) : null)
                    : $this->cliente($d['tercero_id'] ?? null, $factura, $enSoles($t['total']), $exportacion)),
                'almacen_id' => $d['almacen_id'], 'sucursal_id' => $sucursalId, 'tipo_comprobante' => $tipo,
                'envio_modo' => $interna ? 'interno' : $this->envioModo($d['envio_modo'] ?? null, $factura, $tc !== null), 'forma_pago' => $d['forma_pago'], 'observacion' => $d['observacion'] ?? null,
                ...($cotizacion ? ['cotizacion_id' => $cotizacion->id] : []),
                'fecha_vencimiento' => $cuotas === [] ? null : max(array_column($cuotas, 'fecha_pago')),
            ];
        }

        return [
            'serie' => $serie, 'cabecera' => $cabecera, 'items' => $items, 'cuotas' => $cuotas, 'pagos' => $pagos,
            'controla_stock' => array_map(fn (array $i) => $productos[$i['producto_id']]->tipo === 'bien', $items),
            'anticipos' => array_map(fn (array $a) => ['anticipo_id' => $a['anticipo_id'], 'monto' => $a['monto']], $anticipos),
            'guias' => $guias,
        ];
    }

    /**
     * Regla SUNAT 3287: el anticipo (con IGV) se descuenta del total, y su base de las operaciones gravadas.
     *
     * @param  array<string, string>  $t
     * @param  list<array{monto: string}>  $anticipos
     * @return array<string, string>
     */
    private function descontarAnticipos(array $t, array $anticipos, string $tasa): array
    {
        $monto = array_reduce($anticipos, fn (BigDecimal $s, array $a) => $s->plus($a['monto']), BigDecimal::zero())->toScale(2);
        if (! $monto->isLessThan($t['total'])) {
            $this->error('anticipos', "Los anticipos (S/ {$monto}) deben ser menores que el total de la venta (S/ {$t['total']}).");
        }
        $base = $monto->dividedBy(BigDecimal::of($tasa)->dividedBy(100, 6, RoundingMode::HalfUp)->plus(1), 2, RoundingMode::HalfUp);

        return [
            ...$t, 'anticipos' => (string) $monto, 'total' => (string) BigDecimal::of($t['total'])->minus($monto),
            'gravadas' => (string) BigDecimal::of($t['gravadas'])->minus($base), 'igv' => (string) BigDecimal::of($t['igv'])->minus($monto->minus($base)),
        ];
    }

    /**
     * Una cotización usa los mismos precios, descuentos e impuestos que una venta, sin serie, almacén ni pago.
     *
     * @param  array<string, mixed>  $entrada
     * @param  bool  $completa  false en la vista previa
     * @return array{cabecera: array<string, mixed>, items: list<array<string, mixed>>}
     */
    public function cotizar(array $entrada, User $user, bool $completa = true): array
    {
        $d = Validator::make($entrada, [
            ...$this->reglasLineas(),
            'valida_hasta' => [$completa ? 'required' : 'nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            'condiciones' => ['nullable', 'string', 'max:500'],
        ], [], ['valida_hasta' => 'vigencia', 'condiciones' => 'condiciones'])->validate();
        [$productos, $items, $t, $tasa] = $this->lineas($d, $user, null, null);
        if ($productos->contains('tip_afe_igv', '40')) {
            $this->error('items', 'Las exportaciones todavía no se cotizan: emita la factura directamente.');
        }

        // Sin exportaciones (ver arriba), la cotización no guarda ese importe.
        return ['items' => $items, 'cabecera' => [
            ...array_diff_key($this->importes($t), ['exportacion' => true]), 'tasa_igv' => $tasa,
            ...$this->datosCliente(isset($d['tercero_id']) ? Tercero::query()->findOrFail($d['tercero_id']) : null),
            ...($completa ? ['valida_hasta' => $d['valida_hasta'], 'condiciones' => $d['condiciones'] ?? null] : []),
        ]];
    }

    /**
     * @param  array<string, mixed>  $d
     * @return array{0: Collection<int, Producto>, 1: list<array<string, mixed>>, 2: array<string, string>, 3: string} productos, líneas, totales y tasa de IGV
     */
    private function lineas(array $d, User $user, ?Cotizacion $cotizacion, ?string $tc): array
    {
        $productos = Producto::query()->with('precios')->findMany(array_column($d['items'], 'producto_id'))->keyBy('id');
        $items = $this->items($d, $productos, $user, $cotizacion, $tc);
        $tasa = $this->tasaIgv();
        $calculo = $this->calcular($items, $tasa);
        if ($global = $d['descuento_global'] ?? null) {
            try {
                $descuentos = $this->repartidor->repartir($items, $tasa, $global['tipo'], (string) $global['valor']);
            } catch (InvalidArgumentException $e) {
                $this->error('descuento_global.valor', $e->getMessage());
            }
            $items = array_map(fn (array $i, string $descuento) => [...$i, 'descuento' => $descuento], $items, $descuentos);
            $calculo = $this->calcular($items, $tasa);
        }
        foreach ($calculo['lineas'] as $i => $linea) {
            $items[$i] = [...$items[$i], ...$linea];
        }
        $t = $calculo['totales'];
        if (! BigDecimal::of($t['total'])->isPositive()) {
            $this->error('items', 'El total debe ser mayor que cero.');
        }

        return [$productos, $items, $t, $tasa];
    }

    /**
     * @param  array<string, string>  $totales
     * @return array<string, string>
     */
    private function importes(array $totales): array
    {
        return array_intersect_key($totales, array_flip(['gravadas', 'exoneradas', 'inafectas', 'exportacion', 'descuentos', 'isc', 'igv', 'icbper', 'total']));
    }

    /** @return array<string, list<mixed>> cliente, productos y descuentos: comunes a ventas y cotizaciones */
    private function reglasLineas(): array
    {
        return [
            'tercero_id' => ['nullable', 'integer', $this->propio('terceros')->where('activo', true)->where('es_cliente', true)],
            'lista_precio_id' => ['nullable', 'integer', $this->propio('listas_precio')],
            'descuento_global' => ['nullable', 'array:tipo,valor'],
            'descuento_global.tipo' => ['required_with:descuento_global', Rule::in(['porcentaje', 'monto'])],
            'descuento_global.valor' => ['required_with:descuento_global', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999999'],
            'items' => ['required', 'array', 'list', 'min:1', 'max:200'],
            'items.*.producto_id' => ['required', 'integer', 'distinct', $this->propio('productos')->where('activo', true)],
            'items.*.cantidad' => ['required', 'numeric', 'decimal:0,6', 'gt:0', 'max:999999999'],
            'items.*.precio_unitario' => ['required', 'numeric', 'decimal:0,6', 'gt:0', 'max:999999999'],
            'items.*.descuento' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999'],
        ];
    }

    private function propio(string $tabla): Exists
    {
        return Rule::exists($tabla, 'id')->where('empresa_id', $this->context->id());
    }

    /**
     * Datos para convertir una nota de venta en boleta o factura. Productos, precios y cobro no cambian.
     *
     * @param  array<string, mixed>  $entrada
     * @return array{serie: Serie, cabecera: array<string, mixed>}
     */
    public function convertir(Comprobante $nota, array $entrada): array
    {
        $d = Validator::make($entrada, [
            'serie_id' => $this->reglaSerie(),
            'tercero_id' => $this->reglasLineas()['tercero_id'],
            'envio_modo' => ['nullable', Rule::in(['individual', 'resumen'])],
        ])->validate();
        $serie = Serie::query()->findOrFail($d['serie_id']);
        $factura = $serie->tipo_comprobante->value === Comprobante::FACTURA;
        if ($factura && $this->context->require()->tax_regime === 'rus') {
            $this->error('serie_id', 'El Nuevo RUS no emite facturas.');
        }
        if ($serie->sucursal_id !== $nota->sucursal_id) {
            $this->error('serie_id', 'La serie debe ser de la misma sucursal que la nota de venta.');
        }
        if (! BigDecimal::of($nota->tasa_igv)->isEqualTo($this->tasaIgv())) {
            $this->error('serie_id', 'La tasa de IGV cambió desde esa venta. Anule la nota de venta y emita el comprobante directamente.');
        }
        $total = BigDecimal::of($nota->total);
        $productos = Producto::query()->findMany($nota->items()->pluck('producto_id'))->keyBy('id');
        if ($factura && $this->percepcion($productos, $nota->items()->get(['producto_id', 'total'])->toArray(), $d['tercero_id'] ?? null, null) !== null) {
            $this->error('serie_id', 'Esta factura lleva percepción, y el cobro ya registrado no la incluye. Anule la nota de venta y emita la factura directamente.');
        }
        if ($factura && $this->detraccion($productos, $total, false) !== null) {
            $this->error('serie_id', 'Esta factura lleva detracción, y el cobro ya registrado no la considera. Anule la nota de venta y emita la factura directamente.');
        }

        return ['serie' => $serie, 'cabecera' => [
            ...$this->cliente($d['tercero_id'] ?? null, $factura, $total),
            'tipo_comprobante' => $serie->tipo_comprobante->value, 'envio_modo' => $this->envioModo($d['envio_modo'] ?? null, $factura),
        ]];
    }

    /** @return list<mixed> */
    private function reglaSerie(): array
    {
        return ['required', 'integer', $this->propio('series')->where('activo', true)
            ->where(fn ($q) => $q->whereIn('tipo_comprobante', [Comprobante::FACTURA, Comprobante::BOLETA]))];
    }

    /**
     * @param  array<string, mixed>  $entrada
     * @return array<string, mixed>
     */
    private function validar(array $entrada, bool $interna): array
    {
        return Validator::make($entrada, [
            ...$this->reglasLineas(),
            'cotizacion_id' => ['nullable', 'integer', $this->propio('cotizaciones')],
            'serie_id' => $interna ? ['exclude'] : $this->reglaSerie(),
            'almacen_id' => ['required', 'integer', $this->propio('almacenes')->where('activo', true)],
            'forma_pago' => ['required', Rule::in($interna ? ['contado'] : ['contado', 'credito'])],
            'envio_modo' => ['nullable', Rule::in(['individual', 'resumen'])],
            'moneda' => ['nullable', Rule::in($interna ? [Comprobante::SOLES] : [Comprobante::SOLES, Comprobante::DOLARES])],
            'es_anticipo' => [$interna ? 'prohibited' : 'nullable', 'boolean'],
            'anticipos' => [$interna ? 'prohibited' : 'nullable', 'array', 'list', 'max:10'],
            'anticipos.*.comprobante_id' => ['required', 'integer', 'distinct'],
            'anticipos.*.monto' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999999'],
            'guias' => [$interna ? 'prohibited' : 'nullable', 'array', 'list', 'max:10'],
            'guias.*' => ['integer', 'distinct'],
            'observacion' => ['nullable', 'string', 'max:250'],
            'cuotas' => ['nullable', 'array', 'list', 'max:60'],
            'cuotas.*.monto' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999999'],
            'cuotas.*.fecha_pago' => ['required', 'date_format:Y-m-d', 'after:today'],
            'pagos' => ['nullable', 'array', 'list', 'max:'.count(CajaMovimiento::METODOS)],
            'pagos.*.metodo' => ['required', 'distinct', Rule::in(CajaMovimiento::METODOS)],
            'pagos.*.monto' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999999'],
            'pagos.*.referencia' => ['nullable', 'string', 'max:50'],
        ])->validate();
    }

    /**
     * @param  array<string, mixed>  $d
     * @param  Collection<int, Producto>  $productos
     * @return list<array<string, mixed>>
     */
    private function items(array $d, Collection $productos, User $user, ?Cotizacion $cotizacion, ?string $tc = null): array
    {
        $cotizados = $cotizacion?->items->keyBy('producto_id');
        $rebaja = $user->can('ventas.descuento_extra');
        $items = [];
        $errores = [];
        if (! $rebaja && ! empty($d['descuento_global'])) {
            $errores['descuento_global.valor'] = 'No tiene permiso para dar descuentos.';
        }
        foreach ($d['items'] as $i => $x) {
            $p = $productos[$x['producto_id']];
            $cantidad = BigDecimal::of((string) $x['cantidad']);
            $descuento = (string) ($x['descuento'] ?? 0);

            if ($p->afecto_icbper && ! $cantidad->isEqualTo($cantidad->toScale(0, RoundingMode::Down))) {
                $errores["items.{$i}.cantidad"] = 'Las bolsas se venden por unidades enteras.';
            }
            if (! $rebaja) {
                $minimo = $this->precioAutorizado($p, $cantidad, $d['lista_precio_id'] ?? null);
                // Lo cotizado ya lo autorizó quien cotizó, si se lleva al menos esa cantidad.
                $pactado = $cotizados?->get($p->id);
                $pactado = $pactado !== null && $cantidad->isGreaterThanOrEqualTo($pactado->cantidad) ? $pactado : null;
                $minimo = $pactado === null ? $minimo : BigDecimal::min($minimo, $pactado->precio_unitario);
                // Los precios del catálogo están en soles: en dólares se comparan convertidos.
                $precio = BigDecimal::of((string) $x['precio_unitario']);
                if (($tc === null ? $precio : $precio->multipliedBy($tc))->isLessThan($minimo)) {
                    $errores["items.{$i}.precio_unitario"] = 'No puede vender por debajo de '.($tc === null
                        ? $minimo->toScale(2, RoundingMode::HalfUp)
                        : 'US$ '.$minimo->dividedBy($tc, 2, RoundingMode::Up).' (S/ '.$minimo->toScale(2, RoundingMode::HalfUp).')').'.';
                }
                if (BigDecimal::of($descuento)->isGreaterThan($pactado->descuento ?? 0)) {
                    $errores["items.{$i}.descuento"] = 'No tiene permiso para dar descuentos.';
                }
            }

            $items[] = [
                'producto_id' => $p->id, 'codigo' => $p->sku, 'cod_producto_sunat' => $p->cod_producto_sunat, 'descripcion' => $p->nombre,
                'unidad' => $p->unidad, 'cantidad' => (string) $x['cantidad'], 'precio_unitario' => (string) $x['precio_unitario'],
                'descuento' => $descuento, 'tip_afe_igv' => $p->tip_afe_igv, 'tip_sis_isc' => $p->tip_sis_isc,
                'porcentaje_isc' => $p->porcentaje_isc, 'factor_icbper' => $p->afecto_icbper ? (string) config('ventas.icbper') : null,
            ];
        }
        if ($errores !== []) {
            throw ValidationException::withMessages($errores);
        }

        return $items;
    }

    /** El precio normal o, si se eligió una lista, el de su tramo para esa cantidad. */
    private function precioAutorizado(Producto $p, BigDecimal $cantidad, ?int $listaId): BigDecimal
    {
        $tramo = $listaId === null ? null : $p->precios->where('lista_precio_id', $listaId)
            ->filter(fn ($x) => $cantidad->isGreaterThanOrEqualTo((string) $x->cantidad_minima))
            ->sortByDesc(fn ($x) => (float) $x->cantidad_minima)->first();

        return BigDecimal::of((string) ($tramo?->precio ?? $p->precio_venta));
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array{lineas: list<array<string, string>>, totales: array<string, string>}
     */
    private function calcular(array $items, string $tasa): array
    {
        foreach ($items as $i => $item) {
            try {
                $this->calculadora->calcular([$item], $tasa);
            } catch (InvalidArgumentException $e) {
                $this->error("items.{$i}.descuento", $e->getMessage());
            }
        }

        return $this->calculadora->calcular($items, $tasa);
    }

    /** El resumen diario es solo para boletas. */
    /** Las boletas en dólares van una por una: no se ha comprobado con la API que el resumen diario acepte otra moneda. */
    private function envioModo(?string $elegido, bool $factura, bool $dolares = false): string
    {
        $empresa = $this->context->require();
        if ($factura && $elegido === 'resumen') {
            $this->error('envio_modo', 'Solo las boletas pueden enviarse en el resumen diario.');
        }
        if ($dolares && $elegido === 'resumen') {
            $this->error('envio_modo', 'Las boletas en dólares se envían una por una, no en el resumen diario.');
        }
        if (! $factura && ! $dolares && ($elegido ?? $empresa->boleta_envio_default) === 'resumen') {
            return 'resumen';
        }

        return $empresa->envio_diferido ? 'diferido' : 'individual';
    }

    /**
     * SPOT: se aplica a facturas que superan el umbral del bien o servicio, sobre el total con IGV.
     *
     * @param  Collection<int, Producto>  $productos
     * @return array{cod_bien: string, descripcion: string, porcentaje: string, monto: string, cta_banco: string|null}|null
     */
    private function detraccion(Collection $productos, BigDecimal $total, bool $exigirCuenta): ?array
    {
        $tasas = TasaTributaria::query()->whereIn('id', $productos->pluck('detraccion_tasa_id')->filter()->unique())->where('activo', true)->get()
            ->filter(fn (TasaTributaria $t) => $total->isGreaterThan((string) ($t->umbral ?? 0)));
        if ($tasas->isEmpty()) {
            return null;
        }
        if ($productos->pluck('detraccion_tasa_id')->unique()->count() > 1) {
            $this->error('items', 'Hay productos con detracción mezclados con otros. Emita una factura para cada código de detracción.');
        }
        $cuenta = $this->context->require()->cuenta_detracciones;
        if ($exigirCuenta && blank($cuenta)) {
            $this->error('items', 'La venta está sujeta a detracción: registre la cuenta del Banco de la Nación en Configuración > Tributos.');
        }
        $tasa = $tasas->first();

        return [
            'cod_bien' => $tasa->codigo, 'descripcion' => $tasa->descripcion, 'porcentaje' => (string) $tasa->porcentaje,
            // El depósito se hace en soles enteros.
            'monto' => (string) $total->multipliedBy((string) $tasa->porcentaje)->dividedBy(100, 0, RoundingMode::HalfUp)->toScale(2),
            'cta_banco' => $cuenta,
        ];
    }

    /**
     * Percepción del IGV (§11.1): solo si la empresa es agente y hay productos sujetos. Régimen 03 (0.5 %) si el cliente
     * también es agente; si no, 01 (2 %). Base: total con IGV de los productos sujetos.
     * El régimen 02 (combustible) no se propone: el producto no indica si es combustible.
     *
     * @param  Collection<int, Producto>  $productos
     * @param  array<int, array<string, mixed>>  $items  con producto_id y total
     * @param  array<string, mixed>|null  $detraccion
     * @return array{cod_regimen: string, descripcion: string, porcentaje: string, base: string, monto: string}|null
     */
    private function percepcion(Collection $productos, array $items, ?int $terceroId, ?array $detraccion): ?array
    {
        if (! $this->context->require()->es_agente_percepcion) {
            return null;
        }
        $base = array_reduce($items, fn (BigDecimal $s, array $i) => ($productos[$i['producto_id']] ?? null)?->sujeto_percepcion ? $s->plus($i['total']) : $s, BigDecimal::zero());
        if (! $base->isPositive()) {
            return null;
        }
        if ($detraccion !== null) {
            $this->error('items', 'Una factura no puede llevar detracción y percepción a la vez. Emita los productos con detracción en otra factura.');
        }
        $agente = $terceroId !== null && Tercero::query()->whereKey($terceroId)->value('es_agente_percepcion');
        $tasa = TasaTributaria::query()->where('tipo', 'percepcion')->where('codigo', $agente ? '03' : '01')->where('activo', true)->first();
        if ($tasa === null) {
            $this->error('items', 'La tasa de percepción no está disponible. Avise al soporte del sistema.');
        }
        if ($base->isLessThanOrEqualTo((string) ($tasa->umbral ?? 0))) {
            return null;
        }

        return [
            'cod_regimen' => $tasa->codigo, 'descripcion' => $tasa->descripcion, 'porcentaje' => (string) $tasa->porcentaje, 'base' => (string) $base->toScale(2),
            'monto' => (string) $base->multipliedBy((string) $tasa->porcentaje)->dividedBy(100, 2, RoundingMode::HalfUp),
        ];
    }

    /**
     * Factura de exportación (operación 0200): todas sus líneas con tip_afe_igv 40. Solo se emite con factura.
     *
     * @param  Collection<int, Producto>  $productos
     */
    private function exportacion(Collection $productos, bool $factura): bool
    {
        if (! $productos->contains('tip_afe_igv', '40')) {
            return false;
        }
        if (! $factura) {
            $this->error('items', 'Los productos de exportación solo se venden con factura.');
        }
        if ($productos->contains(fn (Producto $p) => $p->tip_afe_igv !== '40')) {
            $this->error('items', 'Una factura de exportación solo lleva productos de exportación. Emita los demás en otra factura.');
        }

        return true;
    }

    /** @return array<string, mixed> */
    private function cliente(?int $terceroId, bool $factura, BigDecimal $total, bool $exportacion = false): array
    {
        $t = $terceroId === null ? null : Tercero::query()->findOrFail($terceroId);
        if ($exportacion) {
            // El comprador está en el exterior: sin RUC ni DNI (doc. tributario no domiciliado, pasaporte o carné de extranjería).
            if ($t === null || in_array($t->tipo_doc, [Tercero::RUC, Tercero::DNI], true)) {
                $this->error('tercero_id', 'La factura de exportación necesita un cliente del exterior: registre su documento del extranjero, pasaporte o carné de extranjería.');
            }

            return $this->datosCliente($t);
        }
        if ($factura && $t?->tipo_doc !== Tercero::RUC) {
            $this->error('tercero_id', 'La factura necesita un cliente con RUC.');
        }
        $limite = config('ventas.boleta_identificar_desde');
        if (! $factura && ($t === null || $t->tipo_doc === Tercero::SIN_DOCUMENTO) && $total->isGreaterThanOrEqualTo($limite)) {
            $this->error('tercero_id', "Desde S/ {$limite} la boleta debe identificar al cliente con su documento.");
        }

        return $this->datosCliente($t);
    }

    /** @return array<string, mixed> */
    private function datosCliente(?Tercero $t): array
    {
        return $t === null ? ['tercero_id' => null, ...self::CONSUMIDOR_FINAL] : [
            'tercero_id' => $t->id, 'cliente_tipo_doc' => $t->tipo_doc, 'cliente_num_doc' => $t->num_doc,
            'cliente_nombre' => $t->razon_social, 'cliente_direccion' => $t->direccion,
        ];
    }

    /**
     * @param  array<string, mixed>  $d
     * @return list<array{numero: int, monto: string, fecha_pago: string}>
     */
    private function cuotas(array $d, BigDecimal $porPagar): array
    {
        if ($d['forma_pago'] === 'contado') {
            return [];
        }
        if (($d['tercero_id'] ?? null) === null) {
            $this->error('tercero_id', 'La venta al crédito necesita un cliente.');
        }
        $cuotas = $d['cuotas'] ?? [];
        $suma = array_reduce($cuotas, fn (BigDecimal $s, array $c) => $s->plus((string) $c['monto']), BigDecimal::zero());
        if ($cuotas === [] || ! $suma->isEqualTo($porPagar)) {
            $m = Comprobante::simbolo($d['moneda'] ?? null);
            $this->error('cuotas', "Las cuotas deben sumar {$m} {$porPagar->toScale(2)}; suman {$m} {$suma->toScale(2)}.");
        }
        usort($cuotas, fn ($a, $b) => $a['fecha_pago'] <=> $b['fecha_pago']);

        return array_map(fn (array $c, int $i) => ['numero' => $i + 1, 'monto' => (string) $c['monto'], 'fecha_pago' => $c['fecha_pago']], $cuotas, array_keys($cuotas));
    }

    /**
     * Cómo se cobró una venta al contado, sin contar el vuelto. null = no se indicó.
     *
     * @param  array<string, mixed>  $d
     * @return list<array{metodo: string, monto: string, referencia: string|null}>|null
     */
    private function pagos(array $d, BigDecimal $porPagar): ?array
    {
        $pagos = $d['pagos'] ?? [];
        if ($pagos === []) {
            return $d['forma_pago'] === 'credito' ? [] : null;
        }
        if ($d['forma_pago'] === 'credito') {
            $this->error('pagos', 'Una venta al crédito no se cobra al emitirla.');
        }
        $suma = array_reduce($pagos, fn (BigDecimal $s, array $p) => $s->plus((string) $p['monto']), BigDecimal::zero());
        if (! $suma->isEqualTo($porPagar)) {
            $this->error('pagos', "Los pagos deben sumar S/ {$porPagar->toScale(2)}; suman S/ {$suma->toScale(2)}.");
        }

        return array_map(fn (array $p) => ['metodo' => $p['metodo'], 'monto' => (string) $p['monto'], 'referencia' => $p['referencia'] ?? null], $pagos);
    }

    /** Tipo de cambio de hoy si la venta es en dólares; null en soles. */
    private function tipoCambio(array $d, ?string $previo): ?string
    {
        if (($d['moneda'] ?? Comprobante::SOLES) !== Comprobante::DOLARES) {
            return null;
        }

        return $previo ?? TipoCambio::hoy() ?? $this->error('moneda', 'Para vender en dólares registre el tipo de cambio de hoy en Configuración > Tipo de cambio.');
    }

    /**
     * Lo que por ahora solo se emite en soles: detracción y percepción (se depositan y declaran en soles), anticipos,
     * bolsas (el ICBPER es un monto fijo en soles) y ventas que vienen de una cotización (cotizada en soles).
     *
     * @param  Collection<int, Producto>  $productos
     */
    private function exigirSoloSoles(array $d, Collection $productos, ?array $detraccion, ?array $percepcion, bool $esAnticipo, ?Cotizacion $cotizacion): void
    {
        $motivo = match (true) {
            $detraccion !== null => 'la venta lleva detracción',
            $percepcion !== null || ($this->context->require()->es_agente_percepcion && $productos->contains('sujeto_percepcion', true)) => 'hay productos sujetos a percepción',
            $esAnticipo || ($d['anticipos'] ?? []) !== [] => 'lleva anticipos',
            $productos->contains('afecto_icbper', true) => 'lleva bolsas plásticas (ICBPER)',
            $cotizacion !== null => 'viene de una cotización en soles',
            default => null,
        };
        if ($motivo !== null) {
            $this->error('moneda', "Por ahora no se puede emitir en dólares: {$motivo}.");
        }
    }

    private function error(string $campo, string $mensaje): never
    {
        throw ValidationException::withMessages([$campo => $mensaje]);
    }
}
