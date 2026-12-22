<?php

namespace App\Integrations\SunatApi\Resources;

use App\Integrations\SunatApi\SunatApiClient;
use App\Integrations\SunatApi\SunatApiResponse;

/** SIRE, Registro de Compras Electrónico (carpeta 17 de la colección). Trabaja contra SUNAT real: no hay beta. */
final class SireApi
{
    public function __construct(private readonly SunatApiClient $client) {}

    /**
     * Credenciales SOL y de la aplicación SIRE registrada en SUNAT SOL. Pasan directo a la API: aquí no se guardan
     * y el registro de integración las oculta.
     *
     * @param  array{sol_user: string, sol_pass: string, client_id: string, client_secret: string}  $credenciales
     */
    public function activar(array $credenciales): SunatApiResponse
    {
        return $this->client->post('/sire/activar', $credenciales);
    }

    /** Limpia las credenciales SIRE de la empresa en la API. */
    public function desactivar(): SunatApiResponse
    {
        return $this->client->post('/sire/desactivar');
    }

    /** Periodos RCE abiertos y cerrados de los últimos 24 meses (5.33). Sin SIRE activo responde codigo_error sire_no_activado. */
    public function periodos(): SunatApiResponse
    {
        return $this->client->get('/sire/periodos');
    }
}
