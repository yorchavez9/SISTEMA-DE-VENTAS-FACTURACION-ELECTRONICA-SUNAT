<?php

namespace Tests\Feature\Organizacion;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Almacen;
use App\Models\Empresa;
use App\Models\EmpresaIntegracion;
use App\Models\Serie;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OrganizacionTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://api.facturacion.test/api/v1';

    private Empresa $empresa;

    private User $owner;

    private Sucursal $principal;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.sunat_api.allowed_hosts' => [], 'services.sunat_api.allow_private_hosts' => true]);
        ['empresa' => $this->empresa, 'owner' => $this->owner] = $this->crearEscenario();
        $this->principal = $this->en(fn () => Sucursal::query()->sole());
        Http::preventStrayRequests();
    }

    private function en(callable $f): mixed
    {
        return app(EmpresaContext::class)->run($this->empresa, $f);
    }

    private function llamar(string $metodo, string $ruta, array $datos = [])
    {
        return $this->actingAs($this->owner)->json($metodo, '/api/'.$ruta, $datos, $this->headersEmpresa($this->empresa));
    }

    private function conectarApi(): void
    {
        $this->en(fn () => EmpresaIntegracion::query()->firstOrFail()->update([
            'api_base_url' => self::URL, 'api_key' => 'K', 'api_secret' => 'S', 'estado' => 'verificada',
        ]));
    }

    private function sucursal(array $extra = []): array
    {
        return ['nombre' => 'Norte', 'cod_local' => '0001', 'direccion' => 'AV 1', 'ubigeo' => '150101', 'activo' => true, ...$extra];
    }

    private function serie(string $tipo, string $serie): array
    {
        return ['sucursal_id' => $this->principal->id, 'tipo_comprobante' => $tipo, 'serie' => $serie, 'correlativo_actual' => 0];
    }

    public function test_empresa_nueva_tiene_sucursal_principal_almacen_y_caja(): void
    {
        $this->assertSame('0000', $this->principal->cod_local);
        $this->assertTrue($this->principal->es_principal);
        $this->llamar('GET', 'sucursales')->assertOk()->assertJsonPath('data.0.almacenes_count', 1)->assertJsonPath('data.0.cajas_count', 1);
    }

    public function test_crud_sucursal_con_reglas(): void
    {
        $id = $this->llamar('POST', 'sucursales', $this->sucursal())->assertCreated()->assertJsonPath('data.es_principal', false)->json('data.id');
        $this->llamar('POST', 'sucursales', $this->sucursal())->assertJsonValidationErrors('cod_local');
        $this->llamar('PUT', "sucursales/{$this->principal->id}", $this->sucursal(['cod_local' => '0009']))->assertJsonValidationErrors('cod_local');
        $this->llamar('DELETE', "sucursales/{$this->principal->id}")->assertUnprocessable();
        $this->llamar('DELETE', "sucursales/{$id}")->assertOk();
    }

    public function test_no_accede_a_datos_de_otra_empresa(): void
    {
        ['empresa' => $otra] = $this->crearEscenario('20100000002');
        $ajena = app(EmpresaContext::class)->run($otra, fn () => Sucursal::query()->sole());

        $this->llamar('PUT', "sucursales/{$ajena->id}", $this->sucursal())->assertNotFound();
        $this->llamar('POST', 'cajas', ['sucursal_id' => $ajena->id, 'nombre' => 'X', 'activo' => true])->assertJsonValidationErrors('sucursal_id');
        $this->llamar('POST', 'series', [...$this->serie('01', 'F001'), 'sucursal_id' => $ajena->id])->assertJsonValidationErrors('sucursal_id');
    }

    public function test_un_solo_almacen_principal_por_sucursal(): void
    {
        $this->llamar('POST', 'almacenes', [
            'sucursal_id' => $this->principal->id, 'nombre' => 'Tienda', 'es_principal' => true, 'activo' => true,
        ])->assertCreated();

        $this->assertSame(['Tienda'], $this->en(fn () => Almacen::where('es_principal', true)->pluck('nombre')->all()));
    }

    public function test_valida_prefijo_y_duplicado_de_serie(): void
    {
        $this->llamar('POST', 'series', $this->serie('01', 'B001'))->assertJsonValidationErrors('serie');
        $this->llamar('POST', 'series', $this->serie('07', 'bc01'))->assertCreated()->assertJsonPath('data.serie', 'BC01');
        $this->llamar('POST', 'series', $this->serie('07', 'BC01'))->assertJsonValidationErrors('serie');
        $this->llamar('POST', 'series', $this->serie('08', 'BC01'))->assertCreated();
    }

    public function test_series_por_defecto_usan_siguiente_numero_y_respetan_rus(): void
    {
        $this->llamar('POST', 'series/por-defecto', ['sucursal_id' => $this->principal->id])->assertCreated()->assertJsonCount(7, 'data');
        $this->llamar('POST', 'series/por-defecto', ['sucursal_id' => $this->principal->id])->assertCreated()->assertJsonPath('data.0.serie', 'F002');

        $this->empresa->update(['tax_regime' => 'rus', 'nrus_categoria' => '1']);
        $this->llamar('POST', 'series/por-defecto', ['sucursal_id' => $this->principal->id])->assertCreated()->assertJsonCount(2, 'data');
        $this->llamar('POST', 'series', $this->serie('01', 'F009'))->assertJsonValidationErrors('tipo_comprobante');
    }

    public function test_sincroniza_sin_duplicar_lo_que_ya_existe_en_la_api(): void
    {
        $this->llamar('POST', 'series', $this->serie('01', 'F001'))->assertCreated();
        $this->llamar('POST', 'series', $this->serie('03', 'B001'))->assertCreated();
        $this->conectarApi();

        Http::fake(function (Request $r) {
            static $creadas = false;
            if ($r->method() === 'POST' && str_ends_with($r->url(), '/series')) {
                $creadas = true;

                return Http::response(['estado' => 'exito', 'datos' => []], 201);
            }
            $datos = str_contains($r->url(), '/sucursales')
                ? [['id' => 7, 'cod_local' => '0000']]
                : ['data' => [['id' => 11, 'tipo' => 'factura', 'serie' => 'F001'], ...($creadas ? [['id' => 12, 'tipo' => '03', 'serie' => 'B001']] : [])]];

            return Http::response(['estado' => 'exito', 'datos' => $datos]);
        });

        $this->llamar('POST', 'series/sincronizar')->assertOk()->assertJsonPath('data.errores', 0);

        $this->assertSame(7, $this->en(fn () => (int) $this->principal->refresh()->api_sucursal_id));
        $this->assertEquals(['B001' => 12, 'F001' => 11], $this->en(fn () => Serie::orderBy('serie')->pluck('api_serie_id', 'serie')->all()));
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->data() === ['series' => [
            ['tipo' => 'boleta', 'serie' => 'B001', 'sucursal_id' => 7, 'correlativo_inicial' => 0],
        ]]);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/sucursales'));
    }

    public function test_la_numeracion_continua_desde_la_api_y_nunca_retrocede(): void
    {
        foreach (['F001', 'F002'] as $s) {
            $this->llamar('POST', 'series', $this->serie('01', $s))->assertCreated();
        }
        $this->en(fn () => Serie::where('serie', 'F002')->update(['correlativo_actual' => 9]));
        $this->conectarApi();
        Http::fake([
            self::URL.'/sucursales*' => Http::response(['estado' => 'exito', 'datos' => [['id' => 7, 'cod_local' => '0000']]]),
            self::URL.'/series*' => Http::sequence()
                ->push($primera = ['estado' => 'exito', 'datos' => [['id' => 11, 'tipo' => '01', 'serie' => 'F001', 'correlativo' => 5], ['id' => 12, 'tipo' => '01', 'serie' => 'F002', 'correlativo' => 3]]])
                ->push($primera)
                ->push($segunda = ['estado' => 'exito', 'datos' => [['id' => 11, 'tipo' => '01', 'serie' => 'F001', 'correlativo' => 8]]])
                ->push($segunda),
        ]);
        $numeros = fn () => $this->en(fn () => Serie::orderBy('serie')->pluck('correlativo_actual')->map(fn ($n) => (int) $n)->all());

        $this->llamar('POST', 'series/sincronizar')->assertOk();
        $this->assertSame([5, 9], $numeros());
        $this->llamar('POST', 'series/sincronizar')->assertOk(); // ya vinculadas: solo se actualiza la numeración
        $this->assertSame([8, 9], $numeros());
    }

    public function test_fallo_de_api_conserva_lo_local_y_guarda_el_error(): void
    {
        $this->conectarApi();
        Http::fake([
            self::URL.'/sucursales?*' => Http::response(['estado' => 'exito', 'datos' => []]),
            self::URL.'/sucursales' => Http::response(['estado' => 'error', 'mensaje' => 'Límite de sucursales del plan'], 402),
        ]);

        $this->llamar('POST', 'sucursales', $this->sucursal())->assertCreated()
            ->assertJsonPath('data.api_error', 'Límite de sucursales del plan')->assertJsonPath('data.api_sucursal_id', null);
    }

    public function test_serie_usada_en_la_api_se_desactiva_y_sin_uso_se_elimina(): void
    {
        $this->conectarApi();
        $id = $this->en(fn () => Serie::create([...$this->serie('01', 'F001'), 'api_serie_id' => 5])->id);
        $usada = 3;
        Http::fake(function (Request $r) use (&$usada) {
            if (str_ends_with(parse_url($r->url(), PHP_URL_PATH), '/series')) {
                return Http::response(['estado' => 'exito', 'datos' => [['id' => 5, 'tipo' => 'factura', 'serie' => 'F001', 'correlativo' => $usada]]]);
            }
            static $intentos = 0;

            return $r->method() === 'PUT' && $intentos++ === 0 ? Http::response('', 500) : Http::response(['estado' => 'exito', 'datos' => []]);
        });

        // Con comprobantes en la API (emitidos con otra herramienta) no se elimina.
        $this->llamar('DELETE', "series/{$id}")->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'ya tiene comprobantes'));
        $this->llamar('PATCH', "series/{$id}/estado", ['activo' => false])->assertStatus(503);
        $this->assertTrue($this->en(fn () => Serie::find($id)->activo));
        $this->llamar('PATCH', "series/{$id}/estado", ['activo' => false])->assertOk()->assertJsonPath('data.activo', false);

        // Sin uso en ningún lado: se elimina también en la API.
        $usada = 0;
        $this->llamar('DELETE', "series/{$id}")->assertOk();
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/series/5'));
        $this->assertNull($this->en(fn () => Serie::find($id)));
    }

    public function test_sincronizar_importa_lo_que_solo_existe_en_la_api(): void
    {
        $this->conectarApi();
        $this->llamar('POST', 'series', $this->serie('01', 'F001'))->assertCreated();
        Http::fake(function (Request $r) {
            if ($r->method() !== 'GET') {
                return Http::response(['estado' => 'error', 'mensaje' => 'No debería crear nada'], 500);
            }

            return Http::response(['estado' => 'exito', 'datos' => str_contains($r->url(), '/sucursales')
                ? [['id' => 7, 'cod_local' => '0000', 'nombre' => 'Principal', 'es_principal' => true],
                    ['id' => 8, 'cod_local' => '0003', 'nombre' => 'Sucursal Sur', 'direccion' => 'AV SUR 1', 'ubigeo' => '150101', 'es_principal' => true, 'activo' => true]]
                : [['id' => 11, 'tipo' => 'factura', 'serie' => 'F001', 'correlativo' => 4, 'sucursal' => ['id' => 7]],
                    ['id' => 12, 'tipo' => 'nota_credito', 'serie' => 'FC01', 'correlativo' => 2, 'sucursal' => ['id' => 7], 'activo' => true],
                    ['id' => 13, 'tipo' => 'boleta', 'serie' => 'B002', 'correlativo' => 0, 'sucursal' => ['id' => 8], 'activo' => false],
                    ['id' => 14, 'tipo' => 'boleta', 'serie' => 'X999', 'correlativo' => 0, 'sucursal' => ['id' => 8]]]]);
        });

        $this->llamar('POST', 'series/sincronizar')->assertOk()->assertJsonPath('data.importadas', ['sucursales' => 1, 'series' => 2])
            ->assertJsonPath('message', fn ($m) => str_contains($m, '1 sucursal(es) y 2 serie(s)'));

        $sur = $this->en(fn () => Sucursal::query()->where('cod_local', '0003')->sole());
        $this->assertSame([8, false, 'Sucursal Sur'], [$sur->api_sucursal_id, $sur->es_principal, $sur->nombre]); // ya hay principal
        $this->assertEquals([
            'B002' => ['03', 0, false, $sur->id], 'F001' => ['01', 4, true, $this->principal->id], 'FC01' => ['07', 2, true, $this->principal->id],
        ], $this->en(fn () => Serie::orderBy('serie')->get()->mapWithKeys(fn (Serie $s) => [$s->serie => [$s->tipo_comprobante->value, $s->correlativo_actual, $s->activo, $s->sucursal_id]])->all()));

        // Repetir no duplica.
        $this->llamar('POST', 'series/sincronizar')->assertOk()->assertJsonPath('data.importadas', ['sucursales' => 0, 'series' => 0]);
    }

    public function test_sincronizar_revincula_la_sucursal_que_ya_no_existe_en_la_api(): void
    {
        $this->conectarApi();
        $this->en(fn () => $this->principal->update(['api_sucursal_id' => 99]));
        Http::fake(fn (Request $r) => $r->method() !== 'GET'
            ? Http::response(['estado' => 'error', 'mensaje' => 'No debería crear nada'], 500)
            : Http::response(['estado' => 'exito', 'datos' => str_contains($r->url(), '/sucursales')
                ? [['id' => 7, 'cod_local' => '0000', 'nombre' => 'Principal', 'es_principal' => true]]
                : [['id' => 12, 'tipo' => 'nota_credito', 'serie' => 'FC01', 'correlativo' => 0, 'sucursal' => ['id' => 7]]]]));

        $this->llamar('POST', 'series/sincronizar')->assertOk()->assertJsonPath('data.importadas', ['sucursales' => 0, 'series' => 1]);
        $this->assertSame(7, $this->principal->refresh()->api_sucursal_id);
    }
}
