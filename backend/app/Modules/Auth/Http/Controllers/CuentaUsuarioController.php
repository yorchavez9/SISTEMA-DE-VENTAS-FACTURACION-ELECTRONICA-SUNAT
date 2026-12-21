<?php

namespace App\Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as ReglaPassword;
use Illuminate\Validation\ValidationException;

/** Verificación de correo y recuperación de contraseña. */
final class CuentaUsuarioController extends Controller
{
    /** Enlace firmado del correo (middleware signed:relative). */
    public function verificarCorreo(int $id, string $hash): RedirectResponse
    {
        $user = User::findOrFail($id);
        abort_unless(hash_equals(sha1($user->getEmailForVerification()), $hash), 403);

        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
        }

        return redirect()->away(config('app.frontend_url').'/login?correo=verificado');
    }

    public function reenviarVerificacion(Request $request): JsonResponse
    {
        if (! $request->user()->hasVerifiedEmail()) {
            $request->user()->sendEmailVerificationNotification();
        }

        return response()->json(['message' => 'Le enviamos un nuevo enlace de verificación.']);
    }

    /** Responde siempre lo mismo para no revelar qué correos existen. */
    public function olvide(Request $request): JsonResponse
    {
        $datos = $request->validate(['email' => ['required', 'string', 'email']]);
        Password::sendResetLink($datos);

        return response()->json(['message' => 'Si el correo está registrado, recibirá un enlace para cambiar su contraseña.']);
    }

    public function restablecer(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string', ReglaPassword::min(8)->letters()->numbers()],
        ]);

        $estado = Password::reset($datos, function (User $user, string $password): void {
            $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)]);
            $user->email_verified_at ??= now(); // recibió el enlace en ese correo
            $user->save();
            $user->tokens()->delete();
            // Cierra las sesiones abiertas en otros equipos.
            DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
            activity('auth')->causedBy($user)->performedOn($user)->log('Contraseña restablecida');
        });

        if ($estado !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => 'El enlace no es válido o ya venció. Solicite uno nuevo.']);
        }

        return response()->json(['message' => 'Contraseña actualizada. Ya puede iniciar sesión.']);
    }
}
