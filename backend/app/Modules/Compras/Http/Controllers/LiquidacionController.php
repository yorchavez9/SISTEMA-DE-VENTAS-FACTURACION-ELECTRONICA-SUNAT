<?php

namespace App\Modules\Compras\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Core\Tenancy\EmpresaContext;
use App\Http\Controllers\Controller;
use App\Integrations\SunatApi\Exceptions\ApiFacturacionException;
use App\Integrations\SunatApi\Resources\LiquidacionApi;
use App\Integrations\SunatApi\SunatApiFactory;
use App\Models\Almacen;
use App\Models\CajaMovimiento;
use App\Models\EmpresaIntegracion;
use App\Models\LiquidacionCompra;
use App\Models\Serie;
use App\Modules\Compras\Jobs\ProcesarLiquidacion;
use App\Modules\Compras\Services\EmisorLiquidacion;
use App\Modules\Compras\Services\RegistrarLiquidacion;
use App\Modules\Organizacion\Support\AlmacenesPermitidos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

/** Liquidaciones de compra (tipo 04): compras a vendedores sin RUC. */
final class LiquidacionController extends Controller
{
    public function __construct(private readonly EmpresaContext $context) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $f = $request->validate(['sunat_estado' => ['nullable', Rule::in(LiquidacionCompra::ESTADOS)]]);
        $query = LiquidacionCompra::query()->with('almacen:id,nombre')->when($f['sunat_estado'] ?? null, fn ($q, $v) => $q->where('sunat_estado', $v));
        $buscar = trim((string) $request->query('search', ''));
        if (preg_match('/^(L[A-Z0-9]{3})-0*(\d{1,8})$/i', $buscar, $m)) {
            $query->where('serie', strtoupper($m[1]))->where('correlativo', (int) $m[2]);
            $request->query->remove('search');
        }

        return JsonResource::collection(ListQuery::paginate($query, $request, ['vendedor_nombre', 'vendedor_num_doc'], ['id', 'fecha_emision'], '-id'));
    }

    /** Lo que necesita el formulario: series L, almacenes permitidos y el lugar por defecto (el de su sucursal). */
    public function opciones(Request $request, AlmacenesPermitidos $permitidos): JsonResponse
    {
        $almacenes = $permitidos->filtrar($request->user(), Almacen::query()->where('activo', true)->with('sucursal:id,direccion,ubigeo')->orderBy('nombre')->get());

        return response()->json(['data' => [
            'puede_emitir' => (bool) EmpresaIntegracion::query()->first()?->estaVerificada() && $this->context->require()->tax_regime !== 'rus',
            'series' => Serie::query()->where('tipo_comprobante', LiquidacionCompra::TIPO)->where('activo', true)->whereNotNull('api_serie_id')
                ->orderBy('serie')->get(['id', 'sucursal_id', 'serie']),
            'almacenes' => $almacenes->map(fn (Almacen $a) => [
                'id' => $a->id, 'nombre' => $a->nombre, 'sucursal_id' => $a->sucursal_id,
                'direccion' => $a->sucursal?->direccion, 'ubigeo' => $a->sucursal?->ubigeo,
            ])->values(),
        ]]);
    }

    public function store(Request $request, RegistrarLiquidacion $liquidaciones): JsonResponse
    {
        $empresaId = $this->context->id();
        $d = $request->validate([
            'serie_id' => ['required', 'integer'],
            'almacen_id' => ['required', 'integer', Rule::exists('almacenes', 'id')->where('empresa_id', $empresaId)->where('activo', true)],
            'tercero_id' => ['required', 'integer', Rule::exists('terceros', 'id')->where('empresa_id', $empresaId)],
            'lugar_direccion' => ['required', 'string', 'min:3', 'max:200'],
            'lugar_ubigeo' => ['required', 'digits:6'],
            'observacion' => ['nullable', 'string', 'max:250'],
            'items' => ['required', 'array', 'list', 'min:1', 'max:200'],
            'items.*.producto_id' => ['required', 'integer', 'distinct', Rule::exists('productos', 'id')->where('empresa_id', $empresaId)],
            'items.*.cantidad' => ['required', 'numeric', 'decimal:0,6', 'gt:0', 'max:999999999'],
            'items.*.valor_unitario' => ['required', 'numeric', 'decimal:0,6', 'gt:0', 'max:999999999'],
        ], [], [
            'serie_id' => 'serie', 'almacen_id' => 'almacén', 'tercero_id' => 'vendedor', 'lugar_direccion' => 'dirección de la operación',
            'lugar_ubigeo' => 'ubigeo de la operación', 'items.*.cantidad' => 'cantidad', 'items.*.valor_unitario' => 'valor unitario',
        ]);

        return response()->json(['data' => $liquidaciones->crear($d, $request->user())->load('items')], 201);
    }

    public function show(int $id, EmisorLiquidacion $emisor): JsonResponse
    {
        $l = LiquidacionCompra::query()->with('items')->findOrFail($id);
        // Con la cola síncrona nadie vuelve a consultar: se consulta al mirarla, como mucho cada 5 segundos.
        if (in_array($l->sunat_estado, [LiquidacionCompra::ENVIADO, LiquidacionCompra::ANULANDO], true) && Cache::add("liquidacion-estado:{$l->id}", true, 5)) {
            rescue(fn () => $emisor->procesar($l), report: false);
        }

        return response()->json(['data' => $l->refresh()->load(['items', 'almacen:id,nombre', 'usuario:id,name', 'pagos:id,liquidacion_compra_id,metodo,monto,referencia,created_at'])]);
    }

    /** Vuelve a enviar una que la API no recibió o rechazó por sus datos, después de revisar el motivo. */
    public function reintentar(int $id): JsonResponse
    {
        $l = LiquidacionCompra::query()->findOrFail($id);
        abort_unless(in_array($l->sunat_estado, [LiquidacionCompra::ERROR, LiquidacionCompra::POR_ENVIAR], true) && $l->api_id === null, 422, 'Esta liquidación no está pendiente de envío.');
        $l->update(['sunat_estado' => LiquidacionCompra::POR_ENVIAR, 'envio_error' => null]);
        ProcesarLiquidacion::dispatch($l->empresa_id, $l->id);

        return response()->json(['data' => $l->refresh()]);
    }

    public function pagar(Request $request, int $id, RegistrarLiquidacion $liquidaciones): JsonResponse
    {
        $d = $request->validate(['metodo' => ['required', Rule::in(CajaMovimiento::METODOS)], 'referencia' => ['nullable', 'string', 'max:60']]);

        return response()->json(['data' => $liquidaciones->pagar($id, $d['metodo'], $d['referencia'] ?? null, $request->user())]);
    }

    public function revertir(Request $request, int $id, RegistrarLiquidacion $liquidaciones, EmisorLiquidacion $emisor): JsonResponse
    {
        $d = $request->validate([
            'causal' => ['required', Rule::in(array_keys(LiquidacionCompra::CAUSALES))],
            'motivo' => ['required', 'string', 'min:5', 'max:250'],
        ]);

        return response()->json(['data' => $liquidaciones->revertir($id, $d['causal'], $d['motivo'], $request->user(), $emisor->api())]);
    }

    /** IGV y renta retenidos en el periodo según la API, para el Formulario 617, y las liquidaciones del sistema en ese periodo. */
    public function retenciones(Request $request, SunatApiFactory $factory): JsonResponse
    {
        $periodo = $request->validate(['periodo' => ['required', 'date_format:Y-m']])['periodo'];
        $r = ApiFacturacionException::exigir(LiquidacionApi::reporteRetenciones($factory->actual(), $periodo));
        $locales = LiquidacionCompra::query()->where('fecha_emision', 'like', "{$periodo}-%")
            ->whereIn('sunat_estado', [LiquidacionCompra::ACEPTADO, LiquidacionCompra::ANULANDO])->orderBy('id')
            ->get(['id', 'serie', 'correlativo', 'fecha_emision', 'vendedor_num_doc', 'vendedor_nombre', 'gravadas', 'igv', 'renta', 'neto', 'sunat_estado']);

        return response()->json(['data' => [
            'totales' => $r->dato('totales'), 'nota' => $r->dato('nota'), 'liquidaciones' => $locales,
        ]]);
    }

    public function descartar(Request $request, int $id, RegistrarLiquidacion $liquidaciones): JsonResponse
    {
        return response()->json(['data' => $liquidaciones->descartar($id, $request->user())]);
    }

    public function archivo(int $id, string $archivo, EmisorLiquidacion $emisor): Response
    {
        $l = LiquidacionCompra::query()->findOrFail($id);
        abort_if($l->api_id === null, 422, 'La liquidación todavía no está en la API.');
        $r = ApiFacturacionException::exigir($emisor->api()->archivo($l, $archivo));
        abort_if(str_contains((string) $r->contentType, 'json'), 422, 'La API todavía no tiene ese archivo.');
        [$tipo, $extension] = ['pdf' => ['application/pdf', 'pdf'], 'xml' => ['application/xml', 'xml'], 'cdr' => ['application/zip', 'zip']][$archivo];

        return response($r->cuerpo, 200, [
            'Content-Type' => $tipo, 'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => ($archivo === 'pdf' ? 'inline' : 'attachment')."; filename=\"{$l->numero}.{$extension}\"",
        ]);
    }
}
