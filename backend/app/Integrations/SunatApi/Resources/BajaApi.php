<?php

namespace App\Integrations\SunatApi\Resources;

use App\Integrations\SunatApi\SunatApiClient;
use App\Integrations\SunatApi\SunatApiResponse;
use App\Models\Baja;

/** Anulación de comprobantes aceptados: facturas por /anulaciones (carpeta 09) y boletas por /resumenes (carpeta 08). */
final class BajaApi
{
    public function __construct(private readonly SunatApiClient $client) {}

    public function crear(Baja $b): SunatApiResponse
    {
        $c = $b->comprobante;
        if ($b->via === Baja::RESUMEN) {
            return $this->client->post('/resumenes', [
                'fecha_resumen' => $c->fecha_emision->toDateString(),
                'anular' => [['id' => $c->api_id, 'motivo' => $b->motivo]],
            ], $b);
        }

        return $this->client->post('/anulaciones', [
            'fecha_generacion' => $c->fecha_emision->toDateString(), // la de los comprobantes que se dan de baja
            'fecha_comunicacion' => today()->toDateString(),
            'detalles' => [[
                'tipo_documento' => $c->tipo_comprobante, 'serie' => $c->serie, 'correlativo' => (string) $c->correlativo, 'motivo' => $b->motivo,
            ]],
        ], $b);
    }

    /** Las más recientes primero. */
    public function listar(Baja $b): SunatApiResponse
    {
        return $this->client->get($this->ruta($b), $b->via === Baja::RESUMEN ? ['tipo' => 'anulacion'] : [], $b);
    }

    public function estado(Baja $b): SunatApiResponse
    {
        return $this->client->get("{$this->ruta($b)}/{$b->api_id}/estado", [], $b);
    }

    /** @param 'xml'|'cdr' $archivo */
    public function archivo(Baja $b, string $archivo): SunatApiResponse
    {
        return $this->client->descargar("{$this->ruta($b)}/{$b->api_id}/{$archivo}", [], $b);
    }

    private function ruta(Baja $b): string
    {
        return $b->via === Baja::RESUMEN ? '/resumenes' : '/anulaciones';
    }
}
