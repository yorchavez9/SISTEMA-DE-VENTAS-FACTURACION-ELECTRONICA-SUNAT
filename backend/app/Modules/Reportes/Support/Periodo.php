<?php

namespace App\Modules\Reportes\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class Periodo
{
    /**
     * Valida desde/hasta (máximo un año) junto con las reglas propias del reporte.
     *
     * @param  array<string, mixed>  $reglas
     * @return array<string, mixed>
     */
    public static function validar(Request $request, array $reglas): array
    {
        $f = $request->validate([
            'desde' => ['required', 'date_format:Y-m-d'],
            'hasta' => ['required', 'date_format:Y-m-d', 'after_or_equal:desde'],
            ...$reglas,
        ]);
        if (CarbonImmutable::parse($f['desde'])->addYear()->lte(CarbonImmutable::parse($f['hasta']))) {
            throw ValidationException::withMessages(['hasta' => 'El rango no puede superar un año.']);
        }

        return $f;
    }

    /** Los motores devuelven sumas como texto (MySQL) o como float (SQLite). */
    public static function numero(mixed $v, int $decimales = 2): string
    {
        return (string) BigDecimal::of(is_float($v) ? sprintf('%.6F', $v) : (string) ($v ?? 0))->toScale($decimales, RoundingMode::HalfUp);
    }
}
