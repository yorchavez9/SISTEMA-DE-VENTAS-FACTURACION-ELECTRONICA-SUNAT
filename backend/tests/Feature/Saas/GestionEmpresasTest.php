<?php

namespace Tests\Feature\Saas;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Almacen;
use App\Models\Empresa;
use App\Models\Producto;
use App\Models\Tercero;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class GestionEmpresasTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $a;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        ['empresa' => $this->a, 'owner' => $this->owner] = $this->crearEscenario();
    }

    private function otra(): Empresa
    {
        $id = $this->actingAs($this->owner)->postJson('/api/cuenta/empresas', ['ruc' => '20100070970', 'razon_social' => 'OTRA SAC'])->assertCreated()->json('data.id');

        return Empresa::findOrFail($id);
    }

    public function test_activar_y_desactivar_empresas(): void
    {
        $b = $this->otra();
        $this->actingAs($this->owner)->getJson('/api/cuenta')->assertOk()
            ->assertJsonPath('data.empresas.0.integracion', 'sin_configurar')->assertJsonPath('data.empresas.1.movimientos', []);

        $this->patchJson("/api/cuenta/empresas/{$this->a->id}/estado", ['activa' => false])->assertOk()->assertJsonPath('data.estado', 'inactiva');
        // Nadie entra a una empresa inactiva, y la cuenta conserva al menos una activa.
        $this->getJson('/api/empresa', $this->headersEmpresa($this->a))->assertForbidden();
        $this->patchJson("/api/cuenta/empresas/{$b->id}/estado", ['activa' => false])->assertUnprocessable();
        $this->patchJson("/api/cuenta/empresas/{$this->a->id}/estado", ['activa' => true])->assertOk()->assertJsonPath('data.estado', 'activa');
        $this->getJson('/api/empresa', $this->headersEmpresa($this->a))->assertOk();

        // Solo el propietario, y solo empresas de su cuenta.
        $usuario = $this->crearUsuarioConRol($this->a, 'Administrador');
        $this->actingAs($usuario)->patchJson("/api/cuenta/empresas/{$b->id}/estado", ['activa' => false])->assertForbidden();
        ['empresa' => $ajena] = $this->crearEscenario('20100000002');
        $this->actingAs($this->owner)->deleteJson("/api/cuenta/empresas/{$ajena->id}", ['confirmacion' => $ajena->ruc])->assertNotFound();
    }

    public function test_eliminar_solo_sin_movimientos(): void
    {
        $b = $this->otra();
        $en = fn (Empresa $e, callable $f) => app(EmpresaContext::class)->run($e, $f);

        // A tiene un ingreso de inventario: no se elimina.
        $producto = $en($this->a, fn () => Producto::create(['tipo' => 'bien', 'sku' => 'P1', 'nombre' => 'P1', 'unidad' => 'NIU', 'precio_venta' => 10, 'tip_afe_igv' => '10']));
        $this->actingAs($this->owner)->postJson('/api/inventario/operaciones', [
            'tipo' => 'inicial', 'almacen_id' => $en($this->a, fn () => Almacen::query()->value('id')),
            'items' => [['producto_id' => $producto->id, 'cantidad' => 2, 'costo_unitario' => 5]],
        ], [...$this->headersEmpresa($this->a), 'Idempotency-Key' => 'inv-1'])->assertCreated();
        $empresas = collect($this->getJson('/api/cuenta')->assertOk()->json('data.empresas'))->keyBy('id');
        $this->assertSame(['movimientos de inventario', 'operaciones de inventario'], $empresas[$this->a->id]['movimientos']);
        $this->assertSame([], $empresas[$b->id]['movimientos']);
        $this->deleteJson("/api/cuenta/empresas/{$this->a->id}", ['confirmacion' => $this->a->ruc])->assertUnprocessable()
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'Desactívela'));

        // B solo tiene datos maestros: se elimina con todo lo suyo, confirmando con el RUC.
        $en($b, function (): void {
            Producto::create(['tipo' => 'bien', 'sku' => 'P1', 'nombre' => 'P1', 'unidad' => 'NIU', 'precio_venta' => 10, 'tip_afe_igv' => '10']);
            Tercero::create(['tipo_doc' => '6', 'num_doc' => '20100070970', 'razon_social' => 'CLIENTE', 'es_cliente' => true, 'activo' => true]);
        });
        $this->owner->forceFill(['ultima_empresa_id' => $b->id])->save();
        Storage::fake();
        Storage::put("empresas/{$b->uuid}/productos/foto.webp", 'x');
        Storage::put("empresas/{$this->a->uuid}/logo/logo.png", 'x');
        $this->deleteJson("/api/cuenta/empresas/{$b->id}", ['confirmacion' => '20100000001'])->assertJsonValidationErrors('confirmacion');
        $this->deleteJson("/api/cuenta/empresas/{$b->id}", ['confirmacion' => $b->ruc])->assertOk();

        $this->assertNull(Empresa::find($b->id));
        // Sus archivos (logo, icono, fotos de productos) se van con ella; los de otra empresa quedan.
        Storage::assertMissing("empresas/{$b->uuid}/productos/foto.webp");
        Storage::assertExists("empresas/{$this->a->uuid}/logo/logo.png");
        foreach (['sucursales', 'almacenes', 'cajas', 'productos', 'terceros', 'roles', 'empresa_user', 'empresa_integraciones'] as $tabla) {
            $this->assertSame(0, DB::table($tabla)->where('empresa_id', $b->id)->count(), $tabla);
        }
        $this->assertNull($this->owner->refresh()->ultima_empresa_id);
        $this->assertSame(1, DB::table('productos')->where('empresa_id', $this->a->id)->count());

        // La última empresa activa no se elimina.
        $this->deleteJson("/api/cuenta/empresas/{$this->a->id}", ['confirmacion' => $this->a->ruc])->assertUnprocessable();
    }
}
