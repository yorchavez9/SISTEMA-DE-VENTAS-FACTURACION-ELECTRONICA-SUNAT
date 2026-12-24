<?php

namespace App\Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Auth\Support\DosPasos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/** Verificación en dos pasos: activarla en el perfil y pedir el código al iniciar sesión. */
final class DosPasosController extends Controller
{
    public const PENDIENTE = 'dos_pasos.pendiente';

    private const INTENTOS = 5;

    public function __construct(private readonly DosPasos $dosPasos) {}

    public function estado(Request $request): JsonResponse
    {
        $u = $request->user();

        return response()->json(['data' => ['activo' => $u->tieneDosPasos(), 'codigos_restantes' => count($u->two_factor_recovery_codes ?? [])]]);
    }

    /** Genera un secreto sin confirmar y devuelve su QR. Pide la contraseña. */
    public function activar(Request $request): JsonResponse
    {
        $this->exigirContrasena($request);
        $u = $request->user();
        abort_if($u->tieneDosPasos(), 422, 'La verificación en dos pasos ya está activa.');
        $secreto = $this->dosPasos->nuevoSecreto();
        $u->forceFill(['two_factor_secret' => $secreto, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();

        return response()->json(['data' => ['qr' => $this->dosPasos->qr($u, $secreto), 'secreto' => $secreto]]);
    }

    /** Confirma con un código de la aplicación; devuelve los códigos de recuperación, que solo se muestran esta vez. */
    public function confirmar(Request $request): JsonResponse
    {
        $d = $request->validate(['codigo' => ['required', 'string', 'max:10']]);
        $u = $request->user();
        abort_if($u->tieneDosPasos() || $u->two_factor_secret === null, 422, 'Primero genere el código QR.');
        if (! $this->dosPasos->verificar($u->two_factor_secret, $d['codigo'], $u->id)) {
            throw ValidationException::withMessages(['codigo' => 'El código no es válido. Revise la hora del teléfono.']);
        }
        $codigos = $this->dosPasos->nuevosCodigosRecuperacion();
        $u->forceFill(['two_factor_recovery_codes' => $this->dosPasos->resguardar($codigos), 'two_factor_confirmed_at' => now()])->save();
        activity('auth')->causedBy($u)->performedOn($u)->event('updated')->log('Verificación en dos pasos activada');

        return response()->json(['data' => ['codigos' => $codigos]]);
    }

    public function codigos(Request $request): JsonResponse
    {
        $this->exigirContrasena($request);
        $u = $request->user();
        abort_unless($u->tieneDosPasos(), 422, 'La verificación en dos pasos no está activa.');
        $this->exigirCodigo($request);
        $codigos = $this->dosPasos->nuevosCodigosRecuperacion();
        $u->forceFill(['two_factor_recovery_codes' => $this->dosPasos->resguardar($codigos)])->save();
        activity('auth')->causedBy($u)->performedOn($u)->event('updated')->log('Códigos de recuperación renovados');

        return response()->json(['data' => ['codigos' => $codigos]]);
    }

    public function desactivar(Request $request): JsonResponse
    {
        $this->exigirContrasena($request);
        $u = $request->user();
        if ($u->tieneDosPasos()) {
            $this->exigirCodigo($request);
        }
        $u->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();
        activity('auth')->causedBy($u)->performedOn($u)->event('updated')->log('Verificación en dos pasos desactivada');

        return response()->json(['message' => 'Verificación en dos pasos desactivada.']);
    }

    /** Segundo paso del inicio de sesión: código de la aplicación o de recuperación. */
    public function verificar(Request $request, AuthController $auth): JsonResponse
    {
        $d = $request->validate(['codigo' => ['required_without:recuperacion', 'nullable', 'string', 'max:10'], 'recuperacion' => ['required_without:codigo', 'nullable', 'string', 'max:20']]);
        $p = $request->session()->get(self::PENDIENTE);
        if (! is_array($p) || $p['expira'] < now()->timestamp) {
            $request->session()->forget(self::PENDIENTE);
            throw ValidationException::withMessages(['codigo' => 'Vuelva a ingresar su correo y contraseña.']);
        }
        $clave = "dos-pasos-login:{$p['id']}";
        if (RateLimiter::tooManyAttempts($clave, self::INTENTOS)) {
            $request->session()->forget(self::PENDIENTE);
            throw ValidationException::withMessages(['codigo' => 'Demasiados intentos. Vuelva a iniciar sesión en unos minutos.']);
        }

        $u = User::query()->find($p['id']);
        $valido = $u !== null && $u->tieneDosPasos() && $u->puedeIngresar() && (isset($d['recuperacion'])
            ? $this->dosPasos->usarRecuperacion($u, $d['recuperacion'])
            : $this->dosPasos->verificar($u->two_factor_secret, (string) $d['codigo'], $u->id));
        if (! $valido) {
            RateLimiter::hit($clave, 300);
            activity('auth')->event('dos_pasos_fallido')->withProperties(['user_id' => $p['id'], 'ip' => $request->ip()])->log('Código de verificación en dos pasos incorrecto');
            throw ValidationException::withMessages([isset($d['recuperacion']) ? 'recuperacion' : 'codigo' => 'El código no es válido.']);
        }

        RateLimiter::clear($clave);
        $request->session()->forget(self::PENDIENTE);

        return response()->json(['data' => $auth->iniciar($request, $u, (bool) $p['remember'])]);
    }

    private function exigirContrasena(Request $request): void
    {
        $request->validate(['password' => ['required', 'current_password']], [], ['password' => 'contraseña']);
    }

    /**
     * Quitar o renovar la protección pide también el código del teléfono (o uno de recuperación): con la sesión y la
     * contraseña robadas no basta para desactivarla ni para llevarse códigos nuevos.
     */
    private function exigirCodigo(Request $request): void
    {
        $codigo = (string) $request->validate(['codigo' => ['required', 'string', 'max:20']], [], ['codigo' => 'código'])['codigo'];
        $u = $request->user();
        $valido = preg_match('/^\d{6}$/', $codigo)
            ? $this->dosPasos->verificar($u->two_factor_secret, $codigo, $u->id)
            : $this->dosPasos->usarRecuperacion($u, $codigo);
        if (! $valido) {
            activity('auth')->causedBy($u)->event('dos_pasos_fallido')->withProperties(['ip' => $request->ip()])->log('Código incorrecto al cambiar la verificación en dos pasos');
            throw ValidationException::withMessages(['codigo' => 'El código no es válido.']);
        }
    }
}
