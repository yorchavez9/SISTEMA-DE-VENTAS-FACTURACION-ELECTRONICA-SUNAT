<?php

namespace App\Modules\Reportes\Http\Controllers;

use App\Core\Tenancy\EmpresaContext;
use App\Http\Controllers\Controller;
use App\Models\Comprobante;
use App\Modules\Cuentas\Services\Cobranzas;
use App\Modules\Cuentas\Services\Pagos;
use App\Modules\Reportes\Services\ReporteVentas;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Cada bloque sale solo si el usuario tiene el permiso del módulo. Sin reportes comerciales, solo ve sus propias ventas. */
final class DashboardController extends Controller
{
    private const DIAS_SERIE = 30;

    public function __invoke(Request $request, ReporteVentas $reporte, Cobranzas $cobranzas, Pagos $pagos): JsonResponse
    {
        $user = $request->user();
        $propias = ! $user->can('reportes.comerciales');
        $uid = $propias ? $user->id : null;
        $hoy = today();
        $ventas = fn ($desde, $hasta) => $reporte->base($desde->toDateString(), $hasta->toDateString(), userId: $uid);
        $resumen = fn ($desde, $hasta) => array_intersect_key($reporte->totales($ventas($desde, $hasta)), array_flip(['documentos', 'total']));

        $porDia = collect($reporte->filas($ventas($hoy->copy()->subDays(self::DIAS_SERIE - 1), $hoy), 'dia', self::DIAS_SERIE))
            ->mapWithKeys(fn (array $f) => [substr((string) $f['clave'], 0, 10) => $f['total']]);
        $serie = collect(range(self::DIAS_SERIE - 1, 0))->map(function (int $n) use ($hoy, $porDia) {
            $fecha = $hoy->copy()->subDays($n)->toDateString();

            return ['fecha' => $fecha, 'total' => $porDia[$fecha] ?? '0.00'];
        });
        $mes = $ventas($hoy->copy()->startOfMonth(), $hoy);
        $top = fn (string $agrupar) => array_map(fn (array $f) => array_intersect_key($f, array_flip(['clave', 'nombre', 'cantidad', 'unidad', 'documentos', 'total'])),
            $reporte->filas(clone $mes, $agrupar, 5));

        return response()->json(['data' => [
            'alcance' => $propias ? 'propias' : 'empresa',
            'hoy' => $resumen($hoy, $hoy),
            'mes' => $resumen($hoy->copy()->startOfMonth(), $hoy),
            // Del día 1 al mismo día del mes anterior, para comparar periodos iguales
            'mes_anterior' => $resumen($hoy->copy()->subMonthNoOverflow()->startOfMonth(), $hoy->copy()->subMonthNoOverflow()),
            'serie' => $serie,
            'top_productos' => $top('producto'),
            'top_clientes' => $top('cliente'),
            'por_cobrar' => $user->can('cuentas.ver') ? array_intersect_key($cobranzas->resumen(), array_flip(['total', 'vencido', 'documentos'])) : null,
            'por_pagar' => $user->can('cuentas.ver') ? array_intersect_key($pagos->resumen(), array_flip(['total', 'vencido', 'documentos'])) : null,
            'stock_bajo' => $user->can('inventario.ver') ? $this->stockBajo() : null,
            'sunat' => $user->can('facturacion.ver') ? $this->sunat() : null,
        ]]);
    }

    /** @return array{cantidad: int, productos: list<array<string, mixed>>} bienes activos con stock mínimo y total en almacenes por debajo o igual */
    private function stockBajo(): array
    {
        $q = DB::table('productos as p')
            ->leftJoin('stocks as s', 's.producto_id', '=', 'p.id')
            ->where('p.empresa_id', app(EmpresaContext::class)->require()->id)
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

    /** @return array{por_atender: int, en_proceso: int} */
    private function sunat(): array
    {
        $q = Comprobante::query()->where('estado', 'emitido');

        return [
            'por_atender' => (clone $q)->whereIn('sunat_estado', [Comprobante::ERROR, Comprobante::RECHAZADO])->count(),
            'en_proceso' => (clone $q)->whereIn('sunat_estado', [Comprobante::POR_ENVIAR, Comprobante::ENVIADO, Comprobante::PENDIENTE])->count(),
        ];
    }
}
