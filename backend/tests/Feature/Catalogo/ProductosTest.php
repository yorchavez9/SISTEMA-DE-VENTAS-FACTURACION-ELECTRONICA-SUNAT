<?php

namespace Tests\Feature\Catalogo;

use App\Models\Empresa;
use App\Models\Producto;
use App\Models\TasaTributaria;
use App\Models\User;
use Database\Seeders\PlataformaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductosTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        ['empresa' => $this->empresa, 'owner' => $this->owner] = $this->crearEscenario();
        $this->seed(PlataformaSeeder::class);
    }

    private function llamar(string $metodo, string $ruta, array $datos = [], ?User $user = null)
    {
        return $this->actingAs($user ?? $this->owner)->json($metodo, '/api/'.$ruta, $datos, $this->headersEmpresa($this->empresa));
    }

    private function datos(array $extra = []): array
    {
        return [
            'tipo' => 'bien', 'nombre' => 'Teclado', 'unidad' => 'NIU', 'tip_afe_igv' => '10', 'afecto_icbper' => false,
            'sujeto_percepcion' => false, 'precio_venta' => '118.00', 'activo' => true, 'precios' => [], ...$extra,
        ];
    }

    private function crear(string $recurso, string $nombre): int
    {
        return $this->llamar('POST', $recurso, ['nombre' => $nombre])->assertCreated()->json('data.id');
    }

    public function test_crea_producto_con_sku_automatico_y_unicidad(): void
    {
        $this->llamar('POST', 'productos', $this->datos(['sku' => 'P00002']))->assertCreated();
        $this->llamar('POST', 'productos', $this->datos())->assertCreated()->assertJsonPath('data.sku', 'P00003');
        $this->llamar('POST', 'productos', $this->datos(['sku' => 'P00002']))->assertJsonValidationErrors('sku');
        $id = $this->llamar('POST', 'productos', $this->datos(['codigo_barras' => '775']))->assertCreated()->json('data.id');
        $this->llamar('POST', 'productos', $this->datos(['codigo_barras' => '775']))->assertJsonValidationErrors('codigo_barras');

        // Editar sin SKU conserva el que tenía.
        $sku = Producto::withoutGlobalScopes()->find($id)->sku;
        $this->llamar('PUT', "productos/{$id}", $this->datos(['nombre' => 'Otro']))->assertOk()->assertJsonPath('data.sku', $sku);
        $this->llamar('GET', 'productos?search=Otro')->assertJsonCount(1, 'data');
        $this->llamar('DELETE', "productos/{$id}")->assertOk();
    }

    public function test_validacion_tributaria(): void
    {
        $this->llamar('POST', 'productos', $this->datos(['unidad' => 'XXX']))->assertJsonValidationErrors('unidad');
        $this->llamar('POST', 'productos', $this->datos(['tip_afe_igv' => '11']))->assertJsonValidationErrors('tip_afe_igv');
        $this->llamar('POST', 'productos', $this->datos(['tip_sis_isc' => '01']))->assertJsonValidationErrors('porcentaje_isc');
        $this->llamar('POST', 'productos', $this->datos(['cod_producto_sunat' => '123']))->assertJsonValidationErrors('cod_producto_sunat');
        $this->llamar('POST', 'productos', $this->datos(['precio_venta' => '-1']))->assertJsonValidationErrors('precio_venta');

        // ISC sin sistema se descarta; un servicio no tiene stock mínimo.
        $this->llamar('POST', 'productos', $this->datos(['tipo' => 'servicio', 'unidad' => 'ZZ', 'porcentaje_isc' => 10, 'stock_minimo' => 5]))
            ->assertCreated()->assertJsonPath('data.porcentaje_isc', null)->assertJsonPath('data.stock_minimo', '0.000000');
    }

    public function test_detraccion_solo_activa_salvo_la_ya_asignada(): void
    {
        $tasa = TasaTributaria::where(['tipo' => 'detraccion', 'codigo' => '037'])->sole();
        $percepcion = TasaTributaria::where('tipo', 'percepcion')->first();
        $id = $this->llamar('POST', 'productos', $this->datos(['detraccion_tasa_id' => $tasa->id]))->assertCreated()->json('data.id');
        $this->llamar('POST', 'productos', $this->datos(['detraccion_tasa_id' => $percepcion->id]))->assertJsonValidationErrors('detraccion_tasa_id');

        $tasa->update(['activo' => false]);
        $this->llamar('POST', 'productos', $this->datos(['detraccion_tasa_id' => $tasa->id]))->assertJsonValidationErrors('detraccion_tasa_id');
        $this->llamar('PUT', "productos/{$id}", $this->datos(['detraccion_tasa_id' => $tasa->id]))->assertOk();
    }

    public function test_precios_por_lista_y_cantidad(): void
    {
        $lista = $this->crear('listas-precio', 'Mayorista');
        $precio = fn (string $min, string $p) => ['lista_precio_id' => $lista, 'cantidad_minima' => $min, 'precio' => $p];

        $this->llamar('POST', 'productos', $this->datos(['precios' => [$precio('1', '100'), $precio('1.0', '90')]]))
            ->assertJsonValidationErrors('precios.1.cantidad_minima');
        $id = $this->llamar('POST', 'productos', $this->datos(['precios' => [$precio('12', '90'), $precio('1', '100')]]))
            ->assertCreated()->assertJsonCount(2, 'data.precios')->assertJsonPath('data.precios.0.precio', '100.000000')->json('data.id');

        $this->llamar('GET', 'listas-precio')->assertJsonPath('data.0.productos_count', 1); // un producto, dos precios

        $this->llamar('PUT', "productos/{$id}", $this->datos(['precios' => [$precio('1', '95.5')]]))
            ->assertOk()->assertJsonCount(1, 'data.precios')->assertJsonPath('data.precios.0.precio', '95.500000');
        $this->assertSame(1, DB::table('activity_log')->where('description', 'Precios por lista actualizados')->count());
        $this->llamar('DELETE', "listas-precio/{$lista}")->assertUnprocessable();
    }

    public function test_clasificaciones(): void
    {
        foreach (['categorias' => 'categoria_id', 'marcas' => 'marca_id'] as $recurso => $campo) {
            $id = $this->crear($recurso, 'Uno');
            $this->llamar('POST', $recurso, ['nombre' => 'Uno'])->assertJsonValidationErrors('nombre');
            $this->llamar('PUT', "{$recurso}/{$id}", ['nombre' => 'Uno'])->assertOk();
            $producto = $this->llamar('POST', 'productos', $this->datos([$campo => $id]))->assertCreated()->json('data.id');
            $this->llamar('GET', $recurso)->assertOk()->assertJsonPath('data.0.productos_count', 1);
            $this->llamar('DELETE', "{$recurso}/{$id}")->assertUnprocessable();
            $this->llamar('DELETE', "productos/{$producto}")->assertOk();
            $this->llamar('DELETE', "{$recurso}/{$id}")->assertOk();
        }
        $this->llamar('GET', 'productos/opciones')->assertOk()->assertJsonPath('data.afectaciones.0.value', '10');
        $this->llamar('GET', 'listas-precio')->assertOk();
    }

    public function test_costo_oculto_e_inalterable_sin_permiso(): void
    {
        $id = $this->llamar('POST', 'productos', $this->datos(['precio_compra' => '50']))->assertJsonPath('data.precio_compra', '50.000000')->json('data.id');
        $almacenero = $this->crearUsuarioConRol($this->empresa, 'Almacenero');

        $this->llamar('GET', 'productos', [], $almacenero)->assertOk()->assertJsonMissingPath('data.0.precio_compra');
        $this->llamar('PUT', "productos/{$id}", $this->datos(['precio_compra' => '1']), $almacenero)->assertOk()->assertJsonMissingPath('data.precio_compra');
        $this->llamar('GET', 'productos')->assertJsonPath('data.0.precio_compra', '50.000000');
        $this->llamar('DELETE', "productos/{$id}", [], $almacenero)->assertForbidden();
    }

    public function test_aislamiento_entre_empresas(): void
    {
        $categoria = $this->crear('categorias', 'Ajena');
        $lista = $this->crear('listas-precio', 'Ajena');
        $id = $this->llamar('POST', 'productos', $this->datos(['sku' => 'A1']))->json('data.id');

        ['empresa' => $this->empresa, 'owner' => $this->owner] = $this->crearEscenario('20100000002');
        $this->llamar('GET', 'productos')->assertOk()->assertJsonCount(0, 'data');
        $this->llamar('PUT', "productos/{$id}", $this->datos())->assertNotFound();
        $this->llamar('DELETE', "productos/{$id}")->assertNotFound();
        $this->llamar('DELETE', "categorias/{$categoria}")->assertNotFound();
        $this->llamar('POST', 'productos', $this->datos(['categoria_id' => $categoria]))->assertJsonValidationErrors('categoria_id');
        $this->llamar('POST', 'productos', $this->datos(['precios' => [['lista_precio_id' => $lista, 'cantidad_minima' => 1, 'precio' => 1]]]))
            ->assertJsonValidationErrors('precios.0.lista_precio_id');
        $this->llamar('POST', 'productos', $this->datos(['sku' => 'A1']))->assertCreated();
    }
}
