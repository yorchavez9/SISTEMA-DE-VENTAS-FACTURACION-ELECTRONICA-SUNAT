<?php

namespace App\Modules\Ventas\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Http\Controllers\Controller;
use App\Integrations\SunatApi\Exceptions\ApiFacturacionException;
use App\Models\Comprobante;
use App\Models\ResumenDiario;
use App\Modules\Ventas\Jobs\ProcesarResumen;
use App\Modules\Ventas\Services\ResumenBoletas;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Response;

final class ResumenController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        return JsonResource::collection(ListQuery::paginate(
            ResumenDiario::query()->with('usuario:id,name'), $request, [], ['id', 'fecha_resumen'], '-id'));
    }

    public function show(int $id): JsonResponse
    {
        return response()->json(['data' => $this->cargar($id)]);
    }

    /** Fechas con boletas que esperan resumen. */
    public function pendientes(): JsonResponse
    {
        $limite = today()->subDays(ResumenBoletas::PLAZO_DIAS)->toDateString();
        $grupos = ResumenBoletas::pendientes(Comprobante::query())->toBase()
            ->selectRaw('fecha_emision, count(*) as cantidad, sum(total) as total')->groupBy('fecha_emision')->orderBy('fecha_emision')->get();

        return response()->json(['data' => $grupos->map(fn ($g) => [
            'fecha' => $fecha = substr($g->fecha_emision, 0, 10), 'cantidad' => (int) $g->cantidad, 'total' => (string) $g->total,
            'vencido' => $fecha < $limite,
        ])]);
    }

    public function store(Request $request, ResumenBoletas $resumenes): JsonResponse
    {
        $d = $request->validate(['fecha' => ['required', 'date_format:Y-m-d']]);
        abort_if($d['fecha'] < today()->subDays(ResumenBoletas::PLAZO_DIAS)->toDateString(), 422,
            'Pasaron más de '.ResumenBoletas::PLAZO_DIAS.' días desde la emisión: SUNAT ya no acepta ese resumen.');

        return response()->json(['data' => $resumenes->generar($d['fecha'], $request->user()->id)], 201);
    }

    /** Vuelve a consultar uno que sigue en proceso. */
    public function consultar(int $id): JsonResponse
    {
        $r = ResumenDiario::findOrFail($id);
        ProcesarResumen::dispatch($r->empresa_id, $r->id);

        return response()->json(['data' => $this->cargar($id)]);
    }

    public function archivo(int $id, string $archivo, ResumenBoletas $resumenes): Response
    {
        $r = ResumenDiario::findOrFail($id);
        abort_if($r->api_id === null, 422, 'La API no informó el identificador de este resumen.');
        $e = ApiFacturacionException::exigir($resumenes->api()->archivo($r, $archivo));
        abort_if(str_contains((string) $e->contentType, 'json'), 422, 'La API todavía no tiene ese archivo.');
        [$tipo, $extension] = $archivo === 'xml' ? ['application/xml', 'xml'] : ['application/zip', 'zip'];

        return response($e->cuerpo, 200, [
            'Content-Type' => $tipo, 'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => "attachment; filename=\"resumen-{$r->fecha_resumen->toDateString()}-{$r->id}.{$extension}\"",
        ]);
    }

    private function cargar(int $id): ResumenDiario
    {
        return ResumenDiario::query()
            ->with(['usuario:id,name', 'boletas:id,resumen_id,numero,cliente_nombre,total,sunat_estado,sunat_mensaje'])->findOrFail($id);
    }
}
