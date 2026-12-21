<?php

namespace App\Modules\Reportes\Services;

use App\Core\Tenancy\EmpresaContext;
use App\Modules\Reportes\Support\Periodo;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Inventario valorizado al cierre de un día, desde el último movimiento del kardex de cada producto y almacén
 * (el kardex no admite fechas pasadas, así que es lo que había ese día). Valor = saldo × costo promedio.
 */
final class ReporteInventario
{
    public const AGRUPACIONES = ['producto', 'almacen', 'categoria'];

    public function __construct(private readonly EmpresaContext $context) {}

    public function base(string $fecha, ?int $almacenId = null): Builder
    {
        $empresa = $this->context->require()->id;
        $ultimos = DB::table('movimientos_inventario')->where('empresa_id', $empresa)
            ->where('created_at', '<=', "{$fecha} 23:59:59")
            ->when($almacenId, fn (Builder $q, int $v) => $q->where('almacen_id', $v))
            ->groupBy('producto_id', 'almacen_id')->selectRaw('max(id) as id');

        return DB::table('movimientos_inventario as m')
            ->joinSub($ultimos, 'u', 'u.id', '=', 'm.id')
            ->join('productos as p', 'p.id', '=', 'm.producto_id')
            ->where('m.saldo_cantidad', '>', 0);
    }

    /** @return array<string, mixed> */
    public function totales(Builder $base): array
    {
        return $this->fila((array) (clone $base)->selectRaw($this->importes())->first());
    }

    /** @return list<array<string, mixed>> */
    public function filas(Builder $base, string $agrupar, int $limite): array
    {
        $q = (clone $base)->selectRaw($this->importes());
        match ($agrupar) {
            'producto' => $q->selectRaw('p.id as clave, max(p.nombre) as nombre, max(p.sku) as codigo, max(p.unidad) as unidad, coalesce(sum(m.saldo_cantidad), 0) as cantidad')
                ->groupBy('p.id')->orderBy('nombre'),
            'almacen' => $q->join('almacenes as a', 'a.id', '=', 'm.almacen_id')->selectRaw('a.id as clave, max(a.nombre) as nombre')->groupBy('a.id')->orderBy('nombre'),
            'categoria' => $q->leftJoin('categorias as g', 'g.id', '=', 'p.categoria_id')->selectRaw("p.categoria_id as clave, coalesce(max(g.nombre), 'Sin categoría') as nombre")
                ->groupBy('p.categoria_id')->orderBy('nombre'),
        };

        return $q->limit($limite)->get()->map(fn ($f) => $this->fila((array) $f))->all();
    }

    private function importes(): string
    {
        return 'count(*) as existencias, coalesce(sum(m.saldo_cantidad * m.saldo_costo_promedio), 0) as valor,
            sum(case when m.saldo_costo_promedio is null then 1 else 0 end) as sin_costo';
    }

    /**
     * @param  array<string, mixed>  $f
     * @return array<string, mixed>
     */
    private function fila(array $f): array
    {
        $fila = [...$f, 'existencias' => (int) $f['existencias'], 'valor' => Periodo::numero($f['valor']), 'sin_costo' => (int) $f['sin_costo'] > 0];
        if (isset($f['cantidad'])) {
            $fila['cantidad'] = Periodo::numero($f['cantidad'], 6);
            $fila['costo_promedio'] = (float) $f['cantidad'] > 0 && ! $fila['sin_costo'] ? (string) BigDecimal::of(Periodo::numero($f['valor'], 6))->dividedBy(Periodo::numero($f['cantidad'], 6), 6, RoundingMode::HalfUp) : null;
        }

        return $fila;
    }
}
