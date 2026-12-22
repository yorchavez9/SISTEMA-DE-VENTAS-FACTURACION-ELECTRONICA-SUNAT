<?php

namespace App\Integrations\SunatApi\Resources;

use App\Integrations\SunatApi\SunatApiClient;
use App\Integrations\SunatApi\SunatApiResponse;

/** Catálogos (carpeta 23 de la colección). */
final class CatalogoApi
{
    public function __construct(private readonly SunatApiClient $client) {}

    /** Por texto o por inicio de código; mínimo 2 caracteres. Devuelve los primeros 20. */
    public function buscarProductos(string $q): SunatApiResponse
    {
        return $this->client->get('/catalogos/producto-sunat', ['q' => $q]);
    }

    /** Detalle con jerarquía (segmento, familia, clase); 404 si el código no existe. */
    public function producto(string $codigo): SunatApiResponse
    {
        return $this->client->get("/catalogos/producto-sunat/{$codigo}");
    }

    /** Los 25 departamentos: datos[{id, nombre}]. */
    public function regiones(): SunatApiResponse
    {
        return $this->client->get('/catalogos/ubigeo/regiones');
    }

    /** datos[{id (4 dígitos), nombre, region_id}]. */
    public function provincias(string $regionId): SunatApiResponse
    {
        return $this->client->get('/catalogos/ubigeo/provincias', ['region_id' => $regionId]);
    }

    /** datos[{id (ubigeo de 6 dígitos), nombre, provincia_id}]. */
    public function distritos(string $provinciaId): SunatApiResponse
    {
        return $this->client->get('/catalogos/ubigeo/distritos', ['provincia_id' => $provinciaId]);
    }
}
