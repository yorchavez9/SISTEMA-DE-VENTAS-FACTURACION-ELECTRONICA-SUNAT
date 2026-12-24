<?php

namespace App\Modules\Auth\Support;

use App\Models\User;
use App\Modules\Auth\Notifications\AvisoSeguridad;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Recuperar el acceso sin abrir una puerta trasera: todo cambio queda en la auditoría y llega un aviso al correo del
 * usuario. Quitar los dos pasos lo hace otra persona con autoridad sobre él (el propietario o el administrador de su
 * empresa; para el propietario, soporte; para el superadmin, solo la consola del servidor).
 */
final class RecuperacionCuenta
{
    public function quitarDosPasos(User $usuario, ?User $actor, string $motivo): void
    {
        $usuario->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();
        activity('auth')->causedBy($actor ?? $usuario)->performedOn($usuario)->event('dos_pasos_quitado')
            ->tap(fn ($a) => $a->empresa_id = $usuario->ultima_empresa_id)
            ->log("Verificación en dos pasos quitada a {$usuario->name}: {$motivo}");
        $this->avisar($usuario, 'Se quitó la verificación en dos pasos', "Se quitó la verificación en dos pasos de su cuenta ({$motivo}). Vuelva a activarla desde «Seguridad».");
    }

    /** Nueva contraseña puesta por otro (o por la consola): cierra sus sesiones abiertas. */
    public function cambiarContrasena(User $usuario, string $password): void
    {
        $usuario->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
        $this->cerrarSesiones($usuario);
    }

    public function cerrarSesiones(User $usuario): void
    {
        $usuario->tokens()->delete();
        DB::table(config('session.table', 'sessions'))->where('user_id', $usuario->id)->delete();
    }

    public function avisar(User $usuario, string $asunto, string $detalle): void
    {
        // Si el correo falla, el cambio ya hecho no se deshace: queda en el log.
        rescue(fn () => $usuario->notify(new AvisoSeguridad($asunto, $detalle)), report: true);
    }
}
