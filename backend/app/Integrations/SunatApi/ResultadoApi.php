<?php

namespace App\Integrations\SunatApi;

/**
 * Clasificación de la respuesta de la API de facturación (plan §12.1).
 * Los códigos de cupo y duplicado no están documentados en la colección: se asumen 402 y 409
 * hasta que el proveedor confirme (plan §2.2).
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

    public static function desdeHttp(int $status, ?string $estado): self
    {
        return match (true) {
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
