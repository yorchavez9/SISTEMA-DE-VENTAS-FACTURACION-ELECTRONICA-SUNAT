<?php

namespace App\Modules\Reportes\Services;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Comprobante;
use App\Modules\Reportes\Support\Periodo;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Indicadores del dashboard con los mismos criterios que los reportes: ventas vigentes menos notas de crédito aceptadas,
 * montos en soles (los comprobantes en dólares al tipo de cambio de su emisión) y solo de la empresa activa.
 */
final class Tablero
{
    /** Electrónicos: los que van a SUNAT. */
    private const ELECTRONICOS = [Comprobante::FACTURA, Comprobante::BOLETA, Comprobante::NOTA_CREDITO, Comprobante::NOTA_DEBITO];

    /** @var array{sucursal_id: int|null, tipo: string|null, moneda: string|null, user_id: int|null} */
    private array $filtro = ['sucursal_id' => null, 'tipo' => null, 'moneda' => null, 'user_id' => null];

    public function __construct(private readonly ReporteVentas $ventas, private readonly ReporteCompras $compras, private readonly EmpresaContext $context) {}

    /** @param array{sucursal_id: int|null, tipo: string|null, moneda: string|null, user_id: int|null} $filtro */
    public function filtrar(array $filtro): self
    {
        $this->filtro = $filtro;

        return $this;
    }

    /** Ventas del rango con los filtros del tablero. */
    public function baseVentas(CarbonImmutable $desde, CarbonImmutable $hasta): Builder
    {
        ['sucursal_id' => $sucursal, 'tipo' => $tipo, 'moneda' => $moneda, 'user_id' => $uid] = $this->filtro;

        return $this->ventas->base($desde->toDateString(), $hasta->toDateString(), $sucursal, $uid)
            ->when($tipo, fn (Builder $q, string $v) => $q->where('c.tipo_comprobante', $v))
            ->when($moneda, fn (Builder $q, string $v) => $q->where('c.moneda', $v));
    }

    /** @return array{documentos: int, base: string, total: string, costo: string, utilidad: string, sin_costo: bool, ticket: string} */
    public function totalesVentas(CarbonImmutable $desde, CarbonImmutable $hasta): array
    {
        $t = $this->ventas->totales($this->baseVentas($desde, $hasta));
        $t['ticket'] = $t['documentos'] > 0 ? Periodo::numero((float) $t['total'] / $t['documentos']) : '0.00';

        return array_intersect_key($t, array_flip(['documentos', 'base', 'total', 'costo', 'utilidad', 'sin_costo', 'ticket']));
    }

    /** @return array{documentos: int, total: string} */
    public function totalesCompras(CarbonImmutable $desde, CarbonImmutable $hasta): array
    {
        $t = $this->compras->totales($this->compras->base($desde->toDateString(), $hasta->toDateString(), $this->filtro['sucursal_id']));

        return ['documentos' => $t['documentos'], 'total' => $t['total']];
    }

    /**
     * Ventas (y compras si se piden) por día, o por mes en rangos de más de 62 días. Sin huecos.
     *
     * @return array{granularidad: string, puntos: list<array{clave: string, ventas: string, compras?: string}>}
     */
    public function serie(CarbonImmutable $desde, CarbonImmutable $hasta, bool $conCompras): array
    {
        $agrupar = $desde->diffInDays($hasta) > 62 ? 'mes' : 'dia';
        $ventas = collect($this->ventas->filas($this->baseVentas($desde, $hasta), $agrupar, 400))->pluck('total', 'clave');
        $compras = $conCompras
            ? collect($this->compras->filas($this->compras->base($desde->toDateString(), $hasta->toDateString(), $this->filtro['sucursal_id']), $agrupar, 400))->pluck('total', 'clave')
            : null;
        $claves = [];
        for ($d = $desde; $d->lte($hasta); $d = $agrupar === 'dia' ? $d->addDay() : $d->addMonthNoOverflow()->startOfMonth()) {
            $claves[] = $agrupar === 'dia' ? $d->toDateString() : $d->format('Y-m');
        }
        $valor = fn ($col, string $k) => Periodo::numero($col->first(fn ($v, $c) => str_starts_with((string) $c, $k)) ?? 0);

        return ['granularidad' => $agrupar, 'puntos' => array_map(fn (string $k) => [
            'clave' => $k, 'ventas' => $valor($ventas, $k), ...($compras ? ['compras' => $valor($compras, $k)] : []),
        ], array_values(array_unique($claves)))];
    }

    /** @return list<array{tipo: string, documentos: int, total: string}> ventas por tipo de comprobante (las notas de crédito restan) */
    public function porTipo(CarbonImmutable $desde, CarbonImmutable $hasta): array
    {
        return $this->baseVentas($desde, $hasta)
            ->selectRaw("c.tipo_comprobante as tipo, count(*) as documentos,
                coalesce(sum((case when c.tipo_comprobante = '07' then -1 else 1 end) * coalesce(c.tipo_cambio, 1) * c.total), 0) as total")
            ->groupBy('c.tipo_comprobante')->orderByDesc('total')->get()
            ->map(fn ($f) => ['tipo' => $f->tipo, 'documentos' => (int) $f->documentos, 'total' => Periodo::numero($f->total)])->all();
    }

    /** @return array<string, mixed> top de ventas agrupadas (producto, cliente, sucursal) */
    public function top(CarbonImmutable $desde, CarbonImmutable $hasta, string $agrupar, int $limite): array
    {
        return array_map(fn (array $f) => array_intersect_key($f, array_flip(['clave', 'nombre', 'cantidad', 'unidad', 'documentos', 'total', 'utilidad'])),
            $this->ventas->filas($this->baseVentas($desde, $hasta), $agrupar, $limite));
    }

    /** @return list<array{nombre: string, cantidad: string, total: string}> categorías con más ventas */
    public function categorias(CarbonImmutable $desde, CarbonImmutable $hasta, int $limite): array
    {
        return $this->baseVentas($desde, $hasta)
            ->join('comprobante_items as i', 'i.comprobante_id', '=', 'c.id')
            ->join('productos as p', 'p.id', '=', 'i.producto_id')
            ->leftJoin('categorias as k', 'k.id', '=', 'p.categoria_id')
            ->selectRaw("coalesce(max(k.nombre), 'Sin categoría') as nombre,
                coalesce(sum((case when c.tipo_comprobante = '07' then -1 else 1 end) * i.cantidad), 0) as cantidad,
                coalesce(sum((case when c.tipo_comprobante = '07' then -1 else 1 end) * coalesce(c.tipo_cambio, 1) * i.total), 0) as total")
            ->groupBy('p.categoria_id')->orderByDesc('total')->limit($limite)->get()
            ->map(fn ($f) => ['nombre' => $f->nombre, 'cantidad' => Periodo::numero($f->cantidad, 6), 'total' => Periodo::numero($f->total)])->all();
    }

    /**
     * Estado ante SUNAT de los comprobantes electrónicos emitidos en el rango (también los anulados, que sí se enviaron).
     *
     * @return array{aceptados: int, en_proceso: int, observados: int, anulados: int}
     */
    public function sunat(CarbonImmutable $desde, CarbonImmutable $hasta): array
    {
        ['sucursal_id' => $sucursal, 'tipo' => $tipo, 'moneda' => $moneda, 'user_id' => $uid] = $this->filtro;
        $cuenta = DB::table('comprobantes as c')->where('c.empresa_id', $this->context->require()->id)
            ->whereIn('c.tipo_comprobante', $tipo ? array_intersect(self::ELECTRONICOS, [$tipo]) : self::ELECTRONICOS)
            ->whereBetween('c.fecha_emision', [$desde->toDateString(), $hasta->toDateString()])
            ->when($sucursal, fn (Builder $q, int $v) => $q->where('c.sucursal_id', $v))
            ->when($moneda, fn (Builder $q, string $v) => $q->where('c.moneda', $v))
            ->when($uid, fn (Builder $q, int $v) => $q->where('c.user_id', $v))
            ->selectRaw('c.sunat_estado as estado, count(*) as n')->groupBy('c.sunat_estado')->pluck('n', 'estado');
        $suma = fn (array $estados) => (int) collect($estados)->sum(fn (string $e) => $cuenta[$e] ?? 0);

        return [
            'aceptados' => $suma([Comprobante::ACEPTADO]),
            'en_proceso' => $suma([Comprobante::POR_ENVIAR, Comprobante::ENVIADO, Comprobante::PENDIENTE]),
            'observados' => $suma([Comprobante::RECHAZADO, Comprobante::ERROR]),
            'anulados' => $suma([Comprobante::ANULADO]),
        ];
    }

    /**
     * Neto cobrado en caja por medio de pago en el rango (ventas al contado, cobranzas, menos devoluciones), en soles.
     *
     * @return list<array{metodo: string, total: string}>
     */
    public function metodos(CarbonImmutable $desde, CarbonImmutable $hasta): array
    {
        ['sucursal_id' => $sucursal, 'tipo' => $tipo, 'moneda' => $moneda, 'user_id' => $uid] = $this->filtro;

        return DB::table('caja_movimientos as m')->join('comprobantes as c', 'c.id', '=', 'm.comprobante_id')
            ->where('m.empresa_id', $this->context->require()->id)
            ->whereBetween('m.created_at', [$desde->startOfDay(), $hasta->endOfDay()])
            ->when($sucursal, fn (Builder $q, int $v) => $q->where('c.sucursal_id', $v))
            ->when($tipo, fn (Builder $q, string $v) => $q->where('c.tipo_comprobante', $v))
            ->when($moneda, fn (Builder $q, string $v) => $q->where('c.moneda', $v))
            ->when($uid, fn (Builder $q, int $v) => $q->where('m.user_id', $v))
            ->selectRaw("m.metodo, coalesce(sum(case when m.tipo = 'ingreso' then m.monto else -m.monto end), 0) as total")
            ->groupBy('m.metodo')->orderByDesc('total')->get()
            ->map(fn ($f) => ['metodo' => $f->metodo, 'total' => Periodo::numero($f->total)])
            ->filter(fn (array $f) => (float) $f['total'] > 0)->values()->all();
    }

    /** @return list<array<string, mixed>> últimos comprobantes registrados, con los filtros del tablero */
    public function recientes(int $limite): array
    {
        ['sucursal_id' => $sucursal, 'tipo' => $tipo, 'moneda' => $moneda, 'user_id' => $uid] = $this->filtro;

        return Comprobante::query()
            ->when($sucursal, fn ($q, int $v) => $q->where('sucursal_id', $v))
            ->when($tipo, fn ($q, string $v) => $q->where('tipo_comprobante', $v))
            ->when($moneda, fn ($q, string $v) => $q->where('moneda', $v))
            ->when($uid, fn ($q, int $v) => $q->where('user_id', $v))
            ->latest('id')->limit($limite)
            ->get(['id', 'numero', 'tipo_comprobante', 'cliente_nombre', 'total', 'moneda', 'estado', 'sunat_estado', 'created_at'])
            ->map(fn (Comprobante $c) => [...$c->only(['id', 'numero', 'tipo_comprobante', 'cliente_nombre', 'total', 'moneda', 'estado', 'sunat_estado']), 'creado' => $c->created_at?->toIso8601String()])
            ->all();
    }

    /** Comprobantes vigentes que SUNAT rechazó o que la API no aceptó: requieren que alguien intervenga, sin importar la fecha. */
    public function porAtender(): int
    {
        return Comprobante::query()->where('estado', 'emitido')->whereIn('sunat_estado', [Comprobante::ERROR, Comprobante::RECHAZADO])->count();
    }

    /** @return array{cantidad: int, productos: list<array<string, mixed>>} bienes activos con stock mínimo y total en almacenes por debajo o igual */
    public function stockBajo(): array
    {
        $q = DB::table('productos as p')
            ->leftJoin('stocks as s', 's.producto_id', '=', 'p.id')
            ->where('p.empresa_id', $this->context->require()->id)
            ->where('p.activo', true)->where('p.tipo', 'bien')->where('p.stock_minimo', '>', 0)
            ->groupBy('p.id', 'p.sku', 'p.nombre', 'p.unidad', 'p.stock_minimo')
            ->havingRaw('coalesce(sum(s.cantidad), 0) <= p.stock_minimo')
            ->select('p.id', 'p.sku', 'p.nombre', 'p.unidad', 'p.stock_minimo')->selectRaw('coalesce(sum(s.cantidad), 0) as stock');

        return [
            'cantidad' => DB::query()->fromSub(clone $q, 'b')->count(),
            'productos' => $q->orderByRaw('coalesce(sum(s.cantidad), 0) / p.stock_minimo')->limit(5)->get()
                ->map(fn ($p) => [...(array) $p, 'stock' => self::cantidad($p->stock), 'stock_minimo' => self::cantidad($p->stock_minimo)])->all(),
        ];
    }

    private static function cantidad(mixed $v): string
    {
        return (string) BigDecimal::of(is_float($v) ? sprintf('%.6F', $v) : (string) $v)->toScale(6, RoundingMode::HalfUp);
    }
}
