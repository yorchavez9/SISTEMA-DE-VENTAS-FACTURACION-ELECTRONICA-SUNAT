<?php

namespace App\Modules\Saas\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Http\Controllers\Controller;
use App\Models\Cuenta;
use App\Models\Empresa;
use App\Models\PagoSaas;
use App\Models\PlanSaas;
use App\Models\Sucursal;
use App\Models\SuscripcionSaas;
use App\Models\TasaTributaria;
use App\Models\User;
use App\Modules\Auth\Support\Impersonacion;
use App\Modules\Auth\Support\RecuperacionCuenta;
use App\Modules\Auth\Support\SesionPayload;
use App\Modules\Saas\Actions\AsignarSuscripcion;
use App\Modules\Saas\Support\LimitesPlan;
use App\Modules\Saas\Support\ModulosPlan;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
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
            'por_cobrar' => $this->saldo(SuscripcionSaas::query()->sum('monto'), PagoSaas::query()->sum('monto')),
            'por_vencer_7_dias' => $vigentes()->whereDate('fin', '>=', $hoy)->whereDate('fin', '<=', today()->addDays(7)->toDateString())->count(),
        ]]);
    }

    public function cuentas(Request $request): AnonymousResourceCollection
    {
        $query = Cuenta::query()->with(['suscripcion.plan:id,nombre', 'owner:id,name,email'])->withCount(['empresas', 'usuarios'])
            ->withSum('suscripciones as facturado', 'monto')->withSum('pagos as pagado', 'monto');
        $pagina = ListQuery::paginate($query, $request, ['nombre', 'email'], ['nombre', 'created_at'], '-created_at');

        return JsonResource::collection($pagina->through(fn (Cuenta $c) => [
            ...$c->only(['id', 'nombre', 'email', 'empresas_count', 'usuarios_count']),
            'estado' => $c->estadoEfectivo(),
            'propietario' => $c->owner?->only(['name', 'email']),
            'suscripcion' => $c->suscripcion ? [
                'plan_id' => $c->suscripcion->plan_id, 'plan' => $c->suscripcion->plan->nombre,
                'ciclo' => $c->suscripcion->ciclo, 'fin' => $c->suscripcion->fin->toDateString(),
            ] : null,
            'saldo' => $this->saldo($c->facturado, $c->pagado),
            'created_at' => $c->created_at?->toIso8601String(),
        ]));
    }

    /** Ficha del cliente: datos, empresas, usuarios, uso del plan, suscripciones y pagos. Sin datos comerciales. */
    public function cuenta(int $id, LimitesPlan $limites, ModulosPlan $modulos): JsonResponse
    {
        $c = Cuenta::query()->with(['owner:id,name,email,two_factor_secret,two_factor_confirmed_at', 'suscripcion.plan'])->withSum('suscripciones as facturado', 'monto')->withSum('pagos as pagado', 'monto')->findOrFail($id);
        $plan = $c->suscripcion?->plan;
        $empresas = $c->empresas()->orderBy('razon_social')->get(['id', 'ruc', 'razon_social', 'nombre_comercial', 'estado', 'entorno', 'created_at']);
        $uso = $limites->uso($c);

        return response()->json(['data' => [
            ...$c->only(['id', 'nombre', 'email', 'telefono']),
            'estado' => $c->estadoEfectivo(),
            'propietario' => $c->owner ? [...$c->owner->only(['name', 'email']), 'dos_pasos' => $c->owner->tieneDosPasos()] : null,
            'created_at' => $c->created_at?->toIso8601String(),
            'saldo' => $this->saldo($c->facturado, $c->pagado),
            'suscripcion' => $c->suscripcion ? [
                ...$c->suscripcion->only(['id', 'plan_id', 'ciclo', 'monto']), 'plan' => $plan->nombre,
                'inicio' => $c->suscripcion->inicio->toDateString(), 'fin' => $c->suscripcion->fin->toDateString(),
            ] : null,
            'uso' => [
                ['recurso' => 'Empresas', 'usado' => $uso['empresas'], 'maximo' => $plan?->max_empresas],
                ['recurso' => 'Usuarios activos', 'usado' => $uso['usuarios'], 'maximo' => $plan?->max_usuarios],
                ['recurso' => 'Comprobantes este mes', 'usado' => $limites->comprobantesDelMes($c), 'maximo' => $plan?->max_comprobantes_mes],
            ],
            'modulos_fuera_del_plan' => array_values(array_map(fn (string $m) => config("permisos.modulos.{$m}.label"), $modulos->excluidos($c->id))),
            'empresas' => $empresas->map(fn (Empresa $e) => [
                ...$e->only(['id', 'ruc', 'razon_social', 'nombre_comercial', 'estado', 'entorno']),
                'sucursales' => Sucursal::query()->withoutGlobalScopes()->where('empresa_id', $e->id)->count(),
            ]),
            'usuarios' => $c->usuarios()->orderBy('name')->get(['id', 'name', 'email', 'estado', 'ultimo_acceso_at'])
                ->map(fn (User $u) => [...$u->only(['id', 'name', 'email', 'estado']), 'ultimo_acceso_at' => $u->ultimo_acceso_at?->toIso8601String(), 'es_propietario' => $u->id === $c->owner_user_id]),
            'suscripciones' => $c->suscripciones()->with('plan:id,nombre')->orderByDesc('id')->get()->map(fn (SuscripcionSaas $s) => [
                ...$s->only(['id', 'ciclo', 'estado', 'monto', 'referencia']), 'plan' => $s->plan->nombre,
                'inicio' => $s->inicio->toDateString(), 'fin' => $s->fin->toDateString(),
            ]),
            'pagos' => $c->pagos()->with('registradoPor:id,name')->orderByDesc('fecha')->orderByDesc('id')->get()->map(fn (PagoSaas $p) => [
                ...$p->only(['id', 'suscripcion_id', 'monto', 'medio', 'referencia', 'nota']), 'fecha' => $p->fecha->toDateString(), 'registrado_por' => $p->registradoPor?->name,
            ]),
        ]]);
    }

    public function actualizarCuenta(Request $request, int $id): JsonResponse
    {
        $d = $request->validate([
            'nombre' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:150'],
            'telefono' => ['nullable', 'string', 'max:30'],
        ]);
        $cuenta = Cuenta::findOrFail($id);
        $anterior = $cuenta->only(array_keys($d));
        $cuenta->update($d);
        $this->auditar($cuenta, 'Datos de la cuenta actualizados', ['attributes' => $d, 'old' => $anterior]);

        return response()->json(['message' => 'Cuenta actualizada.']);
    }

    /** Mueve el fin de la suscripción vigente: extender la prueba, dar días de gracia o corregir un error. */
    public function vigencia(Request $request, int $id): JsonResponse
    {
        $fin = $request->validate(['fin' => ['required', 'date_format:Y-m-d']])['fin'];
        $cuenta = Cuenta::findOrFail($id);
        $s = $cuenta->suscripcion ?? abort(422, 'La cuenta no tiene una suscripción vigente: asígnele un plan.');
        abort_if($fin < $s->inicio->toDateString(), 422, 'El fin no puede ser anterior al inicio de la suscripción ('.$s->inicio->format('d/m/Y').').');
        $anterior = $s->fin->toDateString();
        DB::transaction(function () use ($cuenta, $s, $fin): void {
            $s->update(['fin' => $fin]);
            $prueba = $s->ciclo === 'prueba';
            $cuenta->update([
                'trial_hasta' => $prueba ? CarbonImmutable::createFromFormat('!Y-m-d', $fin)->endOfDay() : $cuenta->trial_hasta,
                // Suspendida sigue suspendida; el vencimiento se calcula con la fecha.
                'estado' => $cuenta->estado === Cuenta::SUSPENDIDA ? Cuenta::SUSPENDIDA : ($prueba ? Cuenta::TRIAL : Cuenta::ACTIVA),
            ]);
        });
        $this->auditar($cuenta, 'Vigencia cambiada', ['old' => ['fin' => $anterior], 'attributes' => ['fin' => $fin]]);

        return response()->json(['message' => 'Vigencia actualizada.']);
    }

    public function registrarPago(Request $request, int $id): JsonResponse
    {
        $cuenta = Cuenta::findOrFail($id);
        $d = $request->validate([
            'fecha' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'monto' => ['required', 'decimal:0,2', 'min:0.01', 'max:999999'],
            'medio' => ['required', Rule::in(PagoSaas::MEDIOS)],
            'referencia' => ['nullable', 'string', 'max:150'],
            'nota' => ['nullable', 'string', 'max:250'],
            'suscripcion_id' => ['nullable', 'integer', Rule::exists('suscripciones_saas', 'id')->where('cuenta_id', $cuenta->id)],
        ]);
        $pago = $cuenta->pagos()->create([...$d, 'suscripcion_id' => $d['suscripcion_id'] ?? $cuenta->suscripcion?->id, 'created_by' => $request->user()->id]);
        $this->auditar($cuenta, 'Pago registrado', $pago->only(['fecha', 'monto', 'medio', 'referencia']));

        return response()->json(['data' => $pago], 201);
    }

    public function eliminarPago(int $id, int $pago): JsonResponse
    {
        $p = PagoSaas::query()->where('cuenta_id', $id)->findOrFail($pago);
        $p->delete();
        $this->auditar(Cuenta::findOrFail($id), 'Pago eliminado', $p->only(['fecha', 'monto', 'medio', 'referencia']));

        return response()->json(['message' => 'Pago eliminado.']);
    }

    /** Módulos que un plan puede incluir o no. */
    public function modulos(): JsonResponse
    {
        return response()->json(['data' => ModulosPlan::opcionales()]);
    }

    /** Lo facturado (suscripciones) menos lo pagado: positivo = el cliente debe. */
    private function saldo(mixed $facturado, mixed $pagado): string
    {
        return (string) BigDecimal::of((string) ($facturado ?? 0))->minus((string) ($pagado ?? 0))->toScale(2);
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
            // Pago recibido junto con la asignación (así fue siempre); si no, queda como deuda.
            'pagado' => ['sometimes', 'boolean'],
            'medio' => ['nullable', Rule::in(PagoSaas::MEDIOS)],
        ]);
        $cuenta = Cuenta::findOrFail($id);
        $inicio = CarbonImmutable::createFromFormat('!Y-m-d', $d['inicio']);
        $fin = ($d['ciclo'] === 'anual' ? $inicio->addYearNoOverflow() : $inicio->addMonthNoOverflow())->subDay();
        abort_if($fin->isBefore(today()), 422, 'El periodo indicado ya terminó.');

        $suscripcion = DB::transaction(function () use ($asignar, $cuenta, $d, $inicio, $fin, $request): SuscripcionSaas {
            $suscripcion = $asignar->pagada($cuenta, PlanSaas::findOrFail($d['plan_id']), $d['ciclo'], $inicio, $fin,
                (string) $d['monto'], $d['referencia'] ?? null, $request->user()->id);
            if (($d['pagado'] ?? true) && BigDecimal::of((string) $d['monto'])->isPositive()) {
                $cuenta->pagos()->create([
                    'suscripcion_id' => $suscripcion->id, 'fecha' => today(), 'monto' => $d['monto'], 'medio' => $d['medio'] ?? 'otro',
                    'referencia' => $d['referencia'] ?? null, 'created_by' => $request->user()->id,
                ]);
            }

            return $suscripcion;
        });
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

    /**
     * El propietario perdió el teléfono y los códigos de recuperación: soporte le quita los dos pasos después de
     * verificar su identidad por fuera del sistema. Confirma con su propia contraseña; queda auditado y se le avisa.
     */
    public function quitarDosPasos(Request $request, int $id, RecuperacionCuenta $recuperacion): JsonResponse
    {
        $request->validate(['password' => ['required', 'current_password']], [], ['password' => 'contraseña']);
        $cuenta = Cuenta::query()->with('owner')->findOrFail($id);
        abort_if($cuenta->owner === null || ! $cuenta->owner->tieneDosPasos(), 422, 'El propietario no tiene activa la verificación en dos pasos.');
        $recuperacion->quitarDosPasos($cuenta->owner, $request->user(), 'lo hizo soporte de la plataforma');

        return response()->json(['message' => 'Se quitó la verificación en dos pasos del propietario.']);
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
            // null = todos los módulos; una lista = solo esos (además de los que van en todos los planes).
            'modulos' => ['nullable', 'array'], 'modulos.*' => ['distinct', Rule::in(config('permisos.modulos_opcionales'))],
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
