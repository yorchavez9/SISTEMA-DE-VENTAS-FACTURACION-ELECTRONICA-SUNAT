<?php

namespace App\Modules\Cuentas\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Http\Controllers\Controller;
use App\Models\CajaMovimiento;
use App\Models\Compra;
use App\Modules\Cuentas\Services\Cobranzas;
use App\Modules\Cuentas\Services\Pagos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Validation\Rule;

final class PagarController extends Controller
{
    public function __construct(private readonly Pagos $pagos) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $estado = $request->validate(['estado' => ['nullable', Rule::in(['vencido', 'por_vencer'])]])['estado'] ?? null;
        $query = $this->pagos->pendientes()
            ->when($estado, fn ($q) => $q->where('fecha_vencimiento', $estado === 'vencido' ? '<' : '>=', today()->toDateString()));
        $pagina = ListQuery::paginate($query, $request, ['numero', 'proveedor_nombre', 'proveedor_num_doc'], ['fecha_vencimiento', 'fecha_emision'], 'fecha_vencimiento');

        return JsonResource::collection($pagina->through(fn (Compra $c) => [
            ...$c->only(['id', 'numero', 'tipo_comprobante', 'proveedor_nombre', 'proveedor_num_doc', 'total']),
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
        ]);

        return response()->json(['data' => $this->pagos->pagar($id, $d['metodo'], (string) $d['monto'], $d['referencia'] ?? null, $request->user())], 201);
    }
}
