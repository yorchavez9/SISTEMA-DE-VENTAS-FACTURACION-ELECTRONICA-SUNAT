<?php

namespace App\Modules\Auth\Console;

use App\Models\User;
use App\Modules\Auth\Support\RecuperacionCuenta;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

/**
 * Último recurso del superadmin (olvidó la contraseña y perdió el teléfono y los códigos): solo desde la consola del
 * servidor, que es la prueba de identidad. Pone una contraseña nueva, quita los dos pasos y cierra sus sesiones.
 */
final class RecuperarSuperadmin extends Command
{
    protected $signature = 'superadmin:recuperar {email : Correo del superadmin}';

    protected $description = 'Recupera el acceso de un superadmin: nueva contraseña, sin dos pasos y sesiones cerradas';

    public function handle(RecuperacionCuenta $recuperacion): int
    {
        $user = User::query()->where('email', $this->argument('email'))->where('es_superadmin', true)->first();
        if ($user === null) {
            $this->error('No hay un superadmin con ese correo.');

            return self::FAILURE;
        }

        $password = (string) $this->secret('Nueva contraseña (12+ caracteres, mayúsculas, minúsculas y números)');
        $validacion = Validator::make(
            ['password' => $password, 'password_confirmation' => (string) $this->secret('Repita la contraseña')],
            ['password' => ['required', 'confirmed', Password::min(12)->letters()->mixedCase()->numbers()]],
        );
        if ($validacion->fails()) {
            $this->error($validacion->errors()->first('password'));

            return self::FAILURE;
        }

        $recuperacion->cambiarContrasena($user, $password);
        activity('auth')->causedBy($user)->performedOn($user)->log('Acceso de superadmin recuperado desde la consola');
        if ($user->tieneDosPasos()) {
            $recuperacion->quitarDosPasos($user, null, 'recuperación desde la consola del servidor');
        }
        $recuperacion->avisar($user, 'Su contraseña cambió', 'Su acceso se recuperó desde la consola del servidor. Al entrar, vuelva a activar la verificación en dos pasos.');
        $this->info('Listo. Inicie sesión y active de nuevo la verificación en dos pasos.');

        return self::SUCCESS;
    }
}
