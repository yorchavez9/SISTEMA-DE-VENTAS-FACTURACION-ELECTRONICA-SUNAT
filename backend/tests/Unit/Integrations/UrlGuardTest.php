<?php

namespace Tests\Unit\Integrations;

use App\Integrations\SunatApi\Exceptions\UrlNoPermitidaException;
use App\Integrations\SunatApi\UrlGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UrlGuardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.sunat_api.allowed_hosts' => [], 'services.sunat_api.allow_private_hosts' => false]);
    }

    private function guard(array $ips): UrlGuard
    {
        return new UrlGuard(fn () => $ips);
    }

    public function test_acepta_https_publico_y_normaliza(): void
    {
        $this->assertSame(
            'https://sunat.kodevo.es/api/v1',
            $this->guard(['93.184.216.34'])->validar(' https://sunat.kodevo.es/api/v1/ '),
        );
    }

    public function test_fija_la_ip_validada_para_que_el_dns_no_cambie_al_conectar(): void
    {
        $this->assertSame(
            ['url' => 'https://sunat.kodevo.es/api/v1', 'resolve' => ['sunat.kodevo.es:443:93.184.216.34']],
            $this->guard(['93.184.216.34'])->destino('https://sunat.kodevo.es/api/v1'),
        );
        $this->assertSame(['api.ejemplo.pe:8443:[2606:4700::1]'], $this->guard(['2606:4700::1'])->destino('https://api.ejemplo.pe:8443')['resolve']);
    }

    public static function urlsInvalidas(): array
    {
        return [
            'http' => ['http://api.ejemplo.pe', ['93.184.216.34']],
            'ip privada' => ['https://interno.ejemplo.pe', ['10.0.0.5']],
            'loopback' => ['https://localhost', ['127.0.0.1']],
            'metadata cloud' => ['https://169.254.169.254', []],
            'credenciales en url' => ['https://u:p@api.ejemplo.pe', ['93.184.216.34']],
            'sin resolver' => ['https://no-existe.ejemplo.pe', []],
            'basura' => ['no es url', []],
            'ipv6 interna detrás de A pública' => ['https://mixto.ejemplo.pe', ['93.184.216.34', 'fd00::1']],
            'ipv6 loopback' => ['https://seis.ejemplo.pe', ['::1']],
        ];
    }

    #[DataProvider('urlsInvalidas')]
    public function test_rechaza_urls_peligrosas(string $url, array $ips): void
    {
        $this->expectException(UrlNoPermitidaException::class);
        $this->guard($ips)->validar($url);
    }

    public function test_respeta_lista_blanca(): void
    {
        config(['services.sunat_api.allowed_hosts' => ['sunat.kodevo.es']]);

        $this->expectException(UrlNoPermitidaException::class);
        $this->guard(['93.184.216.34'])->validar('https://otra-api.pe/api/v1');
    }
}
