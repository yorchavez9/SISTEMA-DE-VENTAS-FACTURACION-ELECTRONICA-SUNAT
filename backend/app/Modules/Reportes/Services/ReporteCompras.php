<?php

namespace App\Modules\Reportes\Services;

use App\Core\Tenancy\EmpresaContext;
use App\Modules\Reportes\Support\Periodo;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Compras registradas (no anuladas) por fecha de emisión del comprobante del proveedor. `base` es el valor sin IGV. */
final class ReporteCompras
{
    public const AGRUPACIONES = ['dia', 'mes', 'proveedor', 'producto', 'comprobante'];

    public function __construct(private readonly EmpresaContext $context) {}

    public function base(string $desde, string $hasta, ?int $sucursalId = null): Builder
    {
        return DB::table('compras as c')
            ->where('c.empresa_id', $this->context->require()->id)
            ->where('c.estado', 'registrada')
            ->whereBetween('c.fecha_emision', [$desde, $hasta])
            ->when($sucursalId, fn (Builder $q, int $v) => $q->whereIn('c.almacen_id', DB::table('almacenes')->where('sucursal_id', $v)->select('id')));
    }

    /** @return array<string, mixed> */
    public function totales(Builder $base): array
    {
        return $this->fila((array) (clone $base)->selectRaw($this->importes())->first());
    }

    /** @return list<array<string, mixed>> */
    public function filas(Builder $base, string $agrupar, int $limite): array
    {
        $q = clone $base;
        if ($agrupar === 'producto') {
            $q->join('compra_items as i', 'i.compra_id', '=', 'c.id')
                ->selectRaw('i.producto_id as clave, max(i.descripcion) as nombre, max(i.codigo) as codigo, max(i.unidad) as unidad, count(distinct c.id) as documentos,
                    coalesce(sum(i.cantidad), 0) as cantidad, coalesce(sum(i.valor), 0) as base, coalesce(sum(i.igv), 0) as igv, coalesce(sum(i.total), 0) as total,
                    coalesce(sum(i.cantidad * i.costo_unitario), 0) as costo')
                ->groupBy('i.producto_id')->orderByDesc('total');
        } else {
            $q->selectRaw($this->importes());
            match ($agrupar) {
                'dia' => $q->selectRaw('c.fecha_emision as clave, c.fecha_emision as nombre')->groupBy('c.fecha_emision')->orderBy('c.fecha_emision'),
                'mes' => $q->selectRaw('substr(c.fecha_emision, 1, 7) as clave, substr(c.fecha_emision, 1, 7) as nombre')
                    ->groupByRaw('substr(c.fecha_emision, 1, 7)')->orderByRaw('substr(c.fecha_emision, 1, 7)'),
                'proveedor' => $q->selectRaw('max(c.proveedor_num_doc) as clave, max(c.proveedor_nombre) as nombre')->groupBy('c.tercero_id')->orderByDesc('total'),
                'comprobante' => $q->selectRaw('c.id as clave, max(c.numero) as nombre, max(c.tipo_comprobante) as tipo, max(c.fecha_emision) as fecha, max(c.proveedor_nombre) as proveedor')
                    ->groupBy('c.id')->orderByDesc('c.fecha_emision')->orderByDesc('c.id'),
            };
        }

        return $q->limit($limite)->get()->map(fn ($f) => $this->fila((array) $f))->all();
    }

    private function importes(): string
    {
        return 'count(*) as documentos, coalesce(sum(c.total - c.igv), 0) as base, coalesce(sum(c.igv), 0) as igv, coalesce(sum(c.total), 0) as total';
    }

    /**
     * @param  array<string, mixed>  $f
     * @return array<string, mixed>
     */
    private function fila(array $f): array
    {
        return [
            ...$f, 'documentos' => (int) $f['documentos'],
            ...array_map(fn ($v) => Periodo::numero($v), array_intersect_key($f, array_flip(['base', 'igv', 'total', 'costo']))),
            ...(isset($f['cantidad']) ? ['cantidad' => Periodo::numero($f['cantidad'], 6)] : []),
        ];
    }
}
