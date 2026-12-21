<?php

namespace App\Integrations\SunatApi\Resources;

use App\Integrations\SunatApi\SunatApiClient;
use App\Integrations\SunatApi\SunatApiResponse;

/**
 * Consultas a SUNAT (carpeta 14 de la colección). Los nombres de los parámetros son los que valida la API real,
 * que difieren de los ejemplos: `monto` (no monto_total), fecha dd/mm/aaaa y, en el CDR, `tipo_documento` (no tipo_doc).
 * Ambas exigen que la cuenta de la API tenga client_id/client_secret de SUNAT.
 */
final class ConsultaCpeApi
{
    public function __construct(private readonly SunatApiClient $client) {}

    /** @param array{ruc_emisor: string, tipo_doc: string, serie: string, correlativo: int, fecha_emision: string, monto: string} $p fecha en dd/mm/aaaa */
    public function estado(array $p): SunatApiResponse
    {
        return $this->client->get('/consultar-cpe', $p);
    }

    /** @param array{ruc_emisor: string, tipo_documento: string, serie: string, correlativo: string} $p */
    public function cdr(array $p): SunatApiResponse
    {
        return $this->client->post('/consultar-cdr', $p);
    }
}
