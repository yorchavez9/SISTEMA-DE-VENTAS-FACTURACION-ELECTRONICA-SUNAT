<?php

namespace App\Modules\Ventas\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Core\Tenancy\EmpresaContext;
use App\Http\Controllers\Controller;
use App\Integrations\SunatApi\Exceptions\ApiFacturacionException;
use App\Models\Almacen;
use App\Models\CajaMovimiento;
use App\Models\Categoria;
use App\Models\Comprobante;
use App\Models\EmpresaIntegracion;
use App\Models\ListaPrecio;
use App\Models\Producto;
use App\Models\Serie;
use App\Models\Stock;
use App\Models\Tercero;
use App\Models\TipoCambio;
use App\Modules\Caja\Services\Tesoreria;
use App\Modules\Catalogo\Services\ImagenProducto;
use App\Modules\Organizacion\Support\AlmacenesPermitidos;
use App\Modules\Ventas\Http\Support\PdfInterno;
use App\Modules\Ventas\Jobs\EmitirComprobante;
use App\Modules\Ventas\Mail\ComprobanteMail;
use App\Modules\Ventas\Services\Anticipos;
use App\Modules\Ventas\Services\EmisorSunat;
use App\Modules\Ventas\Services\NotasCredito;
use App\Modules\Ventas\Services\PreparadorVenta;
use App\Modules\Ventas\Services\RegistrarVenta;
use App\Modules\Ventas\Services\RegistroInterno;
use App\Modules\Ventas\Services\ResumenBoletas;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

final class ComprobanteController extends Controller
{
    private const TIPOS = [Comprobante::FACTURA, Comprobante::BOLETA];

    public function __construct(private readonly NotasCredito $notas) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $f = $request->validate([
            'tipo' => ['nullable', Rule::in([...self::TIPOS, Comprobante::NOTA_CREDITO, Comprobante::NOTA_DEBITO, Comprobante::NOTA_VENTA])],
            'sunat_estado' => ['nullable', Rule::in(Comprobante::ESTADOS_SUNAT)],
            'sin_aceptar' => ['nullable', 'boolean'],
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $query = Comprobante::query()->with('usuario:id,name')
            // Las notas de venta son internas: solo salen si se piden.
            ->when($f['tipo'] ?? null, fn ($q, $v) => $q->where('tipo_comprobante', $v), fn ($q) => $q->where('tipo_comprobante', '!=', Comprobante::NOTA_VENTA))
            ->when($f['sunat_estado'] ?? null, fn ($q, $v) => $q->where('sunat_estado', $v))
            ->when($f['sin_aceptar'] ?? false, fn ($q) => $q->where('estado', 'emitido')->where('sunat_estado', '!=', Comprobante::ACEPTADO))
            ->when($f['desde'] ?? null, fn ($q, $v) => $q->whereDate('fecha_emision', '>=', $v))
            ->when($f['hasta'] ?? null, fn ($q, $v) => $q->whereDate('fecha_emision', '<=', $v));

        return JsonResource::collection(ListQuery::paginate(
            $query, $request, ['numero', 'cliente_nombre', 'cliente_num_doc'], ['id', 'total'], '-id'));
    }

    public function show(int $id, EmisorSunat $emisor): JsonResponse
    {
        $this->seguirEstado($id, $emisor);

        return response()->json(['data' => $this->cargar($id)]);
    }

    /**
     * Con la cola síncrona nadie vuelve a consultar a SUNAT después de enviar: se consulta al mirar
     * un comprobante que espera respuesta, como mucho cada 5 segundos. Solo lee su estado en la API.
     */
    private function seguirEstado(int $id, EmisorSunat $emisor): void
    {
        $c = Comprobante::query()->with(['items', 'cuotas'])->find($id);
        $espera = $c !== null && $c->api_id !== null && $c->estado !== 'anulado' && ($c->sunat_estado === Comprobante::ENVIADO
            || ($c->sunat_estado === Comprobante::PENDIENTE && $c->envio_modo === 'individual'));
        if ($espera && Cache::add("sunat-estado:{$c->id}", true, 5)) {
            rescue(fn () => $emisor->procesar($c), report: false);
        }
    }

    /** Todo lo que necesita el formulario de venta. */
    /** Anticipos del cliente con saldo, para descontarlos en una factura (tipo 01) o boleta (03). */
    public function anticipos(Request $request, Anticipos $anticipos): JsonResponse
    {
        $d = $request->validate(['tercero_id' => ['required', 'integer'], 'tipo' => ['required', Rule::in(self::TIPOS)]]);

        return response()->json(['data' => $anticipos->disponibles((int) $d['tercero_id'], $d['tipo'])]);
    }

    public function opciones(Request $request, PreparadorVenta $preparador, EmpresaContext $context, Tesoreria $tesoreria): JsonResponse
    {
        return response()->json(['data' => [
            'puede_emitir' => (bool) EmpresaIntegracion::query()->first()?->estaVerificada(),
            'tasa_igv' => $preparador->tasaIgv(),
            // Con turno abierto, la venta al contado se cobra en esa caja.
            'turno' => $tesoreria->turnoAbierto($request->user())?->load('caja:id,nombre,sucursal_id')->only(['id', 'caja']),
            'boleta_envio' => $context->require()->boleta_envio_default,
            // Para vender en dólares hace falta el de hoy.
            'tipo_cambio' => TipoCambio::hoy(),
            'series' => Serie::query()->with('sucursal:id,nombre')->whereIn('tipo_comprobante', self::TIPOS)
                ->where('activo', true)->whereNotNull('api_serie_id')->orderBy('tipo_comprobante')->orderBy('serie')
                ->get(['id', 'sucursal_id', 'tipo_comprobante', 'serie']),
            'almacenes' => app(AlmacenesPermitidos::class)->filtrar(Almacen::query(), $request->user())->where('activo', true)
                ->orderByDesc('es_principal')->orderBy('nombre')->get(['id', 'sucursal_id', 'nombre']),
            'listas_precio' => ListaPrecio::query()->orderBy('nombre')->get(['id', 'nombre']),
        ]]);
    }

    /** Buscador de la venta y la cotización: precio y stock (de todos los almacenes si no se indica uno), sin costos. */
    public function productos(Request $request): AnonymousResourceCollection
    {
        $f = $request->validate([
            'almacen_id' => ['nullable', 'integer'],
            'categoria_id' => ['nullable', 'integer'],
            'disponibles' => ['nullable', 'boolean'],
        ]);
        $almacen = $f['almacen_id'] ?? null;
        $query = Producto::query()->where('activo', true)
            ->select(['id', 'tipo', 'sku', 'codigo_barras', 'nombre', 'imagen_path', 'categoria_id', 'unidad', 'precio_venta', 'afecto_icbper'])
            ->with(['precios', 'stocks' => fn ($q) => $q->select(['id', 'producto_id', 'cantidad'])->when($almacen, fn ($q, $v) => $q->where('almacen_id', $v))])
            ->when($f['categoria_id'] ?? null, fn ($q, $v) => $q->where('categoria_id', $v))
            // Disponibles: servicios, o bienes con saldo en el almacén (o en alguno, si no se indica).
            ->when($request->boolean('disponibles'), fn ($q) => $q->where(fn ($q) => $q->where('tipo', 'servicio')
                ->orWhereHas('stocks', fn ($s) => $s->where('cantidad', '>', 0)->when($almacen, fn ($s, $v) => $s->where('almacen_id', $v)))));
        $pagina = ListQuery::paginate($query, $request, ['nombre', 'sku', 'codigo_barras'], ['nombre'], 'nombre');

        return JsonResource::collection($pagina->through(fn (Producto $p) => [
            ...$p->only(['id', 'sku', 'codigo_barras', 'nombre', 'categoria_id', 'unidad', 'precio_venta', 'precios']),
            'imagen_url' => ImagenProducto::url($p->imagen_path),
            'stock' => $p->tipo === 'bien' ? (string) $p->stocks->reduce(fn (BigDecimal $s, Stock $x) => $s->plus($x->cantidad), BigDecimal::zero()->toScale(6)) : null, // null = servicio
        ]));
    }

    /** Categorías con productos activos, para filtrar el catálogo del punto de venta. */
    public function categorias(): JsonResponse
    {
        return response()->json(['data' => Categoria::query()
            ->whereHas('productos', fn ($q) => $q->where('activo', true))
            ->orderBy('nombre')->get(['id', 'nombre'])]);
    }

    public function calcular(Request $request, PreparadorVenta $preparador): JsonResponse
    {
        $venta = $preparador->preparar($request->all(), $request->user(), completa: false, interna: $request->boolean('nota_venta'));

        return response()->json(['data' => [...$venta['cabecera'], 'lineas' => array_column($venta['items'], 'total')]]);
    }

    public function store(Request $request, RegistrarVenta $registrar): JsonResponse
    {
        return response()->json(['data' => $registrar->emitir($request->all(), $request->user())], 201);
    }

    public function notaVenta(Request $request, RegistrarVenta $registrar): JsonResponse
    {
        return response()->json(['data' => $registrar->emitir($request->all(), $request->user(), interna: true)], 201);
    }

    /** Reintenta registrar la nota de venta (y sus pagos) en la API después de un fallo. */
    public function registrarNotaVenta(int $id, RegistroInterno $registro): JsonResponse
    {
        $c = Comprobante::query()->findOrFail($id);
        abort_unless($c->nota_venta !== null && $c->estado === 'emitido' && ($c->tipo_comprobante === Comprobante::NOTA_VENTA || $c->nota_venta_api_id !== null), 422,
            'Solo se registra una nota de venta vigente.');
        $registro->notaVenta($c);

        return response()->json(['data' => $this->cargar($id)]);
    }

    /** PDF de la nota de venta que genera la API (también después de convertirla: es el documento que se entregó). */
    public function pdfNotaVenta(Request $request, int $id, RegistroInterno $registro): Response
    {
        $c = Comprobante::query()->findOrFail($id);
        abort_if($c->nota_venta === null, 404);

        return PdfInterno::responder($request, $registro, $c, "NV-{$c->nota_venta}");
    }

    public function convertir(Request $request, int $id, RegistrarVenta $registrar): JsonResponse
    {
        $registrar->convertir($id, $request->all());

        return response()->json(['data' => $this->cargar($id)]);
    }

    /** Reintenta uno con error, consulta uno sin respuesta o envía uno diferido. */
    public function enviar(int $id, EmisorSunat $emisor): JsonResponse
    {
        $c = Comprobante::query()->with(['items', 'cuotas'])->findOrFail($id);
        abort_if($c->estado === 'anulado' || in_array($c->sunat_estado, [Comprobante::ACEPTADO, Comprobante::INTERNO], true), 422, 'Este comprobante no necesita enviarse.');

        if ($c->api_id !== null && in_array($c->sunat_estado, [Comprobante::PENDIENTE, Comprobante::RECHAZADO], true)) {
            abort_if($c->resumen_id !== null && $c->sunat_estado === Comprobante::PENDIENTE
                && ! ResumenBoletas::pendientes(Comprobante::query())->whereKey($id)->exists(), 422, 'La boleta ya está en un resumen en proceso.');
            ApiFacturacionException::exigir($emisor->enviar($c));
            $c->update(['envio_modo' => $c->envio_modo === 'resumen' ? 'individual' : $c->envio_modo, 'resumen_id' => null]);
        } elseif ($c->sunat_estado === Comprobante::ERROR) {
            $c->update(['sunat_estado' => Comprobante::POR_ENVIAR, 'envio_error' => null]);
        }
        EmitirComprobante::dispatch($c->empresa_id, $c->id);

        return response()->json(['data' => $this->cargar($id)]);
    }

    public function corregir(Request $request, int $id, RegistrarVenta $registrar): JsonResponse
    {
        $registrar->corregir($id, $request->all(), $request->user());

        return response()->json(['data' => $this->cargar($id)]);
    }

    public function anular(Request $request, int $id, RegistrarVenta $registrar): JsonResponse
    {
        $registrar->anular($id, $request->user());

        return response()->json(['data' => $this->cargar($id)]);
    }

    /** De una venta anulada se devuelve por los mismos medios; de una nota de crédito, por el que elija el cajero. */
    public function devolver(Request $request, int $id, RegistrarVenta $registrar): JsonResponse
    {
        if (Comprobante::findOrFail($id)->tipo_comprobante === Comprobante::NOTA_CREDITO) {
            $d = $request->validate(['metodo' => ['required', Rule::in(CajaMovimiento::METODOS)], 'referencia' => ['nullable', 'string', 'max:50']]);
            $this->notas->devolverDinero($id, $d['metodo'], $d['referencia'] ?? null, $request->user());
        } else {
            $registrar->devolverCobro($id, $request->user());
        }

        return response()->json(['data' => $this->cargar($id)]);
    }

    public function archivo(Request $request, int $id, string $archivo, EmisorSunat $emisor): Response
    {
        $formato = $request->validate(['formato' => ['nullable', Rule::in(['a4', 'a5', 'ticket-80', 'ticket-58'])]])['formato'] ?? 'a4';
        $c = Comprobante::findOrFail($id);
        abort_if($c->api_id === null, 422, 'El comprobante todavía no se envió a la API.');

        $r = ApiFacturacionException::exigir($emisor->api()->archivo($c, $archivo, $archivo === 'pdf' ? $formato : null));
        [$tipo, $extension] = ['pdf' => ['application/pdf', 'pdf'], 'xml' => ['application/xml', 'xml'], 'cdr' => ['application/zip', 'zip']][$archivo];
        abort_if(str_contains((string) $r->contentType, 'json'), 422, 'La API todavía no tiene ese archivo.');

        return response($r->cuerpo, 200, [
            'Content-Type' => $tipo, 'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => ($archivo === 'pdf' ? 'inline' : 'attachment')."; filename=\"{$c->numero}.{$extension}\"",
        ]);
    }

    /**
     * Envía el comprobante al correo indicado con el servidor de correo de la plataforma: la API de facturación no envía
     * correos. Adjunta el PDF A4 y, si la API los tiene, el XML y el CDR.
     */
    public function enviarCorreo(Request $request, int $id, EmisorSunat $emisor, EmpresaContext $context): JsonResponse
    {
        $d = $request->validate(['email' => ['required', 'string', 'email:rfc', 'max:150']], [], ['email' => 'correo']);
        abort_if(in_array(config('mail.default'), ['log', null], true), 422, 'El servidor de correo no está configurado: los correos no saldrían.');
        $c = Comprobante::findOrFail($id);
        abort_if($c->api_id === null, 422, 'El comprobante todavía no se envió a la API.');
        abort_if($c->estado === 'anulado' || in_array($c->sunat_estado, [Comprobante::RECHAZADO, Comprobante::ANULADO], true), 422, 'No se envía un comprobante anulado o rechazado.');

        $archivos = [];
        foreach (['pdf' => 'application/pdf', 'xml' => 'application/xml', 'cdr' => 'application/zip'] as $archivo => $mime) {
            $r = $emisor->api()->archivo($c, $archivo, $archivo === 'pdf' ? 'a4' : null);
            if ($r->ok() && ! str_contains((string) $r->contentType, 'json') && $r->cuerpo !== '') {
                $archivos["{$c->numero}.".($archivo === 'cdr' ? 'zip' : $archivo)] = [$r->cuerpo, $mime];
            } elseif ($archivo === 'pdf') {
                abort(422, 'La API todavía no tiene el PDF del comprobante.');
            }
        }

        try {
            Mail::to($d['email'])->send(new ComprobanteMail($c, $context->require(), $archivos));
        } catch (TransportExceptionInterface $e) {
            report($e);
            abort(422, 'El servidor de correo no aceptó el envío. Revise su configuración (MAIL_*) o intente más tarde.');
        }
        activity('ventas')->performedOn($c)->withProperties(['email' => $d['email'], 'archivos' => array_keys($archivos)])->log("Comprobante {$c->numero} enviado por correo");

        return response()->json(['message' => "Enviado a {$d['email']}."]);
    }

    private function cargar(int $id): Comprobante
    {
        $c = Comprobante::query()->with(['items', 'cuotas', 'baja', 'cotizacion:id,numero', 'afectado:id,numero,tipo_comprobante', 'notas:id,afectado_id,tipo_comprobante,numero,total,estado,sunat_estado', 'cobros:id,comprobante_id,tipo,metodo,monto,referencia', 'usuario:id,name', 'sucursal:id,nombre', 'almacen:id,nombre', 'resumen:id,fecha_resumen,estado', 'anticiposAplicados.anticipo:id,numero', 'guias:id,comprobante_id,en_factura,serie,correlativo,sunat_estado',
            'aplicaciones' => fn ($q) => $q->whereHas('comprobante', fn ($w) => $w->where('estado', 'emitido'))->with('comprobante:id,numero')])->findOrFail($id);
        // Para sugerirlo al enviar por correo: el de la ficha del cliente, hoy.
        $c->setAttribute('cliente_email', $c->tercero_id ? Tercero::query()->whereKey($c->tercero_id)->value('email') : null);
        if ($c->tipo_comprobante === Comprobante::NOTA_CREDITO) {
            $c->setAttribute('por_devolver', (string) $this->notas->porDevolver($c));
        }

        if ($c->tipo_comprobante === Comprobante::NOTA_VENTA) { // para el encabezado de la impresión
            $c->setAttribute('empresa', app(EmpresaContext::class)->require()->only(['ruc', 'razon_social', 'nombre_comercial', 'direccion', 'telefono']));
        }

        return $c;
    }
}
