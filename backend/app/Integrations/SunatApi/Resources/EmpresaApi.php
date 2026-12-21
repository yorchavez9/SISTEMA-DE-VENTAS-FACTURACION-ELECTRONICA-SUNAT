<?php

namespace App\Integrations\SunatApi\Resources;

use App\Integrations\SunatApi\SunatApiClient;
use App\Integrations\SunatApi\SunatApiResponse;

/**
 * Endpoints de tenant de la colección (carpetas 01, 02, 03 y 14).
 */
final class EmpresaApi
{
    public function __construct(private readonly SunatApiClient $client) {}

    /** GET /empresa — régimen, plan, contadores, certificado. */
    public function perfil(): SunatApiResponse
    {
        return $this->client->get('/empresa');
    }

    /**
     * PUT /empresa — datos comerciales, régimen, entorno y client_id/client_secret.
     * La colección NO documenta el cambio de usuario/clave SOL por esta vía.
     *
     * @param  array<string, mixed>  $datos
     */
    public function actualizar(array $datos): SunatApiResponse
    {
        return $this->client->put('/empresa', $datos);
    }

    /**
     * POST /registro (público).
     *
     * @param  array<string, scalar|null>  $campos
     * @param  array{contenido: string, nombre: string}  $certificado
     */
    public function registrar(array $campos, array $certificado): SunatApiResponse
    {
        return $this->client->postMultipart('/registro', $campos, ['certificado' => $certificado]);
    }

    /** @param array{contenido: string, nombre: string} $certificado */
    public function certificado(array $certificado, string $contrasena): SunatApiResponse
    {
        return $this->client->postMultipart('/empresa/certificado', ['contrasena_certificado' => $contrasena], ['certificado' => $certificado]);
    }

    /** @param array{contenido: string, nombre: string} $logo */
    public function logo(array $logo): SunatApiResponse
    {
        return $this->client->postMultipart('/empresa/logo', [], ['logo' => $logo]);
    }

    public function regenerarCredenciales(): SunatApiResponse
    {
        return $this->client->post('/empresa/credenciales/regenerar');
    }

    /** POST /credenciales/recuperar (público): envía un token al correo registrado en la API. */
    public function solicitarRecuperacion(string $ruc): SunatApiResponse
    {
        return $this->client->post('/credenciales/recuperar', ['ruc' => $ruc]);
    }

    /** POST /credenciales/recuperar/verificar (público): devuelve credenciales nuevas. */
    public function verificarRecuperacion(string $token): SunatApiResponse
    {
        return $this->client->post('/credenciales/recuperar/verificar', ['token' => $token]);
    }

    /**
     * GET /sunat/estado. Los datos llegan en "sunat", no en "datos" (comprobado en beta).
     *
     * @return array{disponible?: bool, circuit?: string, fallas?: int, entorno?: string}|null null si no se pudo consultar
     */
    public function estadoSunat(): ?array
    {
        $r = $this->client->get('/sunat/estado');
        $sunat = $r->ok() ? (json_decode($r->cuerpo, true)['sunat'] ?? null) : null;

        return is_array($sunat) ? $sunat : null;
    }

    /** GET /suscripcion — plan contratado con la API y su uso (carpeta 03). */
    public function suscripcion(): SunatApiResponse
    {
        return $this->client->get('/suscripcion');
    }

    /** GET /suscripcion/pagos — historial de pagos a la API. */
    public function pagosSuscripcion(): SunatApiResponse
    {
        return $this->client->get('/suscripcion/pagos');
    }

    /** GET /suscripcion/uso — documentos emitidos vs límite del plan. */
    public function uso(): SunatApiResponse
    {
        return $this->client->get('/suscripcion/uso');
    }
}
