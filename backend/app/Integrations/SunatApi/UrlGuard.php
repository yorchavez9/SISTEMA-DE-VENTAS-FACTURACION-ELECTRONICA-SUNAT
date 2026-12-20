<?php

namespace App\Integrations\SunatApi;

use App\Integrations\SunatApi\Exceptions\UrlNoPermitidaException;

/**
 * Valida la URL de API ingresada por el cliente (anti-SSRF, plan §2.3):
 * solo https, host en lista blanca (si existe) y todas sus IP públicas.
 */
final class UrlGuard
{
    /** @var \Closure(string): list<string> */
    private \Closure $resolver;

    public function __construct(?\Closure $resolver = null)
    {
        $this->resolver = $resolver ?? static fn (string $host): array => gethostbynamel($host) ?: [];
    }

    public function validar(string $url): string
    {
        $url = rtrim(trim($url), '/');
        $partes = parse_url($url);
        $esquema = strtolower($partes['scheme'] ?? '');
        $host = strtolower($partes['host'] ?? '');
        $permitirPrivados = (bool) config('services.sunat_api.allow_private_hosts');

        if ($host === '' || isset($partes['user']) || isset($partes['pass'])) {
            throw new UrlNoPermitidaException('La URL de la API no es válida.');
        }

        if ($esquema !== 'https' && ! ($permitirPrivados && $esquema === 'http')) {
            throw new UrlNoPermitidaException('La URL de la API debe usar https.');
        }

        $permitidos = config('services.sunat_api.allowed_hosts', []);
        if ($permitidos !== [] && ! in_array($host, $permitidos, true)) {
            throw new UrlNoPermitidaException('El host de la API no está autorizado en la plataforma.');
        }

        if ($permitirPrivados) {
            return $url;
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : ($this->resolver)($host);

        if ($ips === []) {
            throw new UrlNoPermitidaException('No se pudo resolver el host de la API.');
        }

        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new UrlNoPermitidaException('La URL de la API apunta a una red no permitida.');
            }
        }

        return $url;
    }
}
