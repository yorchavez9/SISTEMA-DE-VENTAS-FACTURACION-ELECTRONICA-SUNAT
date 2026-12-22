<?php

namespace App\Modules\Guias\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Core\Tenancy\EmpresaContext;
use App\Http\Controllers\Controller;
use App\Integrations\SunatApi\Exceptions\ApiFacturacionException;
use App\Models\Almacen;
use App\Models\Comprobante;
use App\Models\EmpresaIntegracion;
use App\Models\Guia;
use App\Models\OperacionInventario;
use App\Models\Serie;
use App\Models\Tercero;
use App\Modules\Guias\Jobs\ProcesarGuia;
use App\Modules\Guias\Services\EmisorGuia;
use App\Modules\Guias\Services\RegistrarGuia;
use App\Modules\Organizacion\Support\AlmacenesPermitidos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

final class GuiaController extends Controller
{
    public function __construct(private readonly EmpresaContext $context) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $f = $request->validate([
            'sunat_estado' => ['nullable', Rule::in(Guia::ESTADOS)],
            'comprobante_id' => ['nullable', 'integer'],
        ]);
        $query = Guia::query()->with(['comprobante:id,numero', 'almacen:id,nombre'])
            ->when($f['sunat_estado'] ?? null, fn ($q, $v) => $q->where('sunat_estado', $v))
            ->when($f['comprobante_id'] ?? null, fn ($q, $v) => $q->where('comprobante_id', $v));
        $buscar = trim((string) $request->query('search', ''));
        if (preg_match('/^([A-Z0-9]{4})-0*(\d{1,8})$/i', $buscar, $m)) {
            $query->where('serie', strtoupper($m[1]))->where('correlativo', (int) $m[2]);
            $request->query->remove('search');
        }

        return JsonResource::collection(ListQuery::paginate($query, $request, ['destinatario_nombre', 'destinatario_num_doc'], ['id', 'fecha_emision', 'fecha_traslado'], '-id'));
    }

    /** Todo lo que necesita el formulario. */
    public function opciones(Request $request, AlmacenesPermitidos $permitidos): JsonResponse
    {
        $i = EmpresaIntegracion::query()->first();

        return response()->json(['data' => [
            'puede_emitir' => (bool) $i?->estaVerificada(),
            'gre_configurado' => (bool) $i?->gre_configurado,
            'empresa' => $this->context->require()->only(['ruc', 'razon_social']),
            'series' => Serie::query()->where('tipo_comprobante', '09')->where('activo', true)->whereNotNull('api_serie_id')
                ->orderBy('serie')->get(['id', 'sucursal_id', 'serie']),
            'almacenes' => Almacen::query()->with('sucursal:id,nombre,direccion,ubigeo,cod_local')->where('activo', true)
                ->orderByDesc('es_principal')->orderBy('nombre')->get(['id', 'sucursal_id', 'nombre'])
                ->each(fn (Almacen $a) => $a->setAttribute('permitido', $permitidos->puede($request->user(), $a->id))),
        ]]);
    }

    /** Para despachar una venta: su cliente y lo que falta trasladar. */
    public function venta(int $id, RegistrarGuia $guias): JsonResponse
    {
        $c = Comprobante::query()->with('items')->whereIn('tipo_comprobante', [Comprobante::FACTURA, Comprobante::BOLETA])
            ->where('estado', 'emitido')->whereNotIn('sunat_estado', [Comprobante::RECHAZADO, Comprobante::ANULADO])->findOrFail($id);

        return response()->json(['data' => [
            'id' => $c->id, 'numero' => $c->numero, 'almacen_id' => $c->almacen_id,
            'tercero' => $c->tercero_id ? Tercero::query()->find($c->tercero_id, ['id', 'tipo_doc', 'num_doc', 'razon_social', 'direccion', 'ubigeo']) : null,
            'items' => $guias->pendientes($c),
        ]]);
    }

    /** Para acompañar una transferencia entre establecimientos: sus almacenes y lo que falta trasladar. */
    public function transferencia(int $id, RegistrarGuia $guias): JsonResponse
    {
        $o = OperacionInventario::query()->where('tipo', OperacionInventario::TRANSFERENCIA)->findOrFail($id);

        return response()->json(['data' => [
            'id' => $o->id, 'numero' => $o->numero, 'almacen_id' => $o->almacen_id, 'almacen_destino_id' => $o->almacen_destino_id,
            'items' => $guias->pendientesTransferencia($o),
        ]]);
    }

    /** Guías de un cliente que una factura nueva puede declarar: por venta, sin venta y ya enviadas. */
    public function disponibles(Request $request): JsonResponse
    {
        $terceroId = $request->validate(['tercero_id' => ['required', 'integer']])['tercero_id'];

        return response()->json(['data' => Guia::query()->where('tercero_id', $terceroId)->whereNull('comprobante_id')
            ->where('cod_traslado', Guia::VENTA)->whereIn('sunat_estado', [Guia::ENVIADO, Guia::ACEPTADO])->whereNotNull('correlativo')
            ->orderByDesc('id')->limit(30)->get(['id', 'serie', 'correlativo', 'fecha_traslado', 'sunat_estado'])]);
    }

    public function store(Request $request, RegistrarGuia $guias): JsonResponse
    {
        return response()->json(['data' => $guias->crear($this->validar($request), $request->user())->load('items')], 201);
    }

    public function show(int $id, EmisorGuia $emisor): JsonResponse
    {
        $g = Guia::query()->with('items')->findOrFail($id);
        // Con la cola síncrona nadie vuelve a consultar el ticket: se consulta al mirarla, como mucho cada 5 segundos.
        if ($g->sunat_estado === Guia::ENVIADO && Cache::add("guia-estado:{$g->id}", true, 5)) {
            rescue(fn () => $emisor->procesar($g), report: false);
        }

        return response()->json(['data' => $g->refresh()->load(['items', 'comprobante:id,numero', 'operacion:id,numero', 'almacen:id,nombre', 'llegadaAlmacen:id,nombre', 'usuario:id,name'])]);
    }

    public function update(Request $request, int $id, RegistrarGuia $guias): JsonResponse
    {
        $g = $guias->corregir($id, $this->validar($request), $request->user());
        Cache::forget("guia-estado:{$id}"); // la próxima apertura consulta el nuevo envío

        return response()->json(['data' => $g->load('items')]);
    }

    /** Vuelve a enviar una que la API no recibió o rechazó por sus datos, después de revisar el motivo. */
    public function reintentar(int $id): JsonResponse
    {
        $g = Guia::query()->findOrFail($id);
        abort_unless(in_array($g->sunat_estado, [Guia::ERROR, Guia::POR_ENVIAR], true) && $g->api_id === null, 422, 'Esta guía no está pendiente de envío.');
        $g->update(['sunat_estado' => Guia::POR_ENVIAR, 'envio_error' => null]);
        ProcesarGuia::dispatch($g->empresa_id, $g->id);

        return response()->json(['data' => $g->refresh()]);
    }

    /** Deja sin efecto aquí una guía que no llegó a la API o que SUNAT rechazó. */
    public function descartar(int $id): JsonResponse
    {
        $g = Guia::query()->findOrFail($id);
        abort_unless($g->corregible(), 422, 'Solo se descarta una guía que no llegó a la API o que SUNAT rechazó.');
        $g->update(['sunat_estado' => Guia::DESCARTADO]);
        activity('guias')->performedOn($g)->log("Guía {$g->numero} descartada");

        return response()->json(['data' => $g]);
    }

    public function archivo(int $id, string $archivo, EmisorGuia $emisor): Response
    {
        $g = Guia::query()->findOrFail($id);
        abort_if($g->api_id === null, 422, 'La guía todavía no está en la API.');
        $r = ApiFacturacionException::exigir($emisor->api()->archivo($g, $archivo));
        abort_if(str_contains((string) $r->contentType, 'json'), 422, 'La API todavía no tiene ese archivo.');
        [$tipo, $extension] = ['pdf' => ['application/pdf', 'pdf'], 'xml' => ['application/xml', 'xml'], 'cdr' => ['application/zip', 'zip']][$archivo];

        return response($r->cuerpo, 200, [
            'Content-Type' => $tipo, 'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => ($archivo === 'pdf' ? 'inline' : 'attachment')."; filename=\"{$g->numero}.{$extension}\"",
        ]);
    }

    /** @return array<string, mixed> */
    private function validar(Request $request): array
    {
        $empresaId = $this->context->id();
        $venta = $request->input('cod_traslado') === Guia::VENTA;
        $privado = $request->input('mod_traslado') === Guia::PRIVADO && ! $request->boolean('vehiculo_m1l');

        return $request->validate([
            'serie_id' => ['required', 'integer'],
            'cod_traslado' => ['required', Rule::in(array_keys(Guia::MOTIVOS))],
            'mod_traslado' => ['required', Rule::in([Guia::PUBLICO, Guia::PRIVADO])],
            'fecha_traslado' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'comprobante_id' => ['nullable', 'integer', Rule::prohibitedIf(! $venta)],
            'operacion_id' => ['nullable', 'integer', Rule::prohibitedIf($venta)],
            'tercero_id' => [Rule::requiredIf($venta), 'nullable', 'integer', Rule::exists('terceros', 'id')->where('empresa_id', $empresaId)],
            'almacen_id' => ['required', 'integer', Rule::exists('almacenes', 'id')->where('empresa_id', $empresaId)->where('activo', true)],
            'llegada_almacen_id' => [Rule::requiredIf(! $venta), 'nullable', 'integer', 'different:almacen_id', Rule::exists('almacenes', 'id')->where('empresa_id', $empresaId)],
            'llegada_ubigeo' => [Rule::requiredIf($venta), 'nullable', 'digits:6'],
            'llegada_direccion' => [Rule::requiredIf($venta), 'nullable', 'string', 'min:3', 'max:200'],
            'peso_total' => ['required', 'numeric', 'decimal:0,3', 'gt:0', 'max:99999999'],
            'und_peso_total' => ['required', Rule::in(['KGM', 'TNE'])],
            'num_bultos' => ['nullable', 'integer', 'min:1', 'max:999999'],
            'transportista' => ['nullable', 'array'],
            'transportista.num_doc' => ['nullable', 'digits:11'],
            'transportista.razon_social' => ['nullable', 'string', 'max:200'],
            'transportista.nro_mtc' => ['nullable', 'alpha_num:ascii', 'max:20'],
            'fecha_entrega_transportista' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            'vehiculo_m1l' => ['boolean'],
            'vehiculo' => ['nullable', 'array'],
            'vehiculo.placa' => ['nullable', 'string', 'regex:/^[A-Za-z0-9]{3}-?[A-Za-z0-9]{3,4}$/'],
            'vehiculo.secundarias' => ['nullable', 'array', 'max:2'],
            'vehiculo.secundarias.*' => ['string', 'regex:/^[A-Za-z0-9]{3}-?[A-Za-z0-9]{3,4}$/'],
            'conductores' => ['nullable', 'array', 'list', 'max:3', Rule::prohibitedIf(! $privado)],
            'conductores.*.tipo_doc' => ['required', Rule::in([Tercero::DNI, Tercero::CARNET_EXTRANJERIA])],
            'conductores.*.num_doc' => ['required', 'string', 'regex:/^[0-9]{8,12}$/'],
            'conductores.*.nombres' => ['required', 'string', 'max:100'],
            'conductores.*.apellidos' => ['required', 'string', 'max:100'],
            'conductores.*.licencia' => ['required', 'string', 'regex:/^[A-Za-z0-9]{9,10}$/'],
            'items' => ['required', 'array', 'list', 'min:1', 'max:200'],
            'items.*.producto_id' => ['required', 'integer', 'distinct', Rule::exists('productos', 'id')->where('empresa_id', $empresaId)],
            'items.*.cantidad' => ['required', 'numeric', 'decimal:0,6', 'gt:0', 'max:999999999'],
        ], [], [
            'serie_id' => 'serie', 'tercero_id' => 'destinatario', 'almacen_id' => 'almacén de partida', 'llegada_almacen_id' => 'almacén de llegada',
            'llegada_ubigeo' => 'ubigeo de llegada', 'llegada_direccion' => 'dirección de llegada', 'peso_total' => 'peso total',
            'transportista.num_doc' => 'RUC del transportista', 'vehiculo.placa' => 'placa', 'conductores.*.licencia' => 'licencia',
            'conductores.*.num_doc' => 'documento del conductor', 'items.*.cantidad' => 'cantidad',
        ]);
    }
}
