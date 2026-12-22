<?php

namespace App\Integrations\SunatApi\Resources;

use App\Integrations\SunatApi\Contracts\RecursoComprobanteTributario;
use App\Integrations\SunatApi\SunatApiClient;
use App\Integrations\SunatApi\SunatApiResponse;
use App\Models\ComprobanteTributario;

/** Comprobantes de retención (carpeta 18 de la colección, tipo 20). */
final class RetencionApi implements RecursoComprobanteTributario
{
    public function __construct(private readonly SunatApiClient $client) {}

    public function crear(ComprobanteTributario $c, array $payload): SunatApiResponse
    {
        return $this->client->post('/retenciones', $payload, $c);
    }

    /** Filtro documentado: proveedor_num_doc. */
    public function listar(ComprobanteTributario $c, string $numDoc): SunatApiResponse
    {
        return $this->client->get('/retenciones', ['proveedor_num_doc' => $numDoc, 'per_page' => 50], $c);
    }

    public function ver(ComprobanteTributario $c): SunatApiResponse
    {
        return $this->client->get("/retenciones/{$c->api_id}", [], $c);
    }

    public function archivo(ComprobanteTributario $c, string $archivo, string $formato = 'a4'): SunatApiResponse
    {
        return $this->client->descargar("/retenciones/{$c->api_id}/{$archivo}", $archivo === 'pdf' ? ['format' => $formato] : [], $c);
    }
}
