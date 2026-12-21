<?php

namespace App\Modules\Cuentas\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Core\Tenancy\EmpresaContext;
use App\Http\Controllers\Controller;
use App\Integrations\SunatApi\Exceptions\ApiFacturacionException;
use App\Models\CajaMovimiento;
use App\Models\Compra;
use App\Models\Retencion;
use App\Modules\Cuentas\Jobs\ProcesarRetencion;
use App\Modules\Cuentas\Services\Cobranzas;
use App\Modules\Cuentas\Services\EmisorRetencion;
use App\Modules\Cuentas\Services\Pagos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

final class PagarController extends Controller
{
    public function __construct(private readonly Pagos $pagos, private readonly EmpresaContext $context) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $f = $request->validate(['estado' => ['nullable', Rule::in(['vencido', 'por_vencer'])], 'tercero_id' => ['nullable', 'integer']]);
        $estado = $f['estado'] ?? null;
        $query = $this->pagos->pendientes()->when($f['tercero_id'] ?? null, fn ($q, $v) => $q->where('tercero_id', $v))
            ->when($estado, fn ($q) => $q->where('fecha_vencimiento', $estado === 'vencido' ? '<' : '>=', today()->toDateString()));
        $pagina = ListQuery::paginate($query, $request, ['numero', 'proveedor_nombre', 'proveedor_num_doc'], ['fecha_vencimiento', 'fecha_emision'], 'fecha_vencimiento');

        return JsonResource::collection($pagina->through(fn (Compra $c) => [
            ...$c->only(['id', 'numero', 'tipo_comprobante', 'proveedor_nombre', 'tercero_id', 'proveedor_num_doc', 'total']),
            'fecha_emision' => $c->fecha_emision->toDateString(), 'fecha_vencimiento' => $c->fecha_vencimiento->toDateString(),
            'saldo' => (string) Cobranzas::soles($c->total)->minus(Cobranzas::soles($c->getAttribute('pagado'))),
            'dias_atraso' => $c->fecha_vencimiento->lt(today()) ? (int) $c->fecha_vencimiento->diffInDays(today()) : 0,
        ]));
    }

    public function resumen(): JsonResponse
    {
        return response()->json(['data' => $this->pagos->resumen()]);
    }

    public function pagar(Request $request, int $id): JsonResponse
    {
        $d = $request->validate([
            'metodo' => ['required', Rule::in(CajaMovimiento::METODOS)],
            'monto' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999999'],
            'referencia' => ['nullable', 'string', 'max:50'],
            'sin_retencion' => ['nullable', Rule::in(array_keys(Pagos::EXCLUSIONES))],
        ]);

        return response()->json(['data' => $this->pagos->pagar($id, $d['metodo'], (string) $d['monto'], $d['referencia'] ?? null, $request->user(), $d['sin_retencion'] ?? null)], 201);
    }

    /** Paga varias facturas del mismo proveedor en una operación (un solo comprobante de retención si corresponde). */
    public function pagarVarias(Request $request): JsonResponse
    {
        $d = $request->validate([
            'compras' => ['required', 'array', 'list', 'min:1', 'max:50'],
            'compras.*.id' => ['required', 'integer', 'distinct', Rule::exists('compras', 'id')->where('empresa_id', $this->context->id())],
            'compras.*.importe' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999999'],
            'metodo' => ['required', Rule::in(CajaMovimiento::METODOS)],
            'referencia' => ['nullable', 'string', 'max:50'],
            'sin_retencion' => ['nullable', Rule::in(array_keys(Pagos::EXCLUSIONES))],
        ], [], ['compras.*.importe' => 'importe']);
        $items = array_map(fn (array $c) => ['id' => (int) $c['id'], 'importe' => (string) $c['importe']], $d['compras']);

        return response()->json(['data' => $this->pagos->pagarVarias($items, $d['metodo'], $d['referencia'] ?? null, $request->user(), $d['sin_retencion'] ?? null)], 201);
    }

    /** Comprobantes de retención emitidos al pagar a proveedores. */
    public function retenciones(Request $request): AnonymousResourceCollection
    {
        $f = $request->validate([
            'estado' => ['nullable', Rule::in([Retencion::POR_ENVIAR, Retencion::ENVIADO, Retencion::ACEPTADO, Retencion::RECHAZADO, Retencion::ERROR, Retencion::ANULADO])],
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date', 'after_or_equal:desde'],
        ]);
        $buscar = trim((string) $request->query('search', ''));
        $query = Retencion::query()->with(['compra:id,numero,tipo_comprobante,proveedor_nombre,proveedor_num_doc,total', 'documentos.compra:id,numero', 'usuario:id,name', 'reversiones'])
            ->when($f['estado'] ?? null, fn ($q, $v) => $q->where('sunat_estado', $v))
            ->when($f['desde'] ?? null, fn ($q, $v) => $q->whereDate('fecha_emision', '>=', $v))
            ->when($f['hasta'] ?? null, fn ($q, $v) => $q->whereDate('fecha_emision', '<=', $v))
            ->when($buscar !== '', function ($q) use ($buscar) {
                $like = '%'.addcslashes($buscar, '%_\\').'%';
                $q->where(fn ($w) => $w->where('serie', 'like', $like)
                    ->orWhereHas('compra', fn ($c) => $c->where('proveedor_nombre', 'like', $like)->orWhere('proveedor_num_doc', 'like', $like))
                    ->orWhereHas('documentos.compra', fn ($c) => $c->where('numero', 'like', $like)));
            });

        return JsonResource::collection(ListQuery::paginate($query, $request, [], ['id', 'fecha_emision', 'monto'], '-id')
            ->through(fn (Retencion $r) => [
                ...$r->only(['id', 'numero', 'importe', 'porcentaje', 'monto', 'sunat_estado', 'sunat_mensaje', 'envio_error', 'api_id']),
                'fecha_emision' => $r->fecha_emision->toDateString(),
                'reversion' => ($v = $r->reversiones->last()) ? $v->only(['id', 'estado', 'motivo', 'identificador', 'sunat_mensaje', 'envio_error']) : null,
                'compra' => $r->compra?->only(['id', 'numero', 'tipo_comprobante', 'proveedor_nombre', 'proveedor_num_doc', 'total']),
                // Facturas que cubre (la primera es «compra»).
                'documentos' => $r->documentos->map(fn ($d) => ['compra_id' => $d->compra_id, 'numero' => $d->compra->numero, 'importe' => $d->importe, 'monto' => $d->monto])->all(),
                'usuario' => $r->usuario?->name,
            ]));
    }

    /** Vuelve a enviar una retención que la API rechazó por sus datos. */
    public function reintentar(int $id): JsonResponse
    {
        $r = Retencion::query()->findOrFail($id);
        abort_unless($r->sunat_estado === Retencion::ERROR && $r->api_id === null, 422, 'Esta retención no está pendiente de corrección.');
        $r->update(['sunat_estado' => Retencion::POR_ENVIAR, 'envio_error' => null]);
        ProcesarRetencion::dispatch($r->empresa_id, $r->id);

        return response()->json(['data' => $r->refresh()]);
    }

    /** Representación impresa que genera la API. */
    public function pdf(Request $request, int $id, EmisorRetencion $emisor): Response
    {
        abort_unless($request->user()->canAny(['cuentas.ver', 'facturacion.retenciones']), 403);
        $r = Retencion::query()->findOrFail($id);
        abort_if($r->api_id === null, 422, 'La retención todavía no está en la API.');
        $res = ApiFacturacionException::exigir($emisor->api()->archivo($r, 'pdf'));
        abort_if(str_contains((string) $res->contentType, 'json'), 422, 'La API todavía no tiene ese archivo.');

        return response($res->cuerpo, 200, [
            'Content-Type' => 'application/pdf', 'X-Content-Type-Options' => 'nosniff', 'Content-Disposition' => "inline; filename=\"{$r->numero}.pdf\"",
        ]);
    }
}
