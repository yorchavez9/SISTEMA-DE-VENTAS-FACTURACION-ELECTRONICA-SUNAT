<?php

namespace App\Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Actividad;
use App\Models\User;
use App\Modules\Auth\Http\Requests\LoginRequest;
use App\Modules\Auth\Support\SesionPayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

final class AuthController extends Controller
{
    public function __construct(private readonly SesionPayload $sesion) {}

    public function login(LoginRequest $request): JsonResponse
    {
        $request->asegurarSinBloqueo();

        $credenciales = $request->only('email', 'password');

        if (! Auth::guard('web')->attempt($credenciales, $request->boolean('remember'))) {
            $request->registrarFallo();

            throw ValidationException::withMessages(['email' => 'Las credenciales no son válidas.']);
        }

        /** @var User $user */
        $user = Auth::guard('web')->user();

        if (! $user->puedeIngresar()) {
            Auth::guard('web')->logout();

            throw ValidationException::withMessages(['email' => 'El usuario o su cuenta están inactivos.']);
        }

        $request->limpiarIntentos();
        $request->session()->regenerate();
        $user->forceFill(['ultimo_acceso_at' => now()])->saveQuietly();

        $sesion = $this->sesion->para($user);

        activity('auth')->causedBy($user)->event('login')
            ->tap(fn (Actividad $a) => $a->empresa_id = $sesion['empresa_activa']['id'] ?? null)
            ->log('Inicio de sesión');

        return response()->json(['data' => $sesion]);
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'Sesión cerrada.']);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->sesion->para($request->user())]);
    }

    public function cambiarEmpresa(Request $request): JsonResponse
    {
        $datos = $request->validate(['empresa_id' => ['required', 'integer']]);

        /** @var User $user */
        $user = $request->user();

        abort_unless(
            $user->empresasAccesibles()->whereKey($datos['empresa_id'])->exists(),
            403,
            'No tiene acceso a la empresa indicada.',
        );

        $user->forceFill(['ultima_empresa_id' => $datos['empresa_id']])->saveQuietly();

        return response()->json(['data' => $this->sesion->para($user)]);
    }
}
