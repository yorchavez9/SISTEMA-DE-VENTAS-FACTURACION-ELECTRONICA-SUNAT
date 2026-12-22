<?php

namespace App\Modules\Reportes\Http\Controllers;

use App\Core\Tenancy\EmpresaContext;
use App\Http\Controllers\Controller;
use App\Models\Almacen;
use App\Modules\Reportes\Services\KardexSunat;
use App\Modules\Reportes\Support\HojaExcel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Formato 13.1 SUNAT: registro de inventario permanente valorizado, por almacén y mes. */
final class ReporteKardexController extends Controller
{
    private const MAXIMO = 1000;

    public const COLUMNAS = [
        'codigo' => 'Código de existencia', 'descripcion' => 'Descripción', 'unidad' => 'Unidad de medida (Tabla 6)',
        'fecha' => 'Fecha', 'tipo_documento' => 'Tipo de documento (Tabla 10)', 'serie' => 'Serie', 'numero' => 'Número',
        'tipo_operacion' => 'Tipo de operación (Tabla 12)', 'operacion' => 'Operación',
        'entrada_cantidad' => 'Entradas: cantidad', 'entrada_costo_unitario' => 'Entradas: costo unitario', 'entrada_costo_total' => 'Entradas: costo total',
        'salida_cantidad' => 'Salidas: cantidad', 'salida_costo_unitario' => 'Salidas: costo unitario', 'salida_costo_total' => 'Salidas: costo total',
        'saldo_cantidad' => 'Saldo final: cantidad', 'saldo_costo_unitario' => 'Saldo final: costo unitario', 'saldo_costo_total' => 'Saldo final: costo total',
    ];

    public function __construct(private readonly EmpresaContext $context) {}

    public function index(Request $request, KardexSunat $kardex): JsonResponse
    {
        $f = $this->filtros($request, false);
        // Sin almacén: solo la lista de almacenes, para elegir.
        $filas = isset($f['almacen_id']) ? $kardex->filas($f['periodo'], (int) $f['almacen_id'], $f['producto_id'] ?? null, self::MAXIMO) : [];

        return response()->json(['data' => [
            'filas' => array_slice($filas, 0, self::MAXIMO), 'truncado' => count($filas) > self::MAXIMO,
            'almacenes' => Almacen::query()->with('sucursal:id,nombre,cod_local')->orderBy('nombre')->get(['id', 'nombre', 'sucursal_id']),
        ]]);
    }

    public function excel(Request $request, KardexSunat $kardex): BinaryFileResponse
    {
        $f = $this->filtros($request);
        $filas = $kardex->filas($f['periodo'], (int) $f['almacen_id'], $f['producto_id'] ?? null, ReporteVentasController::FILAS_EXCEL);
        ReporteVentasController::exigirLimite($filas);
        $empresa = $this->context->require();
        $almacen = Almacen::query()->with('sucursal')->findOrFail($f['almacen_id']);

        return HojaExcel::descargar("formato-13-1-{$f['periodo']}-{$almacen->id}.xlsx", 'Formato 13.1', self::COLUMNAS, $filas,
            array_values(array_filter(array_keys(self::COLUMNAS), fn ($c) => str_contains($c, 'cantidad') || str_contains($c, 'costo'))), [
                ['FORMATO 13.1', 'REGISTRO DE INVENTARIO PERMANENTE VALORIZADO - DETALLE DEL INVENTARIO VALORIZADO'],
                ['PERÍODO', str_replace('-', '', $f['periodo'])],
                ['RUC', $empresa->ruc],
                ['APELLIDOS Y NOMBRES, DENOMINACIÓN O RAZÓN SOCIAL', $empresa->razon_social],
                ['ESTABLECIMIENTO', trim(($almacen->sucursal->cod_local ? $almacen->sucursal->cod_local.' - ' : '').$almacen->sucursal->nombre.' / '.$almacen->nombre)],
                ['MÉTODO DE VALUACIÓN', 'PROMEDIO PONDERADO'],
            ]);
    }

    /** @return array<string, mixed> */
    private function filtros(Request $request, bool $conAlmacen = true): array
    {
        $empresa = $this->context->id();

        return $request->validate([
            'periodo' => ['required', 'date_format:Y-m', 'before_or_equal:'.now()->format('Y-m')],
            'almacen_id' => [$conAlmacen ? 'required' : 'nullable', 'integer', Rule::exists('almacenes', 'id')->where('empresa_id', $empresa)],
            'producto_id' => ['nullable', 'integer', Rule::exists('productos', 'id')->where('empresa_id', $empresa)],
        ]);
    }
}
