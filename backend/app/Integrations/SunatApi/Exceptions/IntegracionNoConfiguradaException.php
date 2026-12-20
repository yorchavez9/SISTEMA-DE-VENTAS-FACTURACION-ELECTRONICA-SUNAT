<?php

namespace App\Integrations\SunatApi\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * La empresa aún no completó el asistente de facturación electrónica (plan §8.1).
 */
final class IntegracionNoConfiguradaException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('La facturación electrónica de la empresa no está configurada o verificada.');
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'code' => 'integracion_no_configurada'], 409);
    }
}
