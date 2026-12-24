<?php

namespace App\Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Auth\Support\RecuperacionCuenta;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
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
        $datos = $request->validate(['email' => ['required', 'string', 'email', 'max:150']]);
        // Después de responder: el tiempo de respuesta no delata si el correo existe.
        dispatch(fn () => Password::sendResetLink($datos))->afterResponse();

        return response()->json(['message' => 'Si el correo está registrado, recibirá un enlace para cambiar su contraseña.']);
    }

    public function restablecer(Request $request, RecuperacionCuenta $recuperacion): JsonResponse
    {
        $datos = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string', ReglaPassword::min(8)->letters()->numbers()],
        ]);

        $estado = Password::reset($datos, function (User $user, string $password) use ($recuperacion): void {
            // El superadmin, con la regla de la instalación. Se revisa con el enlace ya validado: no delata quién lo es.
            if ($user->es_superadmin) {
                Validator::make(['password' => $password], ['password' => [ReglaPassword::min(12)->letters()->mixedCase()->numbers()]])->validate();
            }
            $user->email_verified_at ??= now(); // recibió el enlace en ese correo
            // Cierra las sesiones abiertas en otros equipos. Los dos pasos siguen: la contraseña sola no basta.
            $recuperacion->cambiarContrasena($user, $password);
            activity('auth')->causedBy($user)->performedOn($user)->log('Contraseña restablecida');
            $recuperacion->avisar($user, 'Su contraseña cambió', 'La contraseña de su cuenta se cambió con el enlace de recuperación. Se cerraron las sesiones abiertas.');
        });

        if ($estado !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => 'El enlace no es válido o ya venció. Solicite uno nuevo.']);
        }

        return response()->json(['message' => 'Contraseña actualizada. Ya puede iniciar sesión.']);
    }
}
