<?php

namespace App\Modules\Saas\Http\Controllers;

use App\Core\Rules\RucValido;
use App\Http\Controllers\Controller;
use App\Models\Cuenta;
use App\Models\Empresa;
use App\Modules\Empresas\Actions\CrearEmpresa;
use App\Modules\Saas\Actions\GestionarEmpresa;
use App\Modules\Saas\Support\LimitesPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** "Mi cuenta": plan, uso y empresas. Solo para el propietario. */
final class CuentaController extends Controller
{
    public function __construct(private readonly LimitesPlan $limites, private readonly GestionarEmpresa $gestion) {}

    public function show(Request $request): JsonResponse
    {
        $cuenta = $this->cuenta($request);
        $empresas = $cuenta->empresas()->orderBy('razon_social')->get(['id', 'ruc', 'razon_social', 'nombre_comercial', 'entorno', 'estado']);
        // Sin empresa activa el modelo filtra todo: se lee la tabla directamente.
        $conexion = DB::table('empresa_integraciones')->whereIn('empresa_id', $empresas->modelKeys())->pluck('estado', 'empresa_id');

        return response()->json(['data' => [
            'nombre' => $cuenta->nombre,
            'email' => $cuenta->email,
            'estado' => $cuenta->estadoEfectivo(),
            'suscripcion' => $cuenta->suscripcion()->with('plan')->first(),
            'uso' => $this->limites->uso($cuenta),
            'empresas' => $empresas->map(fn (Empresa $e) => [
                ...$e->only(['id', 'ruc', 'razon_social', 'nombre_comercial', 'entorno', 'estado']),
                'integracion' => $conexion[$e->id] ?? 'sin_configurar',
                // Lo que impide eliminarla; vacío = se puede eliminar.
                'movimientos' => $this->gestion->impedimentos($e),
            ]),
        ]]);
    }

    public function crearEmpresa(Request $request, CrearEmpresa $crear): JsonResponse
    {
        $cuenta = $this->cuenta($request);
        $d = $request->validate([
            // Único en toda la plataforma, como en el registro: nadie ocupa el RUC de otra empresa.
            'ruc' => ['required', 'string', new RucValido, Rule::unique('empresas', 'ruc')],
            'razon_social' => ['required', 'string', 'max:200'],
            'nombre_comercial' => ['nullable', 'string', 'max:200'],
        ], ['ruc.unique' => 'Ese RUC ya está registrado en la plataforma. Si es suyo, contacte a soporte.']);

        $empresa = DB::transaction(function () use ($cuenta, $d, $crear, $request): Empresa {
            $this->limites->exigirEmpresa($cuenta);

            return $crear->ejecutar($cuenta, $d, $request->user());
        });

        return response()->json(['data' => $empresa->only(['id', 'ruc', 'razon_social'])], 201);
    }

    public function estadoEmpresa(Request $request, int $id): JsonResponse
    {
        $cuenta = $this->cuenta($request);
        $activa = $request->validate(['activa' => ['required', 'boolean']])['activa'];
        $empresa = $cuenta->empresas()->findOrFail($id);
        if ($activa && $empresa->estado !== Empresa::ESTADO_ACTIVA) {
            DB::transaction(fn () => $this->limites->exigirEmpresaActiva($cuenta));
        }

        return response()->json(['data' => $this->gestion->cambiarEstado($cuenta, $empresa, (bool) $activa, $request->user())->only(['id', 'estado'])]);
    }

    /** Pide el RUC como confirmación: no se puede deshacer. */
    public function eliminarEmpresa(Request $request, int $id): JsonResponse
    {
        $cuenta = $this->cuenta($request);
        $empresa = $cuenta->empresas()->findOrFail($id);
        $request->validate(['confirmacion' => ['required', 'string', Rule::in([$empresa->ruc])]], ['confirmacion.in' => 'Escriba el RUC de la empresa para confirmar.']);
        $this->gestion->eliminar($cuenta, $empresa, $request->user());

        return response()->json(['message' => 'Empresa eliminada.']);
    }

    private function cuenta(Request $request): Cuenta
    {
        $cuenta = $request->user()->cuenta;
        abort_unless($cuenta && $cuenta->owner_user_id === $request->user()->id, 403, 'Solo el propietario administra la cuenta.');

        return $cuenta;
    }
}
