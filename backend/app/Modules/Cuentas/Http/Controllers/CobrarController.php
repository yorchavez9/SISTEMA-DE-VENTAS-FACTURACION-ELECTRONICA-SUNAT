<?php

namespace App\Modules\Cuentas\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Core\Tenancy\EmpresaContext;
use App\Http\Controllers\Controller;
use App\Integrations\SunatApi\Exceptions\ApiFacturacionException;
use App\Models\CajaMovimiento;
use App\Models\Comprobante;
use App\Models\Percepcion;
use App\Models\Tercero;
use App\Modules\Cuentas\Jobs\ProcesarPercepcion;
use App\Modules\Cuentas\Services\Cobranzas;
use App\Modules\Cuentas\Services\EmisorPercepcion;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

final class CobrarController extends Controller
{
    public function __construct(private readonly Cobranzas $cobranzas) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $f = $request->validate(['estado' => ['nullable', Rule::in(['vencido', 'por_vencer'])], 'tercero_id' => ['nullable', 'integer']]);
        $query = $this->cobranzas->pendientes()
            ->when($f['tercero_id'] ?? null, fn ($q, $v) => $q->where('tercero_id', $v))
            ->when(($f['estado'] ?? null) === 'vencido', fn ($q) => $q->whereRaw('exigible_0 - abonado > 0.005'))
            ->when(($f['estado'] ?? null) === 'por_vencer', fn ($q) => $q->whereRaw('exigible_0 - abonado <= 0.005'));
        $pagina = ListQuery::paginate($query, $request, ['numero', 'cliente_nombre', 'cliente_num_doc'], ['fecha_vencimiento', 'fecha_emision'], 'fecha_vencimiento');

        return JsonResource::collection($pagina->through(fn (Comprobante $c) => [
            ...$c->only(['id', 'numero', 'tipo_comprobante', 'cliente_nombre', 'cliente_num_doc', 'total', 'moneda', 'tipo_cambio']),
            'fecha_emision' => $c->fecha_emision->toDateString(), 'fecha_vencimiento' => $c->fecha_vencimiento?->toDateString(),
            'saldo' => (string) Cobranzas::soles($c->getAttribute('por_cobrar'))->minus(Cobranzas::soles($c->getAttribute('abonado'))),
            'vencido' => (string) BigDecimal::max(
                Cobranzas::soles($c->getAttribute('exigible_0'))->minus(Cobranzas::soles($c->getAttribute('abonado'))), BigDecimal::zero()->toScale(2)),
        ]));
    }

    public function resumen(Request $request): JsonResponse
    {
        $f = $request->validate(['tercero_id' => ['nullable', 'integer']]);

        return response()->json(['data' => $this->cobranzas->resumen(isset($f['tercero_id']) ? (int) $f['tercero_id'] : null)]);
    }

    public function show(int $id): JsonResponse
    {
        $c = Comprobante::query()->where('forma_pago', 'credito')->whereIn('tipo_comprobante', [Comprobante::FACTURA, Comprobante::BOLETA, Comprobante::NOTA_DEBITO])
            ->with(['cobros.usuario:id,name', 'afectado:id,numero', 'percepciones',
                'notas' => fn ($q) => $q->where('tipo_comprobante', Comprobante::NOTA_CREDITO)->select(['id', 'afectado_id', 'numero', 'total', 'estado', 'sunat_estado'])])->findOrFail($id);

        return response()->json(['data' => [
            ...$c->only(['id', 'numero', 'tipo_comprobante', 'tercero_id', 'cliente_nombre', 'cliente_num_doc', 'total', 'moneda', 'tipo_cambio', 'estado', 'detraccion', 'percepcion', 'cobros', 'notas', 'percepciones', 'des_motivo']),
            'afectado' => $c->afectado?->numero,
            'fecha_emision' => $c->fecha_emision->toDateString(),
            'saldo' => (string) $this->cobranzas->saldo($c)->toScale(2),
            'cuotas' => $this->cobranzas->cuotas($c),
        ]]);
    }

    /** Estado de cuenta para imprimir: ventas al crédito con saldo, sus cuotas y lo abonado, a hoy. */
    public function estado(int $terceroId, EmpresaContext $context): JsonResponse
    {
        $cliente = Tercero::query()->findOrFail($terceroId);
        $documentos = $this->cobranzas->pendientes()->where('tercero_id', $terceroId)->orderBy('fecha_emision')->orderBy('id')->get()
            ->map(fn (Comprobante $c) => [
                ...$c->only(['id', 'numero', 'tipo_comprobante', 'total', 'moneda']),
                'fecha_emision' => $c->fecha_emision->toDateString(),
                'abonado' => (string) Cobranzas::soles($c->getAttribute('abonado')),
                'saldo' => (string) Cobranzas::soles($c->getAttribute('por_cobrar'))->minus(Cobranzas::soles($c->getAttribute('abonado'))),
                'cuotas' => array_values(array_filter($this->cobranzas->cuotas($c), fn (array $q) => BigDecimal::of($q['saldo'])->isPositive())),
            ]);

        return response()->json(['data' => [
            'fecha' => today()->toDateString(),
            'empresa' => $context->require()->only(['ruc', 'razon_social', 'nombre_comercial', 'direccion', 'telefono', 'email']),
            'cliente' => $cliente->only(['id', 'tipo_doc', 'num_doc', 'razon_social', 'direccion', 'limite_credito']),
            'resumen' => $this->cobranzas->resumen($terceroId),
            'documentos' => $documentos,
        ]]);
    }

    public function cobrar(Request $request, int $id): JsonResponse
    {
        $d = $request->validate([
            'metodo' => ['required', Rule::in(CajaMovimiento::METODOS)],
            'monto' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999999'],
            'referencia' => ['nullable', 'string', 'max:50'],
        ]);

        return response()->json(['data' => $this->cobranzas->cobrar($id, $d['metodo'], (string) $d['monto'], $d['referencia'] ?? null, $request->user())], 201);
    }

    /** Comprobantes de percepción emitidos al cobrar facturas al crédito. */
    public function percepciones(Request $request): AnonymousResourceCollection
    {
        $f = $request->validate([
            'estado' => ['nullable', Rule::in(Percepcion::ESTADOS)],
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date', 'after_or_equal:desde'],
        ]);
        $buscar = trim((string) $request->query('search', ''));
        $query = Percepcion::query()->with(['comprobante:id,numero,tipo_comprobante,cliente_nombre,cliente_num_doc,total', 'usuario:id,name', 'reversiones'])
            ->when($f['estado'] ?? null, fn ($q, $v) => $q->where('sunat_estado', $v))
            ->when($f['desde'] ?? null, fn ($q, $v) => $q->whereDate('fecha_emision', '>=', $v))
            ->when($f['hasta'] ?? null, fn ($q, $v) => $q->whereDate('fecha_emision', '<=', $v))
            ->when($buscar !== '', function ($q) use ($buscar) {
                $like = '%'.addcslashes($buscar, '%_\\').'%';
                $q->where(fn ($w) => $w->where('serie', 'like', $like)
                    ->orWhereHas('comprobante', fn ($c) => $c->where('numero', 'like', $like)->orWhere('cliente_nombre', 'like', $like)->orWhere('cliente_num_doc', 'like', $like)));
            });

        return JsonResource::collection(ListQuery::paginate($query, $request, [], ['id', 'fecha_emision', 'monto'], '-id')
            ->through(fn (Percepcion $p) => [
                ...$p->only(['id', 'numero', 'importe', 'porcentaje', 'monto', 'sunat_estado', 'sunat_mensaje', 'envio_error', 'api_id']),
                'fecha_emision' => $p->fecha_emision->toDateString(),
                'reversion' => ($v = $p->reversiones->last()) ? $v->only(['id', 'estado', 'motivo', 'identificador', 'sunat_mensaje', 'envio_error']) : null,
                // Revertida y aún no devuelta al cliente.
                'por_devolver' => $p->sunat_estado === Percepcion::ANULADO && $p->caja_movimiento_id !== null && $p->devolucion_movimiento_id === null && $p->reversiones->contains('estado', 'aceptado') ? $p->monto : null,
                'comprobante' => $p->comprobante?->only(['id', 'numero', 'tipo_comprobante', 'cliente_nombre', 'cliente_num_doc', 'total']),
                'usuario' => $p->usuario?->name,
            ]));
    }

    /** Vuelve a enviar una percepción que la API rechazó por sus datos. */
    public function reintentarPercepcion(int $id): JsonResponse
    {
        $p = Percepcion::query()->findOrFail($id);
        abort_unless($p->sunat_estado === Percepcion::ERROR && $p->api_id === null, 422, 'Esta percepción no está pendiente de corrección.');
        $p->update(['sunat_estado' => Percepcion::POR_ENVIAR, 'envio_error' => null]);
        ProcesarPercepcion::dispatch($p->empresa_id, $p->id);

        return response()->json(['data' => $p->refresh()]);
    }

    /** Representación impresa que genera la API. */
    public function pdfPercepcion(Request $request, int $id, EmisorPercepcion $emisor): Response
    {
        abort_unless($request->user()->canAny(['cuentas.ver', 'facturacion.percepciones']), 403);
        $p = Percepcion::query()->findOrFail($id);
        abort_if($p->api_id === null, 422, 'La percepción todavía no está en la API.');
        $res = ApiFacturacionException::exigir($emisor->api()->archivo($p, 'pdf'));
        abort_if(str_contains((string) $res->contentType, 'json'), 422, 'La API todavía no tiene ese archivo.');

        return response($res->cuerpo, 200, [
            'Content-Type' => 'application/pdf', 'X-Content-Type-Options' => 'nosniff', 'Content-Disposition' => "inline; filename=\"{$p->numero}.pdf\"",
        ]);
    }
}
