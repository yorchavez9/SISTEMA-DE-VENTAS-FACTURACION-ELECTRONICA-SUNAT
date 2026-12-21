<?php

namespace App\Modules\Saas\Http\Controllers;

use App\Core\Rules\RucValido;
use App\Http\Controllers\Controller;
use App\Models\Cuenta;
use App\Models\PlanSaas;
use App\Models\User;
use App\Modules\Auth\Support\SesionPayload;
use App\Modules\Empresas\Actions\CrearEmpresa;
use App\Modules\Saas\Actions\AsignarSuscripcion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Throwable;

/** Alta pública: cuenta en prueba + propietario + primera empresa. */
final class RegistroController extends Controller
{
    public function planes(): JsonResponse
    {
        return response()->json([
            'data' => PlanSaas::query()->where('activo', true)->orderBy('precio_mensual')->get(),
            'dias_prueba' => AsignarSuscripcion::DIAS_PRUEBA,
        ]);
    }

    public function registrar(Request $request, CrearEmpresa $crearEmpresa, AsignarSuscripcion $asignar, SesionPayload $sesion): JsonResponse
    {
        $d = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'string', 'email', 'max:150', Rule::unique('users', 'email')],
            'password' => ['required', 'string', Password::min(8)->letters()->numbers()],
            'ruc' => ['required', 'string', new RucValido, Rule::unique('empresas', 'ruc')],
            'razon_social' => ['required', 'string', 'max:200'],
            'plan_id' => ['required', 'integer', Rule::exists('planes_saas', 'id')->where('activo', true)],
        ], [
            'email.unique' => 'Ese correo ya tiene una cuenta. Inicie sesión.',
            'ruc.unique' => 'Ese RUC ya está registrado. Pida acceso al propietario de la cuenta o contacte a soporte.',
        ]);

        $user = DB::transaction(function () use ($d, $crearEmpresa, $asignar): User {
            $cuenta = Cuenta::create(['nombre' => $d['razon_social'], 'email' => $d['email'], 'estado' => Cuenta::TRIAL]);
            $asignar->prueba($cuenta, PlanSaas::findOrFail($d['plan_id']));

            $user = new User(['name' => $d['name'], 'email' => $d['email'], 'password' => $d['password'], 'estado' => User::ESTADO_ACTIVO]);
            $user->cuenta_id = $cuenta->id;
            $user->save();
            $cuenta->update(['owner_user_id' => $user->id]);
            $crearEmpresa->ejecutar($cuenta, ['ruc' => $d['ruc'], 'razon_social' => $d['razon_social']], $user);

            return $user;
        });

        try {
            $user->sendEmailVerificationNotification();
        } catch (Throwable $e) {
            report($e); // El correo se puede reenviar; no debe perderse el registro.
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return response()->json(['data' => $sesion->para($user->fresh())], 201);
    }
}
