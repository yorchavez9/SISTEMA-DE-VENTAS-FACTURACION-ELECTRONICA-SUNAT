<?php

namespace App\Integrations\SunatApi\Resources;

use App\Integrations\SunatApi\SunatApiClient;
use App\Integrations\SunatApi\SunatApiResponse;

/**
 * Endpoints de tenant de la colección (carpetas 01, 03 y 14).
 * Los demás recursos (facturas, boletas, notas, guías…) se agregan en sus fases.
 */
final class EmpresaApi
{
    public function __construct(private readonly SunatApiClient $client) {}

    /** GET /empresa — régimen, plan, contadores, certificado. */
    public function perfil(): SunatApiResponse
    {
        return $this->client->get('/empresa');
    }

    /** GET /sunat/estado — circuit breaker: disponible, circuit, fallas, entorno. */
    public function estadoSunat(): SunatApiResponse
    {
        return $this->client->get('/sunat/estado');
    }

    /** GET /suscripcion/uso — documentos emitidos vs límite del plan. */
    public function uso(): SunatApiResponse
    {
        return $this->client->get('/suscripcion/uso');
    }
}
