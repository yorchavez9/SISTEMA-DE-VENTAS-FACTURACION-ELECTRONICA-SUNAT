<?php

namespace App\Integrations\SunatApi\Resources;

use App\Integrations\SunatApi\SunatApiClient;
use App\Integrations\SunatApi\SunatApiResponse;
use App\Models\LiquidacionCompra;

/** Liquidaciones de compra (carpeta 24 de la colección, tipo 04). */
final class LiquidacionApi
{
    public function __construct(private readonly SunatApiClient $client) {}

    /** @param array<string, mixed> $payload */
    public function crear(LiquidacionCompra $l, array $payload): SunatApiResponse
    {
        return $this->client->post('/liquidaciones-compra', $payload, $l);
    }

    /** Filtros documentados: serie, vendedor_num_doc, por_pagina. */
    public function listar(LiquidacionCompra $l): SunatApiResponse
    {
        return $this->client->get('/liquidaciones-compra', ['serie' => $l->serie, 'vendedor_num_doc' => $l->vendedor_num_doc, 'por_pagina' => 50], $l);
    }

    /** «Ver liquidación»: detalle con estado SUNAT. */
    public function ver(LiquidacionCompra $l): SunatApiResponse
    {
        return $this->client->get("/liquidaciones-compra/{$l->api_id}", [], $l);
    }

    /**
     * «Revertir (RR)»: va en un resumen de reversiones. Respuesta comprobada en beta: datos.{voided_id, identifier, sunat_status};
     * mientras SUNAT responde, la liquidación queda en anulacion_en_proceso y luego en anulado.
     */
    public function revertir(LiquidacionCompra $l, string $causal, string $motivo): SunatApiResponse
    {
        return $this->client->post("/liquidaciones-compra/{$l->api_id}/reversion", ['causal' => $causal, 'motivo' => $motivo], $l);
    }

    /** IGV y renta retenidos del periodo (AAAA-MM), para el Formulario 617. */
    public static function reporteRetenciones(SunatApiClient $client, string $periodo): SunatApiResponse
    {
        return $client->get('/liquidaciones-compra/reporte-retenciones', ['periodo' => $periodo]);
    }

    /** @param 'pdf'|'xml'|'cdr' $archivo */
    public function archivo(LiquidacionCompra $l, string $archivo): SunatApiResponse
    {
        return $this->client->descargar("/liquidaciones-compra/{$l->api_id}/{$archivo}", $archivo === 'pdf' ? ['formato' => 'a4'] : [], $l);
    }
}
