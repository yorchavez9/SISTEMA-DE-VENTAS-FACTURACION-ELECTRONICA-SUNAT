<?php

namespace App\Integrations\SunatApi\Resources;

use App\Integrations\SunatApi\SunatApiClient;
use App\Integrations\SunatApi\SunatApiResponse;

/**
 * Sucursales y series (carpeta 01 de la colección).
 */
final class OrganizacionApi
{
    public function __construct(private readonly SunatApiClient $client) {}

    public function sucursales(): SunatApiResponse
    {
        return $this->client->get('/sucursales', ['por_pagina' => 100]);
    }

    /** @param array<string, mixed> $datos */
    public function crearSucursal(array $datos): SunatApiResponse
    {
        return $this->client->post('/sucursales', $datos);
    }

    /** @param array<string, mixed> $datos */
    public function actualizarSucursal(int $id, array $datos): SunatApiResponse
    {
        return $this->client->put("/sucursales/{$id}", $datos);
    }

    public function eliminarSucursal(int $id): SunatApiResponse
    {
        return $this->client->delete("/sucursales/{$id}");
    }

    public function series(): SunatApiResponse
    {
        return $this->client->get('/series', ['por_pagina' => 100]);
    }

    /** @param list<array<string, mixed>> $series */
    public function crearSeries(array $series): SunatApiResponse
    {
        return $this->client->post('/series', ['series' => $series]);
    }

    public function activarSerie(int $id, bool $activa): SunatApiResponse
    {
        return $this->client->put("/series/{$id}", ['is_active' => $activa]);
    }

    /** Carpeta 01: DELETE /series/{id}. */
    public function eliminarSerie(int $id): SunatApiResponse
    {
        return $this->client->delete("/series/{$id}");
    }

    /**
     * Listados: `datos` como lista directa o paginador Laravel (`datos.data`).
     *
     * @return list<array<string, mixed>>
     */
    public static function filas(SunatApiResponse $r): array
    {
        $datos = $r->datos ?? [];
        $filas = array_is_list($datos) ? $datos : ($datos['data'] ?? []);

        return is_array($filas) ? array_values(array_filter($filas, 'is_array')) : [];
    }
}
