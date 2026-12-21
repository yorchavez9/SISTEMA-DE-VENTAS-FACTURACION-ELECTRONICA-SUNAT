<?php

namespace App\Integrations\SunatApi\Resources;

use App\Integrations\SunatApi\SunatApiClient;
use App\Integrations\SunatApi\SunatApiResponse;

/** Carpeta 16 de la colección: reportes que la API arma con los comprobantes que recibió. Todos exigen fecha_desde/fecha_hasta. */
final class ReporteApi
{
    public const REPORTES = ['registro-ventas', 'ventas-consolidado', 'notas', 'por-sucursal', 'por-cliente'];

    public function __construct(private readonly SunatApiClient $client) {}

    /** @param array<string, mixed> $filtros fecha_desde, fecha_hasta y los propios de cada reporte (tipos[], estado_sunat, client_num_doc) */
    public function consultar(string $reporte, array $filtros): SunatApiResponse
    {
        return $this->client->get("/reportes/{$reporte}", $filtros);
    }

    /**
     * Registro de ventas como archivo. El PDF responde 500 en beta (2026-12-21): solo se ofrece Excel.
     *
     * @param  array<string, mixed>  $filtros
     */
    public function registroVentasExcel(array $filtros): SunatApiResponse
    {
        return $this->client->descargar('/reportes/registro-ventas', [...$filtros, 'formato' => 'excel']);
    }
}
