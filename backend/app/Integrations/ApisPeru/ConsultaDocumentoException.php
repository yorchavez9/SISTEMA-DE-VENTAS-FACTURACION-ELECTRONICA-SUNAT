<?php

namespace App\Integrations\ApisPeru;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** Nunca responde 401/403: el frontend los interpretaría como sesión vencida. */
final class ConsultaDocumentoException extends RuntimeException
{
    public const SIN_CONFIGURAR = 'consulta_sin_configurar';

    public const TOKEN = 'consulta_token';

    public const NO_ENCONTRADO = 'consulta_no_encontrado';

    public const NO_DISPONIBLE = 'consulta_no_disponible';

    public function __construct(string $mensaje, public readonly string $codigo)
    {
        parent::__construct($mensaje);
    }

    /** Es un resultado esperable y ya queda en integracion_logs: no se duplica en el log de errores. */
    public function report(): void {}

    public function render(): JsonResponse
    {
        return response()->json(
            ['message' => $this->getMessage(), 'code' => $this->codigo],
            $this->codigo === self::NO_DISPONIBLE ? 503 : 422,
        );
    }
}
