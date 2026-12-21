<?php

namespace App\Integrations\SunatApi\Exceptions;

use App\Integrations\SunatApi\SunatApiResponse;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * La API rechazó una operación solicitada por el usuario.
 * Nunca se responde 401/403: el frontend los interpretaría como sesión vencida.
 */
final class ApiFacturacionException extends RuntimeException
{
    public function __construct(public readonly SunatApiResponse $respuesta, private readonly ?string $detalle = null)
    {
        parent::__construct($detalle ?? $respuesta->mensajeError());
    }

    /** Devuelve la respuesta si fue exitosa; si no, lanza la excepción. */
    public static function exigir(SunatApiResponse $respuesta): SunatApiResponse
    {
        return $respuesta->ok() ? $respuesta : throw new self($respuesta);
    }

    public function render(): JsonResponse
    {
        $errores = [];
        foreach ($this->respuesta->errores ?? [] as $campo => $mensajes) {
            if (is_string($campo)) {
                $errores[$campo] = array_values(array_filter((array) $mensajes, 'is_string'));
            }
        }

        return response()->json(array_filter([
            'message' => 'API de facturación: '.$this->getMessage(),
            'code' => 'api_'.$this->respuesta->resultado->value,
            'correlation_id' => $this->respuesta->correlationId,
            'errors' => array_filter($errores),
        ]), $this->respuesta->esReintentable() ? 503 : 422);
    }
}
