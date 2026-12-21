<?php

namespace App\Modules\Cuentas\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Core\Tenancy\EmpresaContext;
use App\Http\Controllers\Controller;
use App\Models\CajaMovimiento;
use App\Models\Comprobante;
use App\Models\Tercero;
use App\Modules\Cuentas\Services\Cobranzas;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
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
            ...$c->only(['id', 'numero', 'tipo_comprobante', 'cliente_nombre', 'cliente_num_doc', 'total']),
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
        $c = Comprobante::query()->where('forma_pago', 'credito')->whereIn('tipo_comprobante', [Comprobante::FACTURA, Comprobante::BOLETA])
            ->with(['cobros.usuario:id,name', 'notas:id,afectado_id,numero,total,estado,sunat_estado'])->findOrFail($id);

        return response()->json(['data' => [
            ...$c->only(['id', 'numero', 'tipo_comprobante', 'tercero_id', 'cliente_nombre', 'cliente_num_doc', 'total', 'estado', 'detraccion', 'cobros', 'notas']),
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
                ...$c->only(['id', 'numero', 'tipo_comprobante', 'total']),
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
}
