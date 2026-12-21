<?php

namespace App\Modules\Ventas\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Http\Controllers\Controller;
use App\Integrations\SunatApi\Exceptions\ApiFacturacionException;
use App\Models\Baja;
use App\Modules\Ventas\Jobs\ProcesarBaja;
use App\Modules\Ventas\Services\GestorBajas;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Response;

final class BajaController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        return JsonResource::collection(ListQuery::paginate(
            Baja::query()->with(['usuario:id,name', 'comprobante:id,numero,tipo_comprobante,fecha_emision,cliente_nombre,total']),
            $request, ['motivo', 'identificador'], ['id'], '-id'));
    }

    public function store(Request $request, int $id, GestorBajas $bajas): JsonResponse
    {
        $d = $request->validate(['motivo' => ['required', 'string', 'min:3', 'max:100']]);

        return response()->json(['data' => $bajas->solicitar($id, $d['motivo'], $request->user())], 201);
    }

    public function consultar(int $id): JsonResponse
    {
        $baja = Baja::findOrFail($id);
        abort_unless(in_array($baja->estado, Baja::EN_CURSO, true), 422, 'Esta baja ya terminó.');
        ProcesarBaja::dispatch($baja->empresa_id, $baja->id);

        return response()->json(['data' => $baja->refresh()]);
    }

    public function archivo(int $id, string $archivo, GestorBajas $bajas): Response
    {
        $baja = Baja::findOrFail($id);
        abort_if($baja->api_id === null, 422, 'La baja todavía no se envió a la API.');
        $r = ApiFacturacionException::exigir($bajas->api()->archivo($baja, $archivo));
        abort_if(str_contains((string) $r->contentType, 'json'), 422, 'La API todavía no tiene ese archivo.');
        [$tipo, $extension] = ['xml' => ['application/xml', 'xml'], 'cdr' => ['application/zip', 'zip']][$archivo];

        return response($r->cuerpo, 200, [
            'Content-Type' => $tipo, 'X-Content-Type-Options' => 'nosniff', 'Content-Disposition' => "attachment; filename=\"baja-{$baja->id}.{$extension}\"",
        ]);
    }
}
