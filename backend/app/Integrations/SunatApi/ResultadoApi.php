<?php

namespace App\Integrations\SunatApi;

/**
 * Clasificación de la respuesta de la API de facturación (plan §12.1).
 * Cupo agotado (429) y suscripción vencida (403) se reconocen por su codigo_error, como los envía
 * CheckDocumentLimit de la API: sin él, un 429 sería una caída pasajera y un 403 credenciales malas.
 */
enum ResultadoApi: string
{
    case Ok = 'ok';
    case Validacion = 'validacion';
    case Credenciales = 'credenciales';
    case NoEncontrado = 'no_encontrado';
    case Duplicado = 'duplicado';
    case Cupo = 'cupo';
    case Transitorio = 'transitorio';
    case Desconocido = 'desconocido';

    /** Códigos de error con los que la API niega la emisión por el plan. */
    private const CODIGOS_CUPO = ['limite_alcanzado', 'suscripcion_vencida'];

    public static function desdeHttp(int $status, ?string $estado, ?string $codigoError = null): self
    {
        return match (true) {
            in_array($codigoError, self::CODIGOS_CUPO, true) => self::Cupo,
            $status >= 200 && $status < 300 && $estado !== 'error' => self::Ok,
            $status === 401, $status === 403 => self::Credenciales,
            $status === 402 => self::Cupo,
            $status === 404 => self::NoEncontrado,
            $status === 409 => self::Duplicado,
            $status === 400, $status === 422 => self::Validacion,
            $status === 408, $status === 429, $status >= 500 => self::Transitorio,
            $status >= 200 && $status < 300 => self::Validacion, // estado=error con 2xx
            default => self::Desconocido,
        };
    }

    public function esReintentable(): bool
    {
        return $this === self::Transitorio;
    }
}
