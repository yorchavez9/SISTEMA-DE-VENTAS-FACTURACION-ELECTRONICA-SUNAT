<?php

namespace App\Integrations\SunatApi;

/**
 * Oculta secretos antes de guardar requests/responses en integracion_logs.
 */
final class Sanitizador
{
    private const CLAVES_SENSIBLES = [
        'sol_pass', 'sol_user', 'contrasena_certificado', 'certificado', 'client_secret', 'api_secret',
        'api_key', 'token', 'password', 'x-api-key', 'x-api-secret',
    ];

    /**
     * @param  array<mixed>  $datos
     * @return array<mixed>
     */
    public static function limpiar(array $datos): array
    {
        foreach ($datos as $clave => $valor) {
            if (is_string($clave) && in_array(strtolower($clave), self::CLAVES_SENSIBLES, true)) {
                $datos[$clave] = '***';
            } elseif (is_array($valor)) {
                $datos[$clave] = self::limpiar($valor);
            }
        }

        return $datos;
    }

    public static function limpiarTexto(string $cuerpo, int $max = 20000): string
    {
        $json = json_decode($cuerpo, true);

        if (is_array($json)) {
            $cuerpo = (string) json_encode(self::limpiar($json), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return mb_strlen($cuerpo) > $max ? mb_substr($cuerpo, 0, $max).'…[truncado]' : $cuerpo;
    }
}
