<?php

namespace App\Modules\Reportes\Http\Controllers;

use App\Core\Tenancy\EmpresaContext;
use App\Http\Controllers\Controller;
use App\Models\Sucursal;
use App\Modules\Reportes\Services\ReporteVentas;
use App\Modules\Reportes\Support\HojaExcel;
use App\Modules\Reportes\Support\Periodo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class ReporteVentasController extends Controller
{
    public const FILAS_PANTALLA = 1000;

    public const FILAS_EXCEL = 50000;

    private const TITULOS = [
        'dia' => 'Día', 'mes' => 'Mes', 'producto' => 'Producto', 'cliente' => 'Cliente', 'vendedor' => 'Vendedor',
        'sucursal' => 'Sucursal', 'comprobante' => 'Comprobante',
    ];

    public function __construct(private readonly ReporteVentas $reporte) {}

    public function index(Request $request): JsonResponse
    {
        $f = $this->validar($request);
        $base = $this->reporte->base($f['desde'], $f['hasta'], $f['sucursal_id'] ?? null);
        $filas = $this->reporte->filas($base, $f['agrupar'], self::FILAS_PANTALLA + 1);
        $costos = $request->user()->can('productos.ver_costos');

        return response()->json(['data' => [
            'filas' => array_map(fn (array $r) => $this->visible($r, $costos), array_slice($filas, 0, self::FILAS_PANTALLA)),
            'truncado' => count($filas) > self::FILAS_PANTALLA,
            'totales' => $this->visible($this->reporte->totales($base), $costos),
            'con_costos' => $costos,
            'sucursales' => Sucursal::query()->orderBy('nombre')->get(['id', 'nombre']),
        ]]);
    }

    public function excel(Request $request): BinaryFileResponse
    {
        $f = $this->validar($request);
        $base = $this->reporte->base($f['desde'], $f['hasta'], $f['sucursal_id'] ?? null);
        $filas = $this->reporte->filas($base, $f['agrupar'], self::FILAS_EXCEL + 1);
        self::exigirLimite($filas);
        $costos = $request->user()->can('productos.ver_costos');

        $columnas = match ($f['agrupar']) {
            'producto' => ['codigo' => 'Código', 'nombre' => 'Producto', 'unidad' => 'Unidad', 'cantidad' => 'Cantidad'],
            'comprobante' => ['fecha' => 'Fecha', 'nombre' => 'Comprobante', 'cliente' => 'Cliente'],
            'cliente' => ['clave' => 'Documento', 'nombre' => 'Cliente'],
            default => ['nombre' => self::TITULOS[$f['agrupar']]],
        } + ['documentos' => 'Documentos', 'base' => 'Valor de venta', 'igv' => 'IGV', 'total' => 'Total']
          + ($costos ? ['costo' => 'Costo', 'utilidad' => 'Utilidad'] : []);

        return HojaExcel::descargar("ventas-por-{$f['agrupar']}-{$f['desde']}-al-{$f['hasta']}.xlsx", 'Ventas', $columnas,
            [...$filas, ['nombre' => 'TOTAL', ...$this->reporte->totales($base)]], ['cantidad', 'documentos', 'base', 'igv', 'total', 'costo', 'utilidad']);
    }

    /** @param array<mixed> $filas */
    public static function exigirLimite(array $filas): void
    {
        if (count($filas) > self::FILAS_EXCEL) {
            throw ValidationException::withMessages(['desde' => 'El reporte supera las '.self::FILAS_EXCEL.' filas. Elija un rango de fechas más corto.']);
        }
    }

    /** @return array<string, mixed> */
    private function validar(Request $request): array
    {
        return Periodo::validar($request, [
            'agrupar' => ['required', Rule::in(ReporteVentas::AGRUPACIONES)],
            'sucursal_id' => ['nullable', 'integer', Rule::exists('sucursales', 'id')->where('empresa_id', app(EmpresaContext::class)->id())],
        ]);
    }

    /**
     * @param  array<string, mixed>  $fila
     * @return array<string, mixed>
     */
    private function visible(array $fila, bool $costos): array
    {
        return $costos ? $fila : array_diff_key($fila, array_flip(['costo', 'utilidad', 'sin_costo']));
    }
}
