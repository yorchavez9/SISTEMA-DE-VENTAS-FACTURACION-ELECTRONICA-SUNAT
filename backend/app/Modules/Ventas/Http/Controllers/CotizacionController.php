<?php

namespace App\Modules\Ventas\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Core\Tenancy\EmpresaContext;
use App\Http\Controllers\Controller;
use App\Models\Cotizacion;
use App\Models\ListaPrecio;
use App\Modules\Ventas\Http\Support\PdfInterno;
use App\Modules\Ventas\Services\Cotizaciones;
use App\Modules\Ventas\Services\PreparadorVenta;
use App\Modules\Ventas\Services\RegistroInterno;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

final class CotizacionController extends Controller
{
    public function __construct(private readonly Cotizaciones $cotizaciones, private readonly EmpresaContext $context) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $situacion = $request->validate(['situacion' => ['nullable', Rule::in(Cotizacion::SITUACIONES)]])['situacion'] ?? null;
        $query = Cotizacion::query()->with(['usuario:id,name', 'comprobante:id,cotizacion_id,numero'])->when($situacion, fn ($q, $v) => $q->enSituacion($v));
        $pagina = ListQuery::paginate($query, $request, ['numero', 'cliente_nombre', 'cliente_num_doc'], ['numero', 'valida_hasta', 'total'], '-numero');

        return JsonResource::collection($pagina->through(fn (Cotizacion $c) => $c->setAttribute('situacion', $c->situacion())));
    }

    public function opciones(): JsonResponse
    {
        return response()->json(['data' => ['listas_precio' => ListaPrecio::query()->orderBy('nombre')->get(['id', 'nombre'])]]);
    }

    /** También la abre quien va a facturarla. */
    public function show(Request $request, int $id): JsonResponse
    {
        abort_unless($request->user()->canAny(['cotizaciones.ver', 'ventas.crear']), 403);

        return $this->responder($id);
    }

    public function calcular(Request $request, PreparadorVenta $preparador): JsonResponse
    {
        $c = $preparador->cotizar($request->all(), $request->user(), completa: false);

        return response()->json(['data' => [...$c['cabecera'], 'detraccion' => null, 'lineas' => array_column($c['items'], 'total')]]);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->responder($this->cotizaciones->crear($request->all(), $request->user())->id, 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        return $this->responder($this->cotizaciones->actualizar($id, $request->all(), $request->user())->id);
    }

    public function estado(Request $request, int $id): JsonResponse
    {
        $estado = $request->validate(['estado' => ['required', Rule::in(Cotizacion::ESTADOS)]])['estado'];
        abort_unless($request->user()->can($estado === 'rechazada' ? 'cotizaciones.anular' : 'cotizaciones.editar'), 403);

        return $this->responder($this->cotizaciones->cambiarEstado($id, $estado)->id);
    }

    /** Reintenta registrarla en la API (o actualizarla) después de un fallo. */
    public function registrar(int $id): JsonResponse
    {
        return $this->responder($this->cotizaciones->registrar(Cotizacion::query()->findOrFail($id))->id);
    }

    /** PDF que genera la API. También lo abre quien va a facturarla. */
    public function pdf(Request $request, int $id, RegistroInterno $registro): Response
    {
        abort_unless($request->user()->canAny(['cotizaciones.ver', 'ventas.crear']), 403);
        $c = Cotizacion::query()->findOrFail($id);

        return PdfInterno::responder($request, $registro, $c, "COT-{$c->numero}");
    }

    private function responder(int $id, int $codigo = 200): JsonResponse
    {
        $c = Cotizacion::query()->with(['items', 'usuario:id,name', 'comprobante:id,cotizacion_id,numero'])->findOrFail($id);

        return response()->json(['data' => [
            ...$c->toArray(), 'situacion' => $c->situacion(),
            // Para el encabezado de la impresión
            'empresa' => $this->context->require()->only(['ruc', 'razon_social', 'nombre_comercial', 'direccion', 'telefono', 'email']),
        ]], $codigo);
    }
}
