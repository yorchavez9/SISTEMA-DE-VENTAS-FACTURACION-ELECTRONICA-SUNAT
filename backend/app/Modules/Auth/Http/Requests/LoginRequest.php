<?php

namespace App\Modules\Auth\Http\Requests;

use Illuminate\Auth\Events\Lockout;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class LoginRequest extends FormRequest
{
    private const MAX_INTENTOS = 5;

    /** Contra un mismo correo desde muchas IP (relleno de credenciales): tope por correo en 15 minutos. */
    private const MAX_INTENTOS_CORREO = 20;

    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:150'],
            'password' => ['required', 'string', 'max:255'],
            'remember' => ['sometimes', 'boolean'],
        ];
    }

    public function asegurarSinBloqueo(): void
    {
        $clave = match (true) {
            RateLimiter::tooManyAttempts($this->claveLimite(), self::MAX_INTENTOS) => $this->claveLimite(),
            RateLimiter::tooManyAttempts($this->claveCorreo(), self::MAX_INTENTOS_CORREO) => $this->claveCorreo(),
            default => null,
        };
        if ($clave === null) {
            return;
        }

        event(new Lockout($this));
        $this->auditar('bloqueo', 'Inicio de sesión bloqueado por intentos fallidos');
        $segundos = RateLimiter::availableIn($clave);

        throw ValidationException::withMessages([
            'email' => "Demasiados intentos. Intente nuevamente en {$segundos} segundos.",
        ]);
    }

    public function registrarFallo(): void
    {
        RateLimiter::hit($this->claveLimite(), 60);
        RateLimiter::hit($this->claveCorreo(), 900);
        $this->auditar('login_fallido', 'Inicio de sesión fallido');
    }

    public function limpiarIntentos(): void
    {
        RateLimiter::clear($this->claveLimite());
        RateLimiter::clear($this->claveCorreo());
    }

    /** Rastro de intentos fallidos y bloqueos (nunca la contraseña). */
    private function auditar(string $evento, string $descripcion): void
    {
        activity('auth')->event($evento)
            ->withProperties(['email' => Str::lower((string) $this->input('email')), 'ip' => $this->ip()])
            ->log($descripcion);
    }

    private function claveCorreo(): string
    {
        return 'login-correo:'.Str::transliterate(Str::lower((string) $this->input('email')));
    }

    private function claveLimite(): string
    {
        return Str::transliterate(Str::lower((string) $this->input('email')).'|'.$this->ip());
    }
}
