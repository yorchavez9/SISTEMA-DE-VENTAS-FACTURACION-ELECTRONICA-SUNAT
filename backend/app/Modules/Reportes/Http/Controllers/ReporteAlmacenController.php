<?php

namespace App\Modules\Reportes\Http\Controllers;

use App\Core\Tenancy\EmpresaContext;
use App\Http\Controllers\Controller;
use App\Models\Almacen;
use App\Models\Sucursal;
use App\Modules\Reportes\Services\ReporteCompras;
use App\Modules\Reportes\Services\ReporteInventario;
use App\Modules\Reportes\Support\HojaExcel;
use App\Modules\Reportes\Support\Periodo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Reportes de compras e inventario valorizado. */
final class ReporteAlmacenController extends Controller
{
    private const MAXIMO = ReporteVentasController::FILAS_PANTALLA;

    public function compras(Request $request, ReporteCompras $reporte): JsonResponse
    {
        $f = $this->filtrosCompras($request);
        $base = $reporte->base($f['desde'], $f['hasta'], $f['sucursal_id'] ?? null);
        $filas = $reporte->filas($base, $f['agrupar'], self::MAXIMO + 1);

        return $this->respuesta($filas, $reporte->totales($base), ['sucursales' => Sucursal::query()->orderBy('nombre')->get(['id', 'nombre'])]);
    }

    public function comprasExcel(Request $request, ReporteCompras $reporte): BinaryFileResponse
    {
        $f = $this->filtrosCompras($request);
        $base = $reporte->base($f['desde'], $f['hasta'], $f['sucursal_id'] ?? null);
        $filas = $reporte->filas($base, $f['agrupar'], ReporteVentasController::FILAS_EXCEL + 1);
        ReporteVentasController::exigirLimite($filas);
        $columnas = match ($f['agrupar']) {
            'producto' => ['codigo' => 'Código', 'nombre' => 'Producto', 'unidad' => 'Unidad', 'cantidad' => 'Cantidad'],
            'comprobante' => ['fecha' => 'Fecha', 'nombre' => 'Comprobante', 'proveedor' => 'Proveedor'],
            'proveedor' => ['clave' => 'Documento', 'nombre' => 'Proveedor'],
            'dia' => ['nombre' => 'Día'],
            'mes' => ['nombre' => 'Mes'],
        } + ['documentos' => 'Documentos', 'base' => 'Valor sin IGV', 'igv' => 'IGV', 'total' => 'Total']
          + ($f['agrupar'] === 'producto' ? ['costo' => 'Costo al kardex'] : []);

        return HojaExcel::descargar("compras-por-{$f['agrupar']}-{$f['desde']}-al-{$f['hasta']}.xlsx", 'Compras', $columnas,
            [...$filas, ['nombre' => 'TOTAL', ...$reporte->totales($base)]], ['cantidad', 'documentos', 'base', 'igv', 'total', 'costo']);
    }

    public function inventario(Request $request, ReporteInventario $reporte): JsonResponse
    {
        $f = $this->filtrosInventario($request);
        $base = $reporte->base($f['fecha'], $f['almacen_id'] ?? null);
        $filas = $reporte->filas($base, $f['agrupar'], self::MAXIMO + 1);

        return $this->respuesta($filas, $reporte->totales($base), ['almacenes' => Almacen::query()->orderBy('nombre')->get(['id', 'nombre'])]);
    }

    public function inventarioExcel(Request $request, ReporteInventario $reporte): BinaryFileResponse
    {
        $f = $this->filtrosInventario($request);
        $base = $reporte->base($f['fecha'], $f['almacen_id'] ?? null);
        $filas = $reporte->filas($base, $f['agrupar'], ReporteVentasController::FILAS_EXCEL + 1);
        ReporteVentasController::exigirLimite($filas);
        $columnas = match ($f['agrupar']) {
            'producto' => ['codigo' => 'Código', 'nombre' => 'Producto', 'unidad' => 'Unidad', 'cantidad' => 'Cantidad', 'costo_promedio' => 'Costo promedio'],
            'almacen' => ['nombre' => 'Almacén', 'existencias' => 'Productos'],
            'categoria' => ['nombre' => 'Categoría', 'existencias' => 'Productos'],
        } + ['valor' => 'Valor'];

        return HojaExcel::descargar("inventario-por-{$f['agrupar']}-al-{$f['fecha']}.xlsx", 'Inventario', $columnas,
            [...$filas, ['nombre' => 'TOTAL', ...$reporte->totales($base)]], ['cantidad', 'costo_promedio', 'existencias', 'valor']);
    }

    /**
     * @param  list<array<string, mixed>>  $filas
     * @param  array<string, mixed>  $totales
     * @param  array<string, mixed>  $extra
     */
    private function respuesta(array $filas, array $totales, array $extra): JsonResponse
    {
        return response()->json(['data' => [
            'filas' => array_slice($filas, 0, self::MAXIMO), 'truncado' => count($filas) > self::MAXIMO, 'totales' => $totales, ...$extra,
        ]]);
    }

    /** @return array<string, mixed> */
    private function filtrosCompras(Request $request): array
    {
        return Periodo::validar($request, [
            'agrupar' => ['required', Rule::in(ReporteCompras::AGRUPACIONES)],
            'sucursal_id' => ['nullable', 'integer', Rule::exists('sucursales', 'id')->where('empresa_id', app(EmpresaContext::class)->id())],
        ]);
    }

    /** @return array<string, mixed> */
    private function filtrosInventario(Request $request): array
    {
        return $request->validate([
            'fecha' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'agrupar' => ['required', Rule::in(ReporteInventario::AGRUPACIONES)],
            'almacen_id' => ['nullable', 'integer', Rule::exists('almacenes', 'id')->where('empresa_id', app(EmpresaContext::class)->id())],
        ]);
    }
}
