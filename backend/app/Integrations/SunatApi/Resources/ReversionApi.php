<?php

namespace App\Integrations\SunatApi\Resources;

use App\Integrations\SunatApi\SunatApiClient;
use App\Integrations\SunatApi\SunatApiResponse;
use App\Models\ComprobanteTributario;
use App\Models\Reversion;

/**
 * Reversión (RR) de retenciones y percepciones aceptadas (carpeta 20). La API la guarda junto con las comunicaciones
 * de baja: su estado y su lista se consultan en /anulaciones.
 */
final class ReversionApi
{
    public function __construct(private readonly SunatApiClient $client) {}

    public function crear(Reversion $r, ComprobanteTributario $d): SunatApiResponse
    {
        return $this->client->post('/reversiones', [
            'fecha_generacion' => $d->fecha_emision->toDateString(), // la del comprobante que se revierte
            'fecha_comunicacion' => today()->toDateString(),
            'detalles' => [['tipo_documento' => $d->tipoDocumento(), 'serie' => $d->serie, 'correlativo' => (string) $d->correlativo, 'motivo' => $r->motivo]],
        ], $r);
    }

    /** Las más recientes primero. */
    public function listar(Reversion $r): SunatApiResponse
    {
        return $this->client->get('/anulaciones', [], $r);
    }

    public function estado(Reversion $r): SunatApiResponse
    {
        return $this->client->get("/anulaciones/{$r->api_id}/estado", [], $r);
    }
}
