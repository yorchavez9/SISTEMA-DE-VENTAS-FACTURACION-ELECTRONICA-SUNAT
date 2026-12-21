<?php

namespace Tests\Feature\Catalogo;

use App\Core\Rules\RucValido;
use App\Models\Producto;
use App\Models\Tercero;
use Database\Seeders\CatalogoDemoSeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\TercerosDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SeedersDemoTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeders_son_repetibles_y_no_pisan_cambios(): void
    {
        $this->seed(DatabaseSeeder::class);
        $tablas = ['productos', 'producto_precios', 'categorias', 'marcas', 'listas_precio', 'terceros'];
        $conteo = fn () => array_map(fn (string $t) => DB::table($t)->count(), $tablas);
        $inicial = $conteo();
        $this->assertNotContains(0, $inicial);
        $this->assertSame(2, Producto::withoutGlobalScopes()->whereNotNull('detraccion_tasa_id')->count());
        foreach (Tercero::withoutGlobalScopes()->where('tipo_doc', Tercero::RUC)->pluck('num_doc') as $ruc) {
            $this->assertTrue(RucValido::esValido($ruc), $ruc);
        }

        DB::table('productos')->where('sku', 'TEC-001')->update(['precio_venta' => 1]);
        $this->seed([CatalogoDemoSeeder::class, TercerosDemoSeeder::class]);
        $this->assertSame($inicial, $conteo());
        $this->assertEquals(1, DB::table('productos')->where('sku', 'TEC-001')->value('precio_venta'));
    }
}
