<?php

namespace App\Integrations\SunatApi\Resources;

use App\Integrations\SunatApi\SunatApiClient;
use App\Integrations\SunatApi\SunatApiResponse;
use Illuminate\Database\Eloquent\Model;

/**
 * Cotizaciones y notas de venta (carpetas 21 y 22 de la colección): documentos internos de la API, no van a SUNAT.
 * Solo lo documentado: crear, actualizar, estado (cotización), PDF y pagos (nota de venta).
 */
final class DocumentoInternoApi
{
    public const COTIZACIONES = '/cotizaciones';

    public const NOTAS_VENTA = '/notas-venta';

    public function __construct(private readonly SunatApiClient $client) {}

    /** @param array<string, mixed> $payload */
    public function crear(string $recurso, array $payload, Model $doc): SunatApiResponse
    {
        return $this->client->post($recurso, $payload, $doc);
    }

    /** @param array<string, mixed> $payload */
    public function actualizar(string $recurso, int $apiId, array $payload, Model $doc): SunatApiResponse
    {
        return $this->client->put("{$recurso}/{$apiId}", $payload, $doc);
    }

    /** @param 'borrador'|'enviada'|'aceptada'|'rechazada'|'vencida' $estado */
    public function estadoCotizacion(int $apiId, string $estado, Model $doc): SunatApiResponse
    {
        return $this->client->put(self::COTIZACIONES."/{$apiId}/estado", ['estado' => $estado], $doc);
    }

    /** @param 'a4'|'a5'|'ticket-80'|'ticket-58' $formato */
    public function pdf(string $recurso, int $apiId, string $formato, Model $doc): SunatApiResponse
    {
        return $this->client->descargar("{$recurso}/{$apiId}/pdf", ['format' => $formato], $doc);
    }

    /** @param array{monto: float, fecha: string, metodo: string, referencia?: string} $pago */
    public function registrarPago(int $apiId, array $pago, Model $doc): SunatApiResponse
    {
        return $this->client->post(self::NOTAS_VENTA."/{$apiId}/pagos", $pago, $doc);
    }

    public function eliminarPago(int $apiId, int $pagoId, Model $doc): SunatApiResponse
    {
        return $this->client->delete(self::NOTAS_VENTA."/{$apiId}/pagos/{$pagoId}", $doc);
    }
}
