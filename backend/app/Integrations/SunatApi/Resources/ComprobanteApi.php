<?php

namespace App\Integrations\SunatApi\Resources;

use App\Integrations\SunatApi\SunatApiClient;
use App\Integrations\SunatApi\SunatApiResponse;
use App\Models\Comprobante;

/** Facturas, boletas y notas de crédito (carpetas 04, 05 y 06 de la colección). */
final class ComprobanteApi
{
    private const RECURSOS = [Comprobante::FACTURA => '/facturas', Comprobante::BOLETA => '/boletas', Comprobante::NOTA_CREDITO => '/notas-credito', Comprobante::NOTA_DEBITO => '/notas-debito'];

    public function __construct(private readonly SunatApiClient $client) {}

    /** @param array<string, mixed> $payload */
    public function crear(Comprobante $c, array $payload): SunatApiResponse
    {
        return $this->client->post($this->ruta($c), $payload, $c);
    }

    /** Los resultados llegan en datos.datos (comprobado en beta). */
    public function buscar(Comprobante $c): SunatApiResponse
    {
        return $this->client->get($this->ruta($c), ['serie' => $c->serie, 'correlativo' => $c->correlativo], $c);
    }

    public function ver(Comprobante $c): SunatApiResponse
    {
        return $this->client->get("{$this->ruta($c)}/{$c->api_id}", [], $c);
    }

    public function enviar(Comprobante $c): SunatApiResponse
    {
        return $this->client->post("{$this->ruta($c)}/{$c->api_id}/enviar", [], $c);
    }

    /**
     * Corrige uno no aceptado; la API lo reenvía a SUNAT por su cuenta.
     *
     * @param  array<string, mixed>  $payload
     */
    public function corregir(Comprobante $c, array $payload): SunatApiResponse
    {
        return $this->client->put("{$this->ruta($c)}/{$c->api_id}", $payload, $c);
    }

    /** Solo existe para boletas no aceptadas. */
    public function eliminar(Comprobante $c): SunatApiResponse
    {
        return $this->client->delete("{$this->ruta($c)}/{$c->api_id}", $c);
    }

    /** @param 'pdf'|'xml'|'cdr' $archivo */
    public function archivo(Comprobante $c, string $archivo, ?string $formato = null): SunatApiResponse
    {
        return $this->client->descargar("{$this->ruta($c)}/{$c->api_id}/{$archivo}", $formato ? ['format' => $formato] : [], $c);
    }

    private function ruta(Comprobante $c): string
    {
        return self::RECURSOS[$c->tipo_comprobante];
    }
}
