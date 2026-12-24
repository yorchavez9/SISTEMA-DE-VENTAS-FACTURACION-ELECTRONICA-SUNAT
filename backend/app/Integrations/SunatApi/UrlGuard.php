<?php

namespace App\Integrations\SunatApi;

use App\Integrations\SunatApi\Exceptions\UrlNoPermitidaException;

/**
 * Valida la URL de API ingresada por el cliente (anti-SSRF, plan §2.3):
 * solo https, host en lista blanca (si existe) y todas sus IP públicas (IPv4 e IPv6). destino() además devuelve
 * la IP validada para fijarla en la conexión: así un DNS que cambia entre validar y conectar (rebinding) no
 * puede desviar la petición a la red interna.
 */
final class UrlGuard
{
    /** @var \Closure(string): list<string> */
    private \Closure $resolver;

    public function __construct(?\Closure $resolver = null)
    {
        $this->resolver = $resolver ?? static function (string $host): array {
            $registros = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
            $ips = array_values(array_filter(array_map(fn (array $r) => $r['ip'] ?? $r['ipv6'] ?? null, $registros)));

            return $ips !== [] ? $ips : (gethostbynamel($host) ?: []);
        };
    }

    public function validar(string $url): string
    {
        return $this->destino($url)['url'];
    }

    /**
     * URL validada y, si el host es un nombre, la resolución a fijar en cURL (CURLOPT_RESOLVE).
     *
     * @return array{url: string, resolve: list<string>}
     */
    public function destino(string $url): array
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
            return ['url' => $url, 'resolve' => []];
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

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return ['url' => $url, 'resolve' => []];
        }
        $puerto = $partes['port'] ?? ($esquema === 'https' ? 443 : 80);
        $ip = str_contains($ips[0], ':') ? "[{$ips[0]}]" : $ips[0];

        return ['url' => $url, 'resolve' => ["{$host}:{$puerto}:{$ip}"]];
    }
}
