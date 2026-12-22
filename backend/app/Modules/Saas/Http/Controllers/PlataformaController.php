<?php

namespace App\Modules\Saas\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Http\Controllers\Controller;
use App\Models\Cuenta;
use App\Models\PlanSaas;
use App\Models\SuscripcionSaas;
use App\Models\TasaTributaria;
use App\Modules\Auth\Support\Impersonacion;
use App\Modules\Auth\Support\SesionPayload;
use App\Modules\Saas\Actions\AsignarSuscripcion;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Administración de la plataforma (middleware superadmin). No da acceso a los datos comerciales de los clientes. */
final class PlataformaController extends Controller
{
    public function metricas(): JsonResponse
    {
        $hoy = today()->toDateString();
        $vigentes = fn () => SuscripcionSaas::query()->where('estado', SuscripcionSaas::VIGENTE)
            ->whereHas('cuenta', fn (Builder $q) => $q->where('estado', '!=', Cuenta::SUSPENDIDA));

        return response()->json(['data' => [
            'en_prueba' => $vigentes()->where('ciclo', 'prueba')->whereDate('fin', '>=', $hoy)->count(),
            'de_pago' => $vigentes()->where('ciclo', '!=', 'prueba')->whereDate('fin', '>=', $hoy)->count(),
            'vencidas' => $vigentes()->whereDate('fin', '<', $hoy)->count(),
            'suspendidas' => Cuenta::query()->where('estado', Cuenta::SUSPENDIDA)->count(),
            'por_vencer_7_dias' => $vigentes()->whereDate('fin', '>=', $hoy)->whereDate('fin', '<=', today()->addDays(7)->toDateString())->count(),
        ]]);
    }

    public function cuentas(Request $request): AnonymousResourceCollection
    {
        $query = Cuenta::query()->with(['suscripcion.plan:id,nombre', 'owner:id,name,email'])->withCount(['empresas', 'usuarios']);
        $pagina = ListQuery::paginate($query, $request, ['nombre', 'email'], ['nombre', 'created_at'], '-created_at');

        return JsonResource::collection($pagina->through(fn (Cuenta $c) => [
            ...$c->only(['id', 'nombre', 'email', 'empresas_count', 'usuarios_count']),
            'estado' => $c->estadoEfectivo(),
            'propietario' => $c->owner?->only(['name', 'email']),
            'suscripcion' => $c->suscripcion ? [
                'plan_id' => $c->suscripcion->plan_id, 'plan' => $c->suscripcion->plan->nombre,
                'ciclo' => $c->suscripcion->ciclo, 'fin' => $c->suscripcion->fin->toDateString(),
            ] : null,
            'created_at' => $c->created_at?->toIso8601String(),
        ]));
    }

    public function suspender(Request $request, int $id): JsonResponse
    {
        $suspendida = $request->validate(['suspendida' => ['required', 'boolean']])['suspendida'];
        $cuenta = Cuenta::findOrFail($id);
        // Al reactivar vuelve al estado que corresponde a su suscripción; el vencimiento se calcula aparte.
        $anterior = $cuenta->suscripcion?->ciclo === 'prueba' ? Cuenta::TRIAL : Cuenta::ACTIVA;
        $cuenta->update(['estado' => $suspendida ? Cuenta::SUSPENDIDA : $anterior]);
        $this->auditar($cuenta, $suspendida ? 'Cuenta suspendida' : 'Cuenta reactivada');

        return response()->json(['message' => 'Cuenta actualizada.']);
    }

    public function suscribir(Request $request, int $id, AsignarSuscripcion $asignar): JsonResponse
    {
        $d = $request->validate([
            'plan_id' => ['required', 'integer', Rule::exists('planes_saas', 'id')],
            'ciclo' => ['required', Rule::in(['mensual', 'anual'])],
            'inicio' => ['required', 'date_format:Y-m-d'],
            'monto' => ['required', 'decimal:0,2', 'min:0', 'max:999999'],
            'referencia' => ['nullable', 'string', 'max:150'],
        ]);
        $cuenta = Cuenta::findOrFail($id);
        $inicio = CarbonImmutable::createFromFormat('!Y-m-d', $d['inicio']);
        $fin = ($d['ciclo'] === 'anual' ? $inicio->addYearNoOverflow() : $inicio->addMonthNoOverflow())->subDay();
        abort_if($fin->isBefore(today()), 422, 'El periodo indicado ya terminó.');

        $suscripcion = $asignar->pagada($cuenta, PlanSaas::findOrFail($d['plan_id']), $d['ciclo'], $inicio, $fin,
            (string) $d['monto'], $d['referencia'] ?? null, $request->user()->id);
        $this->auditar($cuenta, 'Suscripción asignada', $suscripcion->only(['plan_id', 'ciclo', 'monto', 'referencia']) + ['fin' => $fin->toDateString()]);

        return response()->json(['data' => $suscripcion], 201);
    }

    /** Entra como el propietario de la cuenta, para dar soporte. Queda en la auditoría de la cuenta. */
    public function impersonar(Request $request, int $id, Impersonacion $impersonacion, SesionPayload $sesion): JsonResponse
    {
        $cuenta = Cuenta::query()->with('owner')->findOrFail($id);
        abort_if($cuenta->owner === null, 422, 'La cuenta no tiene propietario.');
        $impersonacion->iniciar($request, $request->user(), $cuenta->owner);

        return response()->json(['data' => $sesion->para($cuenta->owner)]);
    }

    public function planes(Request $request): AnonymousResourceCollection
    {
        $query = PlanSaas::query()->withCount('suscripcionesVigentes');

        return JsonResource::collection(ListQuery::paginate($query, $request, ['nombre'], ['nombre', 'precio_mensual'], 'precio_mensual'));
    }

    public function guardarPlan(Request $request, ?int $id = null): JsonResponse
    {
        $limite = ['present', 'nullable', 'integer', 'min:1', 'max:1000000'];
        $d = $request->validate([
            'nombre' => ['required', 'string', 'max:80', Rule::unique('planes_saas')->ignore($id)],
            'descripcion' => ['nullable', 'string', 'max:250'],
            'precio_mensual' => ['required', 'decimal:0,2', 'min:0', 'max:999999'],
            'precio_anual' => ['required', 'decimal:0,2', 'min:0', 'max:999999'],
            'max_empresas' => $limite, 'max_usuarios' => $limite, 'max_sucursales' => $limite, 'max_comprobantes_mes' => $limite,
            'activo' => ['required', 'boolean'],
        ]);
        $plan = $id ? PlanSaas::findOrFail($id) : new PlanSaas(['slug' => Str::slug($d['nombre']).'-'.Str::lower(Str::random(4))]);
        $plan->fill($d)->save();
        $this->auditar($plan, $id ? 'Plan actualizado' : 'Plan creado', $d);

        return response()->json(['data' => $plan], $id ? 200 : 201);
    }

    public function tasas(Request $request): AnonymousResourceCollection
    {
        $tipo = $request->validate(['tipo' => ['nullable', Rule::in(TasaTributaria::TIPOS)]])['tipo'] ?? null;
        $query = TasaTributaria::query()->when($tipo, fn ($q, $v) => $q->where('tipo', $v));

        return JsonResource::collection(ListQuery::paginate($query, $request, ['codigo', 'descripcion'], ['codigo', 'descripcion'], 'codigo'));
    }

    public function guardarTasa(Request $request, ?int $id = null): JsonResponse
    {
        $tasa = $id ? TasaTributaria::findOrFail($id) : new TasaTributaria;
        $reglas = [
            'descripcion' => ['required', 'string', 'max:200'],
            'porcentaje' => ['required', 'numeric', 'gt:0', 'max:100'],
            'umbral' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'activo' => ['required', 'boolean'],
        ];
        if (! $id) { // tipo y código identifican la tasa: no cambian
            $reglas['tipo'] = ['required', Rule::in(TasaTributaria::TIPOS)];
            $reglas['codigo'] = ['required', 'regex:/^\d{2,3}$/', Rule::unique('tasas_tributarias')->where('tipo', $request->input('tipo'))];
        }
        $d = $request->validate($reglas);
        $anterior = $tasa->only(['porcentaje', 'umbral', 'activo']);
        $tasa->fill($d)->save();
        $this->auditar($tasa, $id ? 'Tasa tributaria actualizada' : 'Tasa tributaria creada', ['attributes' => $d, 'old' => $anterior]);

        return response()->json(['data' => $tasa], $id ? 200 : 201);
    }

    /** @param array<string, mixed> $propiedades */
    private function auditar(Model $modelo, string $descripcion, array $propiedades = []): void
    {
        activity('plataforma')->performedOn($modelo)->withProperties($propiedades)->log($descripcion);
    }
}
