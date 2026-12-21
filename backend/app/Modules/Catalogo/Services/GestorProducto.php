<?php

namespace App\Modules\Catalogo\Services;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Empresa;
use App\Models\Producto;
use App\Modules\Catalogo\Support\CatalogosSunat;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Validación y guardado de productos: las mismas reglas para el formulario y la importación. */
final class GestorProducto
{
    public function __construct(private readonly EmpresaContext $context) {}

    /** @param array<string, mixed> $entrada */
    public function crear(array $entrada, bool $conCostos): Producto
    {
        [$datos, $precios] = $this->validar($entrada, $conCostos);

        return DB::transaction(function () use ($datos, $precios): Producto {
            $datos['sku'] ??= $this->siguienteSku();
            $producto = Producto::create($datos);
            $producto->precios()->createMany($precios);

            return $producto;
        });
    }

    /** @param array<string, mixed> $entrada */
    public function actualizar(Producto $producto, array $entrada, bool $conCostos, bool $conPrecios = true): Producto
    {
        [$datos, $precios] = $this->validar($entrada, $conCostos, $producto);
        $datos['sku'] ??= $producto->sku;
        // Cambiarlos alteraría el significado del kardex ya registrado.
        foreach (['tipo' => 'el tipo', 'unidad' => 'la unidad'] as $campo => $nombre) {
            if ($datos[$campo] !== $producto->{$campo} && $producto->movimientos()->exists()) {
                throw ValidationException::withMessages([$campo => "No se puede cambiar {$nombre}: el producto tiene movimientos de inventario."]);
            }
        }

        DB::transaction(function () use ($producto, $datos, $precios, $conPrecios): void {
            $producto->update($datos);
            if ($conPrecios) {
                $this->reemplazarPrecios($producto, $precios);
            }
        });

        return $producto;
    }

    /** Correlativo por empresa; el bloqueo evita que dos altas simultáneas obtengan el mismo. */
    private function siguienteSku(): string
    {
        Empresa::query()->whereKey($this->context->id())->lockForUpdate()->first();
        $n = Producto::query()->count();
        do {
            $sku = 'P'.str_pad((string) ++$n, 5, '0', STR_PAD_LEFT);
        } while (Producto::query()->where('sku', $sku)->exists());

        return $sku;
    }

    /** @param list<array<string, mixed>> $nuevos */
    private function reemplazarPrecios(Producto $producto, array $nuevos): void
    {
        $foto = fn () => $producto->precios()->get(['lista_precio_id', 'cantidad_minima', 'precio'])->toArray();
        $antes = $foto();
        $producto->precios()->delete();
        $producto->precios()->createMany($nuevos);
        $despues = $foto();

        if ($antes !== $despues) {
            activity('productos')->performedOn($producto)->event('updated')
                ->withProperties(['old' => ['precios' => $antes], 'attributes' => ['precios' => $despues]])
                ->log('Precios por lista actualizados');
        }
    }

    /**
     * @param  array<string, mixed>  $entrada
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>} datos del producto y precios por lista
     */
    private function validar(array $entrada, bool $conCostos, ?Producto $actual = null): array
    {
        $empresaId = $this->context->id();
        $unico = fn () => Rule::unique('productos')->where('empresa_id', $empresaId)->ignore($actual?->id);
        $propio = fn (string $tabla) => Rule::exists($tabla, 'id')->where('empresa_id', $empresaId);
        $precio = ['numeric', 'decimal:0,6', 'min:0', 'max:999999999'];

        $d = Validator::make($entrada, [
            'tipo' => ['required', Rule::in(['bien', 'servicio'])],
            'sku' => ['nullable', 'string', 'max:30', $unico()],
            'codigo_barras' => ['nullable', 'string', 'max:50', $unico()],
            'nombre' => ['required', 'string', 'max:250'],
            'categoria_id' => ['nullable', 'integer', $propio('categorias')],
            'marca_id' => ['nullable', 'integer', $propio('marcas')],
            'unidad' => ['required', 'string', Rule::in(CatalogosSunat::codigos(CatalogosSunat::UNIDADES))],
            'cod_producto_sunat' => ['nullable', 'digits:8'],
            'tip_afe_igv' => ['required', 'string', Rule::in(CatalogosSunat::codigos(CatalogosSunat::AFECTACIONES))],
            'tip_sis_isc' => ['nullable', 'string', Rule::in(CatalogosSunat::codigos(CatalogosSunat::SISTEMAS_ISC))],
            'porcentaje_isc' => ['nullable', 'required_with:tip_sis_isc', 'numeric', 'gt:0', 'max:999'],
            'afecto_icbper' => ['required', 'boolean'],
            'detraccion_tasa_id' => ['nullable', 'integer', Rule::exists('tasas_tributarias', 'id')->where('tipo', 'detraccion')
                // Una tasa desactivada no se puede elegir, pero no impide editar el producto que ya la tenía.
                ->where(fn ($q) => $q->where('activo', true)->orWhere('id', $actual?->detraccion_tasa_id))],
            'sujeto_percepcion' => ['required', 'boolean'],
            'precio_venta' => ['required', ...$precio],
            'precio_compra' => ['nullable', ...$precio],
            'stock_minimo' => ['nullable', ...$precio],
            'activo' => ['required', 'boolean'],
            'precios' => ['present', 'array', 'max:50'],
            'precios.*.lista_precio_id' => ['required', 'integer', $propio('listas_precio')],
            'precios.*.cantidad_minima' => ['required', 'numeric', 'decimal:0,6', 'gt:0', 'max:999999999'],
            'precios.*.precio' => ['required', ...$precio],
        ])->validate();

        $this->sinRepetidos($d['precios']);
        $d['stock_minimo'] = $d['tipo'] === 'bien' ? ($d['stock_minimo'] ?? 0) : 0;
        if (empty($d['tip_sis_isc'])) {
            $d['tip_sis_isc'] = $d['porcentaje_isc'] = null;
        }
        // Quien no puede ver el costo tampoco lo cambia (ni lo borra por enviarlo vacío).
        if (! $conCostos) {
            unset($d['precio_compra']);
        }

        return [Arr::except($d, 'precios'), $d['precios']];
    }

    /** @param list<array<string, mixed>> $precios */
    private function sinRepetidos(array $precios): void
    {
        $vistos = [];
        foreach ($precios as $i => $p) {
            $clave = $p['lista_precio_id'].'|'.(float) $p['cantidad_minima'];
            if (isset($vistos[$clave])) {
                throw ValidationException::withMessages(["precios.{$i}.cantidad_minima" => 'Ya hay un precio de esa lista para esa cantidad.']);
            }
            $vistos[$clave] = true;
        }
    }
}
