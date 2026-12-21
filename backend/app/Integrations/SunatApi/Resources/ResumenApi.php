<?php

namespace App\Integrations\SunatApi\Resources;

use App\Integrations\SunatApi\SunatApiClient;
use App\Integrations\SunatApi\SunatApiResponse;
use App\Models\ResumenDiario;

/** Resumen diario de boletas (carpeta 08 de la colección). */
final class ResumenApi
{
    public function __construct(private readonly SunatApiClient $client) {}

    /** La API toma TODAS sus boletas pendientes de esa fecha. */
    public function crear(ResumenDiario $r): SunatApiResponse
    {
        return $this->client->post('/resumenes', ['fecha_resumen' => $r->fecha_resumen->toDateString()], $r);
    }

    public function estado(ResumenDiario $r): SunatApiResponse
    {
        return $this->client->get("/resumenes/{$r->api_id}/estado", [], $r);
    }

    /** @param 'xml'|'cdr' $archivo */
    public function archivo(ResumenDiario $r, string $archivo): SunatApiResponse
    {
        return $this->client->descargar("/resumenes/{$r->api_id}/{$archivo}", [], $r);
    }
}
