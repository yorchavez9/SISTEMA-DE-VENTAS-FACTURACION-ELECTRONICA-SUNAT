<?php

namespace App\Integrations\SunatApi\Resources;

use App\Integrations\SunatApi\SunatApiClient;
use App\Integrations\SunatApi\SunatApiResponse;
use App\Models\Retencion;

/** Comprobantes de retención (carpeta 18 de la colección, tipo 20). */
final class RetencionApi
{
    public function __construct(private readonly SunatApiClient $client) {}

    /** @param array<string, mixed> $payload */
    public function crear(Retencion $r, array $payload): SunatApiResponse
    {
        return $this->client->post('/retenciones', $payload, $r);
    }

    /** Filtro documentado: proveedor_num_doc. */
    public function listar(Retencion $r, string $proveedor): SunatApiResponse
    {
        return $this->client->get('/retenciones', ['proveedor_num_doc' => $proveedor, 'per_page' => 50], $r);
    }

    public function ver(Retencion $r): SunatApiResponse
    {
        return $this->client->get("/retenciones/{$r->api_id}", [], $r);
    }

    /** @param 'xml'|'cdr'|'pdf' $archivo */
    public function archivo(Retencion $r, string $archivo): SunatApiResponse
    {
        return $this->client->descargar("/retenciones/{$r->api_id}/{$archivo}", $archivo === 'pdf' ? ['format' => 'a4'] : [], $r);
    }
}
