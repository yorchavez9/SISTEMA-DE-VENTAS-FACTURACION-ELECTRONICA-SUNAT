<?php

namespace App\Modules\Saas\Http\Controllers;

use App\Core\Rules\RucValido;
use App\Http\Controllers\Controller;
use App\Models\Cuenta;
use App\Models\Empresa;
use App\Modules\Empresas\Actions\CrearEmpresa;
use App\Modules\Saas\Support\LimitesPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** "Mi cuenta": plan, uso y empresas. Solo para el propietario. */
final class CuentaController extends Controller
{
    public function __construct(private readonly LimitesPlan $limites) {}

    public function show(Request $request): JsonResponse
    {
        $cuenta = $this->cuenta($request);

        return response()->json(['data' => [
            'nombre' => $cuenta->nombre,
            'email' => $cuenta->email,
            'estado' => $cuenta->estadoEfectivo(),
            'suscripcion' => $cuenta->suscripcion()->with('plan')->first(),
            'uso' => $this->limites->uso($cuenta),
            'empresas' => $cuenta->empresas()->orderBy('razon_social')->get(['id', 'ruc', 'razon_social', 'nombre_comercial', 'entorno', 'estado']),
        ]]);
    }

    public function crearEmpresa(Request $request, CrearEmpresa $crear): JsonResponse
    {
        $cuenta = $this->cuenta($request);
        $d = $request->validate([
            'ruc' => ['required', 'string', new RucValido, Rule::unique('empresas', 'ruc')->where('cuenta_id', $cuenta->id)],
            'razon_social' => ['required', 'string', 'max:200'],
            'nombre_comercial' => ['nullable', 'string', 'max:200'],
        ], ['ruc.unique' => 'Ya tiene una empresa con ese RUC.']);

        $empresa = DB::transaction(function () use ($cuenta, $d, $crear, $request): Empresa {
            $this->limites->exigirEmpresa($cuenta);

            return $crear->ejecutar($cuenta, $d, $request->user());
        });

        return response()->json(['data' => $empresa->only(['id', 'ruc', 'razon_social'])], 201);
    }

    private function cuenta(Request $request): Cuenta
    {
        $cuenta = $request->user()->cuenta;
        abort_unless($cuenta && $cuenta->owner_user_id === $request->user()->id, 403, 'Solo el propietario administra la cuenta.');

        return $cuenta;
    }
}
