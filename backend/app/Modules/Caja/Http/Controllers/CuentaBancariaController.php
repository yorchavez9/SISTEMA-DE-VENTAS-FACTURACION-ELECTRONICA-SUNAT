<?php

namespace App\Modules\Caja\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Core\Tenancy\EmpresaContext;
use App\Http\Controllers\Controller;
use App\Models\CajaMovimiento;
use App\Models\CuentaBancaria;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Cuentas bancarias de la empresa. No hay tabla de movimientos bancarios: el estado de cuenta son los movimientos
 * de caja que no fueron en efectivo, con la cuenta de su medio de pago.
 */
final class CuentaBancariaController extends Controller
{
    public function __construct(private readonly EmpresaContext $context) {}

    public function index(): JsonResponse
    {
        $cuentas = CuentaBancaria::query()->orderByDesc('activo')->orderBy('banco')->orderBy('numero')
            ->withSum(['movimientos as ingresos' => fn ($q) => $q->where('tipo', 'ingreso')], 'monto')
            ->withSum(['movimientos as egresos' => fn ($q) => $q->where('tipo', 'egreso')], 'monto')
            ->get();

        return response()->json(['data' => $cuentas->map(fn (CuentaBancaria $c) => [
            ...$c->only(['id', 'banco', 'numero', 'cci', 'moneda', 'activo']), 'metodos' => $c->metodos ?? [],
            'ingresos' => number_format((float) $c->ingresos, 2, '.', ''), 'egresos' => number_format((float) $c->egresos, 2, '.', ''),
            'saldo' => (string) BigDecimal::of((string) ($c->ingresos ?? 0))->minus((string) ($c->egresos ?? 0))->toScale(2, RoundingMode::HalfUp),
        ])]);
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->guardar(new CuentaBancaria, $this->validar($request))], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->guardar(CuentaBancaria::findOrFail($id), $this->validar($request, $id))]);
    }

    /** Con movimientos no se borra: se desactiva. */
    public function destroy(int $id): JsonResponse
    {
        $c = CuentaBancaria::findOrFail($id);
        abort_if($c->movimientos()->exists(), 422, 'La cuenta tiene movimientos: desactívela en lugar de eliminarla.');
        $c->delete();
        activity('caja')->performedOn($c)->log("Cuenta bancaria eliminada: {$c->banco} {$c->numero}");

        return response()->json(['message' => 'Cuenta eliminada.']);
    }

    /** Estado de cuenta: los movimientos de caja que quedaron en ella. */
    public function movimientos(Request $request, int $id): AnonymousResourceCollection
    {
        $f = $request->validate(['desde' => ['nullable', 'date_format:Y-m-d'], 'hasta' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:desde']]);
        $query = CuentaBancaria::findOrFail($id)->movimientos()->getQuery()
            ->with(['usuario:id,name', 'turno:id,caja_id', 'turno.caja:id,nombre'])
            ->when($f['desde'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', $d))
            ->when($f['hasta'] ?? null, fn ($q, $h) => $q->where('created_at', '<', now()->parse($h)->addDay()->toDateString()));

        return JsonResource::collection(ListQuery::paginate($query, $request, ['concepto', 'referencia'], ['id', 'monto'], '-id'));
    }

    /** @param array<string, mixed> $d */
    private function guardar(CuentaBancaria $c, array $d): CuentaBancaria
    {
        return DB::transaction(function () use ($c, $d): CuentaBancaria {
            // Cada medio de pago va a una sola cuenta: se quita de las demás.
            foreach (CuentaBancaria::query()->lockForUpdate()->whereKeyNot($c->id ?? 0)->get() as $otra) {
                $quedan = array_values(array_diff($otra->metodos ?? [], $d['metodos']));
                if ($quedan !== ($otra->metodos ?? [])) {
                    $otra->update(['metodos' => $quedan]);
                }
            }
            $nueva = ! $c->exists;
            $c->fill($d)->save();
            activity('caja')->performedOn($c)->withProperties($d)->log(($nueva ? 'Cuenta bancaria registrada: ' : 'Cuenta bancaria modificada: ')."{$c->banco} {$c->numero}");

            return $c->refresh();
        });
    }

    /** @return array<string, mixed> */
    private function validar(Request $request, ?int $id = null): array
    {
        $d = $request->validate([
            'banco' => ['required', 'string', 'max:60'],
            'numero' => ['required', 'string', 'max:30', 'regex:/^[0-9-]+$/',
                Rule::unique('cuentas_bancarias')->where('empresa_id', $this->context->id())->where('banco', $request->input('banco'))->ignore($id)],
            'cci' => ['nullable', 'digits:20'],
            'moneda' => ['required', Rule::in(['PEN', 'USD'])],
            // La caja maneja soles: solo una cuenta en soles recibe medios de pago.
            'metodos' => [Rule::when($request->input('moneda') === 'USD', ['prohibited'], ['present', 'array']), 'nullable'],
            'metodos.*' => ['string', 'distinct', Rule::in(array_values(array_diff(CajaMovimiento::METODOS, [CajaMovimiento::EFECTIVO])))],
            'activo' => ['required', 'boolean'],
        ], ['numero.regex' => 'Solo números y guiones.'], ['numero' => 'número de cuenta', 'cci' => 'CCI']);

        // Una cuenta inactiva no recibe nada.
        return [...$d, 'metodos' => $d['activo'] ? array_values($d['metodos'] ?? []) : []];
    }
}
