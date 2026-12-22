<?php

namespace App\Modules\Reportes\Services;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Comprobante;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Ventas de un periodo agrupadas. Cuentan las facturas, boletas y notas de venta vigentes (también las que SUNAT
 * rechazó y siguen sin corregir: su stock ya salió), restando las notas de crédito aceptadas en la fecha de la nota.
 * El costo es el del kardex de cada documento; `base` es el total sin IGV, ISC ni ICBPER.
 */
final class ReporteVentas
{
    public const AGRUPACIONES = ['dia', 'mes', 'producto', 'cliente', 'vendedor', 'sucursal', 'comprobante'];

    private const SIGNO = "(case when c.tipo_comprobante = '07' then -1 else 1 end)";

    /** Los comprobantes en dólares se suman en soles, al tipo de cambio con que se emitieron. */
    private const EN_SOLES = 'coalesce(c.tipo_cambio, 1)';

    public function __construct(private readonly EmpresaContext $context) {}

    public function base(string $desde, string $hasta, ?int $sucursalId = null, ?int $userId = null): Builder
    {
        return DB::table('comprobantes as c')
            ->where('c.empresa_id', $this->context->require()->id)
            ->where('c.estado', 'emitido')
            ->where(fn (Builder $q) => $q->whereIn('c.tipo_comprobante', [Comprobante::FACTURA, Comprobante::BOLETA, Comprobante::NOTA_VENTA])
                ->orWhere(fn (Builder $n) => $n->whereIn('c.tipo_comprobante', [Comprobante::NOTA_CREDITO, Comprobante::NOTA_DEBITO])->where('c.sunat_estado', Comprobante::ACEPTADO)))
            ->whereBetween('c.fecha_emision', [$desde, $hasta])
            ->when($sucursalId, fn (Builder $q, int $v) => $q->where('c.sucursal_id', $v))
            ->when($userId, fn (Builder $q, int $v) => $q->where('c.user_id', $v));
    }

    /** @return array{documentos: int, base: string, igv: string, total: string, costo: string, utilidad: string, sin_costo: bool} */
    public function totales(Builder $base): array
    {
        $f = $this->conCosto((clone $base))->selectRaw($this->importes())->first();

        return $this->fila((array) $f);
    }

    /**
     * @return list<array<string, mixed>> como mucho $limite filas
     */
    public function filas(Builder $base, string $agrupar, int $limite): array
    {
        if ($agrupar === 'producto') {
            return $this->porProducto($base, $limite);
        }
        $q = $this->conCosto(clone $base)->selectRaw($this->importes());
        match ($agrupar) {
            'dia' => $q->selectRaw('c.fecha_emision as clave, c.fecha_emision as nombre')->groupBy('c.fecha_emision')->orderBy('c.fecha_emision'),
            'mes' => $q->selectRaw('substr(c.fecha_emision, 1, 7) as clave, substr(c.fecha_emision, 1, 7) as nombre')
                ->groupByRaw('substr(c.fecha_emision, 1, 7)')->orderByRaw('substr(c.fecha_emision, 1, 7)'),
            'cliente' => $q->selectRaw('c.cliente_num_doc as clave, max(c.cliente_nombre) as nombre')
                ->groupBy('c.cliente_tipo_doc', 'c.cliente_num_doc')->orderByDesc('total'),
            'vendedor' => $q->leftJoin('users as u', 'u.id', '=', 'c.user_id')->selectRaw('c.user_id as clave, max(u.name) as nombre')
                ->groupBy('c.user_id')->orderByDesc('total'),
            'sucursal' => $q->join('sucursales as s', 's.id', '=', 'c.sucursal_id')->selectRaw('c.sucursal_id as clave, max(s.nombre) as nombre')
                ->groupBy('c.sucursal_id')->orderByDesc('total'),
            'comprobante' => $q->selectRaw('c.id as clave, max(c.numero) as nombre, max(c.tipo_comprobante) as tipo, max(c.fecha_emision) as fecha, max(c.cliente_nombre) as cliente')
                ->groupBy('c.id')->orderByDesc('c.id'),
        };

        return $q->limit($limite)->get()->map(fn ($f) => $this->fila((array) $f))->all();
    }

    private function importes(): string
    {
        $s = self::SIGNO;
        $m = $s.' * '.self::EN_SOLES;

        return "count(case when c.tipo_comprobante not in ('07', '08') then 1 end) as documentos,
            coalesce(sum({$m} * (c.total - c.igv - c.isc - c.icbper)), 0) as base, coalesce(sum({$m} * c.igv), 0) as igv,
            coalesce(sum({$m} * c.total), 0) as total, coalesce(sum(k.costo), 0) as costo, coalesce(sum(k.sin_costo), 0) as sin_costo";
    }

    private function conCosto(Builder $q): Builder
    {
        return $q->leftJoinSub($this->costos(clone $q, false), 'k', 'k.documento_id', '=', 'c.id');
    }

    /** Costo neto de lo que salió del almacén (las devoluciones restan). */
    private function costos(Builder $base, bool $porProducto): Builder
    {
        return DB::table('movimientos_inventario')
            ->where('documento_type', (new Comprobante)->getMorphClass())
            ->whereIn('documento_id', $base->select('c.id'))
            ->select($porProducto ? 'producto_id' : 'documento_id')
            ->selectRaw("sum(case when tipo = 'salida' then costo_total else -costo_total end) as costo")
            ->selectRaw('sum(case when costo_total is null then 1 else 0 end) as sin_costo')
            ->groupBy($porProducto ? 'producto_id' : 'documento_id');
    }

    /** @return list<array<string, mixed>> */
    private function porProducto(Builder $base, int $limite): array
    {
        $s = self::SIGNO;
        $m = $s.' * '.self::EN_SOLES;
        $filas = (clone $base)->join('comprobante_items as i', 'i.comprobante_id', '=', 'c.id')
            ->selectRaw("i.producto_id as clave, max(i.descripcion) as nombre, max(i.codigo) as codigo, max(i.unidad) as unidad,
                count(distinct case when c.tipo_comprobante not in ('07', '08') then c.id end) as documentos, coalesce(sum({$s} * i.cantidad), 0) as cantidad,
                coalesce(sum({$m} * (i.total - i.igv - i.isc - i.icbper)), 0) as base, coalesce(sum({$m} * i.igv), 0) as igv, coalesce(sum({$m} * i.total), 0) as total")
            ->groupBy('i.producto_id')->orderByDesc('total')->limit($limite)->get();
        $costos = $this->costos(clone $base, true)->whereIn('producto_id', $filas->pluck('clave'))->get()->keyBy('producto_id');

        return $filas->map(fn ($f) => $this->fila([
            ...(array) $f, 'costo' => $costos[$f->clave]->costo ?? 0, 'sin_costo' => $costos[$f->clave]->sin_costo ?? 0,
        ]))->all();
    }

    /**
     * @param  array<string, mixed>  $f
     * @return array<string, mixed>
     */
    private function fila(array $f): array
    {
        $m = fn ($v) => BigDecimal::of(is_float($v) ? sprintf('%.6F', $v) : (string) ($v ?? 0))->toScale(2, RoundingMode::HalfUp);
        $base = $m($f['base']);
        $costo = $m($f['costo']);

        return [
            ...$f,
            ...(isset($f['cantidad']) ? ['cantidad' => (string) BigDecimal::of(is_float($f['cantidad']) ? sprintf('%.6F', $f['cantidad']) : (string) $f['cantidad'])->toScale(6, RoundingMode::HalfUp)] : []),
            'documentos' => (int) $f['documentos'], 'base' => (string) $base, 'igv' => (string) $m($f['igv']), 'total' => (string) $m($f['total']),
            'costo' => (string) $costo, 'utilidad' => (string) $base->minus($costo), 'sin_costo' => (int) $f['sin_costo'] > 0,
        ];
    }
}
