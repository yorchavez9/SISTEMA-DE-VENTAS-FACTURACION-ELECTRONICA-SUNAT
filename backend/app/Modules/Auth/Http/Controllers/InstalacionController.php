<?php

namespace App\Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/**
 * Primer arranque: mientras no exista ningún superadmin, se crea uno desde la pantalla de instalación. Después,
 * nunca más. En producción exige además el token de INSTALACION_TOKEN: así nadie que llegue primero al servidor
 * recién publicado se queda con la plataforma.
 */
final class InstalacionController extends Controller
{
    public function estado(): JsonResponse
    {
        return response()->json(['data' => [
            'requiere_superadmin' => ! $this->instalado(),
            'requiere_token' => $this->exigeToken(),
        ]]);
    }

    public function superadmin(Request $request, AuthController $auth): JsonResponse
    {
        $d = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'string', 'email', 'max:150', 'unique:users,email'],
            'password' => ['required', 'string', 'confirmed', 'max:255', Password::min(12)->letters()->mixedCase()->numbers()],
            'token' => ['nullable', 'string', 'max:255'],
        ]);

        $token = (string) config('auth.instalacion_token');
        if ($this->exigeToken() && ($token === '' || ! hash_equals($token, (string) ($d['token'] ?? '')))) {
            throw ValidationException::withMessages(['token' => $token === ''
                ? 'Defina INSTALACION_TOKEN en el servidor para instalar la plataforma.'
                : 'El token de instalación no es válido.']);
        }

        // Dos instalaciones a la vez: solo una crea el superadmin.
        $user = Cache::lock('instalacion-superadmin', 30)->get(function () use ($d): ?User {
            if ($this->instalado()) {
                return null;
            }
            $user = new User(['name' => $d['name'], 'email' => $d['email'], 'password' => $d['password'], 'estado' => User::ESTADO_ACTIVO]);
            $user->forceFill(['es_superadmin' => true, 'email_verified_at' => now()])->save();
            activity('auth')->causedBy($user)->performedOn($user)->event('created')->log('Instalación: superadmin creado');

            return $user;
        });
        abort_if($user === null || $user === false, 409, 'La plataforma ya está instalada. Inicie sesión.');

        return response()->json(['data' => $auth->iniciar($request, $user, false)], 201);
    }

    private function instalado(): bool
    {
        return User::query()->where('es_superadmin', true)->exists();
    }

    private function exigeToken(): bool
    {
        return app()->isProduction() || filled(config('auth.instalacion_token'));
    }
}
