<?php

namespace App\Integrations\SunatApi;

use App\Core\Tenancy\EmpresaContext;
use App\Integrations\SunatApi\Exceptions\IntegracionNoConfiguradaException;
use App\Models\Empresa;
use App\Models\EmpresaIntegracion;

/**
 * Crea el cliente con las credenciales de la empresa. Nunca existe una credencial global.
 */
final class SunatApiFactory
{
    public function __construct(
        private readonly UrlGuard $urlGuard,
        private readonly EmpresaContext $context,
    ) {}

    /**
     * Cliente de la empresa activa con integración verificada (uso normal: emisión, consultas).
     */
    public function actual(): SunatApiClient
    {
        return $this->paraEmpresa($this->context->require());
    }

    public function paraEmpresa(Empresa $empresa, bool $exigirVerificada = true): SunatApiClient
    {
        /** @var EmpresaIntegracion|null $integracion */
        $integracion = $this->context->run($empresa, fn () => EmpresaIntegracion::query()->first());

        $valida = $integracion && ($exigirVerificada ? $integracion->estaVerificada() : $integracion->tieneCredenciales());
        if (! $valida) {
            throw new IntegracionNoConfiguradaException;
        }

        return $this->conCredenciales($empresa, $integracion->api_base_url, $integracion->api_key, $integracion->api_secret);
    }

    /**
     * Cliente con credenciales aún no guardadas (asistente: "probar conexión").
     */
    public function conCredenciales(Empresa $empresa, string $baseUrl, string $apiKey, string $apiSecret): SunatApiClient
    {
        $destino = $this->urlGuard->destino($baseUrl);

        return new SunatApiClient($empresa->id, $destino['url'], $apiKey, $apiSecret, $destino['resolve']);
    }

    /** Cliente sin credenciales para los endpoints públicos de la API. */
    public function publico(Empresa $empresa, string $baseUrl): SunatApiClient
    {
        return $this->conCredenciales($empresa, $baseUrl, '', '');
    }
}
