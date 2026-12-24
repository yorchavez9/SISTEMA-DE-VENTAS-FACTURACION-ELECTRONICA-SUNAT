<?php

namespace App\Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Actividad;
use App\Models\User;
use App\Modules\Auth\Http\Requests\LoginRequest;
use App\Modules\Auth\Support\Impersonacion;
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

        $guard = Auth::guard('web');
        if (! $guard->validate($request->only('email', 'password'))) {
            $request->registrarFallo();

            throw ValidationException::withMessages(['email' => 'Las credenciales no son válidas.']);
        }

        /** @var User $user */
        $user = $guard->getLastAttempted();
        if (! $user->puedeIngresar()) {
            throw ValidationException::withMessages(['email' => 'El usuario o su cuenta están inactivos.']);
        }
        $request->limpiarIntentos();

        // Con dos pasos, la contraseña sola no abre la sesión: falta el código (POST /auth/dos-pasos).
        if ($user->tieneDosPasos()) {
            $request->session()->put(DosPasosController::PENDIENTE, [
                'id' => $user->id, 'remember' => $request->boolean('remember'), 'expira' => now()->addMinutes(5)->timestamp,
            ]);

            return response()->json(['data' => ['requiere_dos_pasos' => true]]);
        }

        return response()->json(['data' => $this->iniciar($request, $user, $request->boolean('remember'))]);
    }

    /**
     * Abre la sesión de un usuario ya verificado.
     *
     * @return array<string, mixed>
     */
    public function iniciar(Request $request, User $user, bool $recordar): array
    {
        Auth::guard('web')->login($user, $recordar);
        $request->session()->regenerate();
        $user->forceFill(['ultimo_acceso_at' => now()])->saveQuietly();

        $sesion = $this->sesion->para($user);

        activity('auth')->causedBy($user)->event('login')
            ->tap(fn (Actividad $a) => $a->empresa_id = $sesion['empresa_activa']['id'] ?? null)
            ->log('Inicio de sesión');

        return $sesion;
    }

    /** Soporte vuelve a su propia sesión de superadmin. */
    public function terminarImpersonacion(Request $request, Impersonacion $impersonacion): JsonResponse
    {
        return response()->json(['data' => $this->sesion->para($impersonacion->terminar($request))]);
    }

    public function logout(Request $request): JsonResponse
    {
        if ($request->user()) {
            activity('auth')->causedBy($request->user())->event('logout')->log('Cierre de sesión');
        }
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
