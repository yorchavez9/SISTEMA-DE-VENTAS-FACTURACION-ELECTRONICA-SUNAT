<?php

namespace Tests\Feature\Catalogo;

use App\Models\Empresa;
use App\Models\Producto;
use App\Models\User;
use Database\Seeders\PlataformaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImagenProductoTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        ['empresa' => $this->empresa, 'owner' => $this->owner] = $this->crearEscenario();
        $this->seed(PlataformaSeeder::class);
        Storage::fake();
    }

    private function llamar(string $metodo, string $ruta, array $datos = [], ?User $user = null, ?Empresa $empresa = null)
    {
        return $this->actingAs($user ?? $this->owner)->json($metodo, '/api/'.$ruta, $datos, $this->headersEmpresa($empresa ?? $this->empresa));
    }

    private function producto(string $nombre = 'Teclado', array $extra = []): int
    {
        return $this->llamar('POST', 'productos', [
            'tipo' => 'bien', 'nombre' => $nombre, 'unidad' => 'NIU', 'tip_afe_igv' => '10', 'afecto_icbper' => false,
            'sujeto_percepcion' => false, 'precio_venta' => '118.00', 'activo' => true, 'precios' => [], ...$extra,
        ])->assertCreated()->json('data.id');
    }

    public function test_sube_reduce_sirve_y_quita_la_imagen(): void
    {
        $id = $this->producto();
        $foto = UploadedFile::fake()->image('foto.jpg', 1600, 800);

        $url = $this->llamar('POST', "productos/{$id}/imagen", ['imagen' => $foto])->assertOk()
            ->assertJsonMissingPath('data.imagen_path')->json('data.imagen_url');
        $this->assertStringStartsWith('/api/media/productos/', $url);

        $ruta = Producto::withoutGlobalScopes()->find($id)->imagen_path;
        [$ancho, $alto] = getimagesizefromstring(Storage::get($ruta));
        $this->assertSame([640, 320], [$ancho, $alto]);

        // Se sirve sin sesión, con caché larga; sin firma o alterada, no.
        $this->app['auth']->forgetGuards();
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->assertStringContainsString('immutable', $this->get($url)->headers->get('Cache-Control'));
        $this->get(strtok($url, '?'))->assertForbidden();
        $this->get(str_replace('signature=', 'signature=0', $url))->assertForbidden();

        // Reemplazar borra la anterior; quitar la borra.
        $this->llamar('POST', "productos/{$id}/imagen", ['imagen' => UploadedFile::fake()->image('otra.png', 100, 100)])->assertOk();
        Storage::assertMissing($ruta);
        $nueva = Producto::withoutGlobalScopes()->find($id)->imagen_path;
        $this->llamar('DELETE', "productos/{$id}/imagen")->assertOk()->assertJsonPath('data.imagen_url', null);
        Storage::assertMissing($nueva);
    }

    public function test_valida_permiso_formato_y_empresa(): void
    {
        $id = $this->producto();
        $this->llamar('POST', "productos/{$id}/imagen", ['imagen' => UploadedFile::fake()->create('doc.pdf', 10, 'application/pdf')])
            ->assertJsonValidationErrors('imagen');

        $vendedor = $this->crearUsuarioConRol($this->empresa, 'Vendedor');
        $this->llamar('POST', "productos/{$id}/imagen", ['imagen' => UploadedFile::fake()->image('a.jpg')], $vendedor)->assertForbidden();

        // Otra empresa no ve el producto.
        ['empresa' => $otra, 'owner' => $dueno] = $this->crearEscenario('20100000002');
        $this->llamar('POST', "productos/{$id}/imagen", ['imagen' => UploadedFile::fake()->image('a.jpg')], $dueno, $otra)->assertNotFound();
    }

    public function test_catalogo_de_venta_filtra_por_categoria_y_disponibilidad(): void
    {
        $categoria = $this->llamar('POST', 'categorias', ['nombre' => 'Bebidas'])->assertCreated()->json('data.id');
        $this->llamar('POST', 'categorias', ['nombre' => 'Vacía'])->assertCreated();
        $agua = $this->producto('Agua', ['categoria_id' => $categoria]);
        $this->producto('Teclado');
        $this->producto('Instalación', ['tipo' => 'servicio']);

        $this->llamar('GET', 'ventas/categorias')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.nombre', 'Bebidas');
        $this->llamar('GET', "ventas/productos?categoria_id={$categoria}")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $agua)->assertJsonPath('data.0.categoria_id', $categoria);
        // Sin stock, solo el servicio está disponible.
        $this->llamar('GET', 'ventas/productos?disponibles=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.nombre', 'Instalación');
    }
}
