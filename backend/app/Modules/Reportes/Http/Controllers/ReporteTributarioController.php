<?php

namespace App\Modules\Reportes\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Integrations\SunatApi\Exceptions\ApiFacturacionException;
use App\Integrations\SunatApi\Resources\ReporteApi;
use App\Integrations\SunatApi\SunatApiFactory;
use App\Modules\Reportes\Support\Periodo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Reportes de la API de facturación: son el registro de lo que llegó a SUNAT, no de las ventas del sistema
 * (no incluyen notas de venta, y sí documentos emitidos fuera de este sistema con la misma cuenta de la API).
 */
final class ReporteTributarioController extends Controller
{
    public function show(Request $request, string $reporte, SunatApiFactory $factory): JsonResponse
    {
        abort_unless(in_array($reporte, ReporteApi::REPORTES, true), 404);
        $r = ApiFacturacionException::exigir((new ReporteApi($factory->actual()))->consultar($reporte, $this->filtros($request, $reporte)));

        return response()->json(['data' => $r->datos]);
    }

    public function registroVentasExcel(Request $request, SunatApiFactory $factory): Response
    {
        $filtros = $this->filtros($request, 'registro-ventas');
        $r = ApiFacturacionException::exigir((new ReporteApi($factory->actual()))->registroVentasExcel($filtros));
        abort_if(str_contains((string) $r->contentType, 'json'), 422, 'La API no devolvió el archivo.');

        return response($r->cuerpo, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => "attachment; filename=\"registro-ventas-{$filtros['fecha_desde']}-al-{$filtros['fecha_hasta']}.xlsx\"",
        ]);
    }

    public function exportarZip(Request $request, SunatApiFactory $factory): Response
    {
        $f = Periodo::validar($request, ['documentos' => ['required', Rule::in(ReporteApi::DOCUMENTOS_ZIP)]]);
        $r = (new ReporteApi($factory->actual()))->exportarZip($f['desde'], $f['hasta'], $f['documentos']);
        abort_if($r->status === null, 503, 'La API de facturación cortó la descarga del archivo. Pruebe con un rango de fechas más corto; si se repite, avise al proveedor de la API.');
        abort_if($r->status === 404, 422, 'La API no tiene archivos de ese tipo en el rango elegido.');
        ApiFacturacionException::exigir($r);
        abort_if(str_contains((string) $r->contentType, 'json') || ! str_starts_with($r->cuerpo, 'PK'), 422, 'La API no devolvió un archivo ZIP.');

        return response($r->cuerpo, 200, [
            'Content-Type' => 'application/zip', 'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => "attachment; filename=\"{$f['documentos']}-{$f['desde']}-al-{$f['hasta']}.zip\"",
        ]);
    }

    /** @return array<string, mixed> parámetros con los nombres de la API */
    private function filtros(Request $request, string $reporte): array
    {
        $f = Periodo::validar($request, [
            'tipos' => ['nullable', 'array', 'list'],
            'tipos.*' => ['distinct', Rule::in(['01', '03', '07', '08'])],
            'estado_sunat' => ['nullable', Rule::in(['pendiente', 'enviado', 'aceptado', 'rechazado'])],
            'client_num_doc' => [$reporte === 'por-cliente' ? 'required' : 'nullable', 'string', 'regex:/^(\d{8}|\d{11}|[A-Za-z0-9]{1,15})$/'],
        ]);

        return array_filter([
            'fecha_desde' => $f['desde'], 'fecha_hasta' => $f['hasta'],
            // Solo el registro de ventas documenta tipos[] y estado_sunat
            'tipos' => $reporte === 'registro-ventas' ? ($f['tipos'] ?? null) : null,
            'estado_sunat' => $reporte === 'registro-ventas' ? ($f['estado_sunat'] ?? null) : null,
            'client_num_doc' => $reporte === 'por-cliente' ? $f['client_num_doc'] : null,
        ]);
    }
}
