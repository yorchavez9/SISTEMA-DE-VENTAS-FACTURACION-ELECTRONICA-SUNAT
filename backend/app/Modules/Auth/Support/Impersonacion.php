<?php

namespace App\Modules\Auth\Support;

use App\Models\Actividad;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Soporte: el superadmin entra como el propietario de una cuenta para ver lo que ve. La sesión guarda quién es en
 * realidad; todo lo que se registre en la auditoría mientras tanto lleva `impersonado_por`.
 */
final class Impersonacion
{
    public const SESION = 'impersonador_id';

    public const INICIO = 'impersonacion_inicio';

    public static function impersonadorId(): ?int
    {
        $request = request();
        if (! $request?->hasSession()) {
            return null;
        }
        $id = $request->session()->get(self::SESION);

        return is_int($id) ? $id : null;
    }

    public function iniciar(Request $request, User $superadmin, User $destino): void
    {
        abort_if(self::impersonadorId() !== null, 422, 'Ya está dentro de otra cuenta. Vuelva primero a la plataforma.');
        abort_if($destino->es_superadmin, 422, 'No se puede entrar como otro superadmin.');
        abort_unless($destino->puedeIngresar(), 422, 'El propietario o su cuenta están inactivos: no se puede entrar.');

        $this->registrar($superadmin, $destino, 'impersonacion_inicio', "Soporte ({$superadmin->name}) entró como {$destino->name}");
        Auth::guard('web')->login($destino);
        $request->session()->regenerate();
        $request->session()->put([self::SESION => $superadmin->id, self::INICIO => now()->getTimestamp()]);
    }

    /** Sin hora de inicio (sesiones anteriores) también se considera vencida. */
    public static function vencida(Request $request): bool
    {
        $inicio = $request->session()->get(self::INICIO);

        return ! is_int($inicio) || now()->getTimestamp() - $inicio > config('auth.impersonacion_minutos') * 60;
    }

    /** Se acabó el tiempo: se cierra toda la sesión y el superadmin vuelve a entrar con sus dos pasos. */
    public function expirar(Request $request): void
    {
        $superadmin = User::query()->find(self::impersonadorId());
        $destino = $request->user();
        if ($superadmin && $destino) {
            $this->registrar($superadmin, $destino, 'impersonacion_fin', "Soporte ({$superadmin->name}) salió de la sesión de {$destino->name}: se acabó el tiempo");
        }
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    public function terminar(Request $request): User
    {
        $id = self::impersonadorId();
        $superadmin = $id ? User::query()->whereKey($id)->where('es_superadmin', true)->first() : null;
        abort_if($superadmin === null || ! $superadmin->puedeIngresar(), 422, 'No hay una sesión de soporte que terminar.');

        /** @var User $destino */
        $destino = $request->user();
        $this->registrar($superadmin, $destino, 'impersonacion_fin', "Soporte ({$superadmin->name}) salió de la sesión de {$destino->name}");
        $request->session()->forget([self::SESION, self::INICIO]);
        Auth::guard('web')->login($superadmin);
        $request->session()->regenerate();

        return $superadmin;
    }

    /** En la auditoría de la empresa del cliente, para que vea que soporte entró. */
    private function registrar(User $superadmin, User $destino, string $evento, string $mensaje): void
    {
        activity('auth')->causedBy($superadmin)->performedOn($destino)->event($evento)
            ->tap(fn (Actividad $a) => $a->empresa_id = $destino->ultima_empresa_id)
            ->log($mensaje);
    }
}
