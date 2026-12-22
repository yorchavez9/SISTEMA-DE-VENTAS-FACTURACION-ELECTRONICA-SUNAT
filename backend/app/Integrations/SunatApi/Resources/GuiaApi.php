<?php

namespace App\Integrations\SunatApi\Resources;

use App\Integrations\SunatApi\SunatApiClient;
use App\Integrations\SunatApi\SunatApiResponse;
use App\Models\Guia;

/** Guías de remisión remitente (carpeta 10 de la colección, tipo 09). */
final class GuiaApi
{
    public function __construct(private readonly SunatApiClient $client) {}

    /** @param array<string, mixed> $payload */
    public function crear(Guia $g, array $payload): SunatApiResponse
    {
        return $this->client->post('/guias-remision', $payload, $g);
    }

    /**
     * «Actualizar guía rechazada»: corrige una no aceptada para reenviarla.
     *
     * @param  array<string, mixed>  $payload
     */
    public function corregir(Guia $g, array $payload): SunatApiResponse
    {
        return $this->client->put("/guias-remision/{$g->api_id}", $payload, $g);
    }

    /** Filtro documentado: por_pagina. */
    public function listar(Guia $g): SunatApiResponse
    {
        return $this->client->get('/guias-remision', ['por_pagina' => 50], $g);
    }

    /** Las guías van por la API REST de SUNAT (GRE): el resultado se conoce consultando el ticket. */
    public function estado(Guia $g): SunatApiResponse
    {
        return $this->client->get("/guias-remision/{$g->api_id}/estado", [], $g);
    }

    /** @param 'pdf'|'xml'|'cdr' $archivo */
    public function archivo(Guia $g, string $archivo): SunatApiResponse
    {
        return $this->client->descargar("/guias-remision/{$g->api_id}/{$archivo}", $archivo === 'pdf' ? ['format' => 'a4'] : [], $g);
    }
}
