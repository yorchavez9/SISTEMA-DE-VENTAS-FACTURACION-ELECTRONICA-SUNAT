<?php

namespace App\Modules\Reportes\Http\Controllers;

use App\Core\Tenancy\EmpresaContext;
use App\Http\Controllers\Controller;
use App\Models\Comprobante;
use App\Models\Sucursal;
use App\Modules\Cuentas\Services\Cobranzas;
use App\Modules\Cuentas\Services\Pagos;
use App\Modules\Reportes\Services\Tablero;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Dashboard: indicadores del periodo elegido comparados con el periodo anterior de igual duración.
 * Cada bloque sale solo si el usuario tiene el permiso del módulo. Sin reportes comerciales, solo ve sus propias ventas.
 */
final class DashboardController extends Controller
{
    public function __invoke(Request $request, Tablero $tablero, Cobranzas $cobranzas, Pagos $pagos): JsonResponse
    {
        $user = $request->user();
        $hoy = CarbonImmutable::today();
        $f = $request->validate([
            'desde' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'hasta' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:desde', 'before_or_equal:today'],
            'sucursal_id' => ['nullable', 'integer', Rule::exists('sucursales', 'id')->where('empresa_id', app(EmpresaContext::class)->require()->id)],
            'tipo' => ['nullable', Rule::in([Comprobante::FACTURA, Comprobante::BOLETA, Comprobante::NOTA_VENTA])],
            'moneda' => ['nullable', Rule::in([Comprobante::SOLES, Comprobante::DOLARES])],
        ]);
        $desde = isset($f['desde']) ? CarbonImmutable::parse($f['desde']) : $hoy->startOfMonth();
        $hasta = isset($f['hasta']) ? CarbonImmutable::parse($f['hasta']) : $hoy;
        if ($desde->addYear()->lte($hasta)) {
            throw ValidationException::withMessages(['hasta' => 'El rango no puede superar un año.']);
        }
        // Periodo anterior: los mismos días, justo antes.
        $dias = (int) $desde->diffInDays($hasta) + 1;
        $antes = [$desde->subDays($dias), $desde->subDay()];

        $propias = ! $user->can('reportes.comerciales');
        $tablero->filtrar(['sucursal_id' => $f['sucursal_id'] ?? null, 'tipo' => $f['tipo'] ?? null, 'moneda' => $f['moneda'] ?? null, 'user_id' => $propias ? $user->id : null]);
        $puede = fn (string $permiso) => $user->can($permiso);
        $costos = $puede('productos.ver_costos');
        // Sin permiso de costos no viajan costo ni utilidad.
        $sinCostos = fn (array $f) => $costos ? $f : array_diff_key($f, array_flip(['costo', 'utilidad', 'sin_costo']));

        return response()->json(['data' => [
            'alcance' => $propias ? 'propias' : 'empresa',
            'con_costos' => $costos,
            'periodo' => ['desde' => $desde->toDateString(), 'hasta' => $hasta->toDateString(), 'anterior_desde' => $antes[0]->toDateString(), 'anterior_hasta' => $antes[1]->toDateString()],
            'actualizado' => now()->toIso8601String(),
            'sucursales' => Sucursal::query()->where('activo', true)->orderBy('nombre')->get(['id', 'nombre']),
            'ventas' => ['actual' => $sinCostos($tablero->totalesVentas($desde, $hasta)), 'anterior' => $sinCostos($tablero->totalesVentas(...$antes))],
            // A la fecha, cada uno contra el tramo equivalente anterior (ayer, semana, mes y año pasados hasta el mismo día).
            'acumulados' => [
                'hoy' => $this->acumulado($tablero, $hoy, $hoy, $hoy->subDay(), $hoy->subDay()),
                'semana' => $this->acumulado($tablero, $hoy->startOfWeek(), $hoy, $hoy->startOfWeek()->subWeek(), $hoy->subWeek()),
                'mes' => $this->acumulado($tablero, $hoy->startOfMonth(), $hoy, $hoy->subMonthNoOverflow()->startOfMonth(), $hoy->subMonthNoOverflow()),
                'anio' => $this->acumulado($tablero, $hoy->startOfYear(), $hoy, $hoy->subYear()->startOfYear(), $hoy->subYear()),
            ],
            'serie' => $tablero->serie($desde, $hasta, $puede('compras.ver')),
            'por_tipo' => $tablero->porTipo($desde, $hasta),
            'top_productos' => array_map($sinCostos, $tablero->top($desde, $hasta, 'producto', 6)),
            'top_clientes' => $tablero->top($desde, $hasta, 'cliente', 5),
            'categorias' => $tablero->categorias($desde, $hasta, 6),
            'por_sucursal' => $propias ? null : $tablero->top($desde, $hasta, 'sucursal', 8),
            'metodos' => $tablero->metodos($desde, $hasta),
            'compras' => $puede('compras.ver') ? ['actual' => $tablero->totalesCompras($desde, $hasta), 'anterior' => $tablero->totalesCompras(...$antes)] : null,
            'sunat' => $puede('facturacion.ver') ? [...$tablero->sunat($desde, $hasta), 'por_atender' => $tablero->porAtender()] : null,
            'por_cobrar' => $puede('cuentas.ver') ? array_intersect_key($cobranzas->resumen(), array_flip(['total', 'vencido', 'documentos'])) : null,
            'por_pagar' => $puede('cuentas.ver') ? array_intersect_key($pagos->resumen(), array_flip(['total', 'vencido', 'documentos'])) : null,
            'stock_bajo' => $puede('inventario.ver') ? $tablero->stockBajo() : null,
            'recientes' => $puede('ventas.ver') ? $tablero->recientes(6) : null,
        ]]);
    }

    /** @return array{total: string, anterior: string, documentos: int} */
    private function acumulado(Tablero $t, CarbonImmutable $desde, CarbonImmutable $hasta, CarbonImmutable $antesDesde, CarbonImmutable $antesHasta): array
    {
        $actual = $t->totalesVentas($desde, $hasta);

        return ['total' => $actual['total'], 'documentos' => $actual['documentos'], 'anterior' => $t->totalesVentas($antesDesde, $antesHasta)['total']];
    }
}
