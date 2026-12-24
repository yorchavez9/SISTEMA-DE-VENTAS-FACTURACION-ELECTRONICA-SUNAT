<?php

use App\Models\User;
use App\Modules\Auth\Support\DosPasos;
use Illuminate\Database\Migrations\Migration;

/** Los códigos de recuperación ya guardados pasan a guardarse como hash (ver DosPasos::resguardar). */
return new class extends Migration
{
    public function up(): void
    {
        User::query()->whereNotNull('two_factor_recovery_codes')->each(function (User $u): void {
            $codigos = $u->two_factor_recovery_codes ?? [];
            $huellas = array_map(fn (string $c) => strlen($c) === 64 && ctype_xdigit($c) ? $c : DosPasos::huella($c), $codigos);
            $u->forceFill(['two_factor_recovery_codes' => $huellas])->saveQuietly();
        });
    }

    public function down(): void
    {
        // Irreversible a propósito: un hash no devuelve el código.
    }
};
