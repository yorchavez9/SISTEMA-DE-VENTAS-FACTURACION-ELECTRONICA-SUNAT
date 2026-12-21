<?php

namespace App\Modules\Ventas\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Integrations\SunatApi\Exceptions\ApiFacturacionException;
use App\Integrations\SunatApi\Resources\ConsultaCpeApi;
use App\Integrations\SunatApi\SunatApiFactory;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Consulta en SUNAT de un comprobante propio o de un proveedor: su estado (CPE) o su constancia (CDR).
 * La respuesta se devuelve tal cual: su formato no está documentado.
 */
final class ConsultaCpeController extends Controller
{
    private const TIPOS = ['01', '03', '07', '08'];

    public function estado(Request $request, SunatApiFactory $factory): JsonResponse
    {
        $d = $request->validate([
            ...$this->reglas(),
            'fecha_emision' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'monto' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999999'],
        ]);
        $r = ApiFacturacionException::exigir((new ConsultaCpeApi($factory->actual()))->estado([
            'ruc_emisor' => $d['ruc_emisor'], 'tipo_doc' => $d['tipo_doc'], 'serie' => strtoupper($d['serie']), 'correlativo' => (int) $d['correlativo'],
            'fecha_emision' => CarbonImmutable::parse($d['fecha_emision'])->format('d/m/Y'), 'monto' => number_format((float) $d['monto'], 2, '.', ''),
        ]));

        return response()->json(['data' => $r->datos]);
    }

    public function cdr(Request $request, SunatApiFactory $factory): JsonResponse
    {
        $d = $request->validate($this->reglas());
        $r = ApiFacturacionException::exigir((new ConsultaCpeApi($factory->actual()))->cdr([
            'ruc_emisor' => $d['ruc_emisor'], 'tipo_documento' => $d['tipo_doc'], 'serie' => strtoupper($d['serie']), 'correlativo' => (string) (int) $d['correlativo'],
        ]));
        // Respuesta real cuando SUNAT no la entrega: {success: false, error_code, error_message}.
        if (($r->datos['success'] ?? null) === false) {
            abort(422, 'SUNAT no devolvió el CDR: '.(is_string($r->datos['error_message'] ?? null) ? $r->datos['error_message'] : 'sin detalle').
                (is_string($r->datos['error_code'] ?? null) ? " ({$r->datos['error_code']})." : '.'));
        }

        return response()->json(['data' => $r->datos]);
    }

    /** @return array<string, list<mixed>> */
    private function reglas(): array
    {
        return [
            'ruc_emisor' => ['required', 'regex:/^(10|15|16|17|20)\d{9}$/'],
            'tipo_doc' => ['required', Rule::in(self::TIPOS)],
            'serie' => ['required', 'regex:/^[A-Za-z0-9]{4}$/'],
            'correlativo' => ['required', 'integer', 'min:1', 'max:99999999'],
        ];
    }
}
