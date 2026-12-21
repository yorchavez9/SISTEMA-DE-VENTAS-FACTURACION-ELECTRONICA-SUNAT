<?php

namespace Tests\Feature\Reportes;

use App\Core\Tenancy\EmpresaContext;
use App\Models\EmpresaIntegracion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ReportesSunatTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://api.facturacion.test/api/v1';

    public function test_proxy_de_reportes_de_la_api_con_filtros_y_permisos(): void
    {
        config(['services.sunat_api.allowed_hosts' => [], 'services.sunat_api.allow_private_hosts' => true]);
        ['empresa' => $empresa, 'owner' => $owner] = $this->crearEscenario();
        $h = $this->headersEmpresa($empresa);
        $q = 'desde=2026-12-01&hasta=2026-12-31';

        // Sin la API conectada no se consulta nada.
        $this->actingAs($owner)->getJson("/api/reportes/sunat/notas?{$q}", $h)->assertConflict();

        app(EmpresaContext::class)->run($empresa, fn () => EmpresaIntegracion::query()->firstOrFail()
            ->update(['api_base_url' => self::URL, 'api_key' => 'K', 'api_secret' => 'S', 'estado' => 'verificada']));
        $pedidos = [];
        Http::fake(function (Request $r) use (&$pedidos) {
            $pedidos[] = urldecode($r->url());

            return str_contains($r->url(), 'formato=excel')
                ? Http::response('PK-xlsx', 200, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                : Http::response(['estado' => 'exito', 'mensaje' => 'ok', 'datos' => ['titulo' => 'REGISTRO DE VENTAS', 'total_documentos' => 14]]);
        });

        $this->actingAs($owner)->getJson("/api/reportes/sunat/registro-ventas?{$q}&tipos[]=01&tipos[]=03&estado_sunat=aceptado", $h)
            ->assertOk()->assertJsonPath('data.total_documentos', 14);
        $this->assertStringContainsString('/reportes/registro-ventas?fecha_desde=2026-12-01&fecha_hasta=2026-12-31&tipos[0]=01&tipos[1]=03&estado_sunat=aceptado', $pedidos[0]);

        // Los filtros del registro no se mandan a otros reportes; por-cliente exige el documento.
        $this->actingAs($owner)->getJson("/api/reportes/sunat/ventas-consolidado?{$q}&estado_sunat=aceptado", $h)->assertOk();
        $this->assertStringEndsWith('/reportes/ventas-consolidado?fecha_desde=2026-12-01&fecha_hasta=2026-12-31', $pedidos[1]);
        $this->actingAs($owner)->getJson("/api/reportes/sunat/por-cliente?{$q}", $h)->assertJsonValidationErrors('client_num_doc');
        $this->actingAs($owner)->getJson("/api/reportes/sunat/por-cliente?{$q}&client_num_doc=20100070970", $h)->assertOk();
        $this->actingAs($owner)->getJson("/api/reportes/sunat/otro?{$q}", $h)->assertNotFound();
        $this->actingAs($owner)->getJson("/api/reportes/sunat/notas?{$q}&tipos[]=09", $h)->assertJsonValidationErrors('tipos.0');

        $excel = $this->actingAs($owner)->get("/api/reportes/sunat/registro-ventas/excel?{$q}", $h)->assertOk();
        $this->assertSame('PK-xlsx', $excel->getContent());

        $this->actingAs($this->crearUsuarioConRol($empresa, 'Vendedor'))->getJson("/api/reportes/sunat/notas?{$q}", $h)->assertForbidden();
    }

    public function test_exportar_zip_de_xml(): void
    {
        config(['services.sunat_api.allowed_hosts' => [], 'services.sunat_api.allow_private_hosts' => true]);
        ['empresa' => $empresa, 'owner' => $owner] = $this->crearEscenario();
        app(EmpresaContext::class)->run($empresa, fn () => EmpresaIntegracion::query()->firstOrFail()
            ->update(['api_base_url' => self::URL, 'api_key' => 'K', 'api_secret' => 'S', 'estado' => 'verificada']));
        Http::fake(function (Request $r) {
            return match (true) {
                str_contains($r->url(), 'documentos=boletas') => Http::response('PK-zip', 200, ['Content-Type' => 'application/zip']),
                str_contains($r->url(), 'documentos=notas-credito') => Http::response(['estado' => 'error', 'mensaje' => 'No se encontraron archivos'], 404),
                default => throw new ConnectionException('cURL error 18: end of response with 24115 bytes missing'),
            };
        });
        $url = fn (string $doc) => "/api/reportes/sunat/exportar-zip?desde=2026-12-01&hasta=2026-12-31&documentos={$doc}";
        $h = $this->headersEmpresa($empresa);

        $r = $this->actingAs($owner)->get($url('boletas'), $h)->assertOk()->assertHeader('Content-Type', 'application/zip');
        $this->assertSame('PK-zip', $r->getContent());
        $this->actingAs($owner)->getJson($url('notas-credito'), $h)->assertUnprocessable()->assertJsonPath('message', 'La API no tiene archivos de ese tipo en el rango elegido.');
        $this->actingAs($owner)->getJson($url('facturas'), $h)->assertStatus(503);
        $this->actingAs($owner)->getJson($url('todos'), $h)->assertJsonValidationErrors('documentos');
    }
}
