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
        if (! RateLimiter::tooManyAttempts($this->claveLimite(), self::MAX_INTENTOS)) {
            return;
        }

        event(new Lockout($this));
        $segundos = RateLimiter::availableIn($this->claveLimite());

        throw ValidationException::withMessages([
            'email' => "Demasiados intentos. Intente nuevamente en {$segundos} segundos.",
        ]);
    }

    public function registrarFallo(): void
    {
        RateLimiter::hit($this->claveLimite(), 60);
    }

    public function limpiarIntentos(): void
    {
        RateLimiter::clear($this->claveLimite());
    }

    private function claveLimite(): string
    {
        return Str::transliterate(Str::lower((string) $this->input('email')).'|'.$this->ip());
    }
}
