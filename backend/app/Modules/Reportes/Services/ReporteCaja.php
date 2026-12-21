<?php

namespace App\Modules\Reportes\Services;

use App\Core\Tenancy\EmpresaContext;
use App\Models\CajaMovimiento;
use App\Modules\Reportes\Support\Periodo;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Movimientos de caja de los turnos abiertos en el rango. Por turno muestra además el cuadre del efectivo al cerrar;
 * por método o día, lo que entró y salió.
 */
final class ReporteCaja
{
    public const AGRUPACIONES = ['turno', 'metodo', 'dia'];

    private const MONTOS = "coalesce(sum(case when m.tipo = 'ingreso' then m.monto else 0 end), 0) as ingresos,
        coalesce(sum(case when m.tipo = 'egreso' then m.monto else 0 end), 0) as egresos";

    public function __construct(private readonly EmpresaContext $context) {}

    public function turnos(string $desde, string $hasta, ?int $sucursalId = null): Builder
    {
        return DB::table('caja_turnos as t')
            ->join('cajas as k', 'k.id', '=', 't.caja_id')
            ->where('t.empresa_id', $this->context->require()->id)
            ->whereBetween('t.abierto_at', ["{$desde} 00:00:00", "{$hasta} 23:59:59"])
            ->when($sucursalId, fn (Builder $q, int $v) => $q->where('k.sucursal_id', $v));
    }

    /** @return array<string, mixed> */
    public function totales(Builder $turnos): array
    {
        $f = DB::table('caja_movimientos as m')->whereIn('m.caja_turno_id', (clone $turnos)->select('t.id'))->selectRaw(self::MONTOS)->first();

        return $this->fila(['documentos' => (clone $turnos)->count(), ...(array) $f]);
    }

    /** @return list<array<string, mixed>> */
    public function filas(Builder $turnos, string $agrupar, int $limite): array
    {
        if ($agrupar === 'turno') {
            $movs = DB::table('caja_movimientos as m')->selectRaw('m.caja_turno_id, '.self::MONTOS)
                ->selectRaw("coalesce(sum(case when m.metodo = ? then (case when m.tipo = 'ingreso' then m.monto else -m.monto end) else 0 end), 0) as efectivo", [CajaMovimiento::EFECTIVO])
                ->groupBy('m.caja_turno_id');
            $q = (clone $turnos)->leftJoinSub($movs, 'v', 'v.caja_turno_id', '=', 't.id')->leftJoin('users as u', 'u.id', '=', 't.user_id')
                ->select('t.id as clave', 'k.nombre as nombre', 'u.name as usuario', 't.abierto_at', 't.cerrado_at', 't.monto_apertura', 't.monto_esperado', 't.monto_declarado', 't.diferencia')
                ->selectRaw('coalesce(v.ingresos, 0) as ingresos, coalesce(v.egresos, 0) as egresos, coalesce(v.efectivo, 0) as efectivo')
                ->orderByDesc('t.abierto_at');
        } else {
            $q = DB::table('caja_movimientos as m')->whereIn('m.caja_turno_id', (clone $turnos)->select('t.id'))->selectRaw(self::MONTOS.', count(*) as documentos');
            $agrupar === 'metodo'
                ? $q->selectRaw('m.metodo as clave, m.metodo as nombre')->groupBy('m.metodo')->orderBy('m.metodo')
                : $q->selectRaw('substr(m.created_at, 1, 10) as clave, substr(m.created_at, 1, 10) as nombre')->groupByRaw('substr(m.created_at, 1, 10)')->orderByRaw('substr(m.created_at, 1, 10)');
        }

        return $q->limit($limite)->get()->map(fn ($f) => $this->fila((array) $f))->all();
    }

    /**
     * @param  array<string, mixed>  $f
     * @return array<string, mixed>
     */
    private function fila(array $f): array
    {
        foreach (['ingresos', 'egresos', 'efectivo', 'monto_apertura', 'monto_esperado', 'monto_declarado', 'diferencia'] as $c) {
            if (array_key_exists($c, $f) && $f[$c] !== null) {
                $f[$c] = Periodo::numero($f[$c]);
            }
        }
        $f['neto'] = Periodo::numero((float) $f['ingresos'] - (float) $f['egresos']);
        if (isset($f['documentos'])) {
            $f['documentos'] = (int) $f['documentos'];
        }

        return $f;
    }
}
