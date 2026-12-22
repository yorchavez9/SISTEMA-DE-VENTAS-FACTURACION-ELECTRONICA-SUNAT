<?php

namespace App\Modules\Importacion\Services;

use App\Models\Almacen;
use App\Models\MovimientoInventario;
use App\Models\OperacionInventario;
use App\Models\Producto;
use App\Models\Stock;
use App\Models\User;
use App\Modules\Importacion\Support\LibroExcel;
use App\Modules\Inventario\Services\Kardex;
use App\Modules\Inventario\Services\RegistrarOperacion;
use App\Modules\Organizacion\Support\AlmacenesPermitidos;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;

/** Stock inicial. Los productos que ya tienen movimientos en el almacén se omiten. */
final class ImportadorStock extends Importador
{
    /** @var Collection<int, Almacen>|null */
    private ?Collection $almacenes = null;

    /** @var array<int, OperacionInventario> una por almacén */
    private array $operaciones = [];

    public function __construct(LibroExcel $libro, private readonly Kardex $kardex, private readonly RegistrarOperacion $registrar, private readonly AlmacenesPermitidos $permitidos)
    {
        parent::__construct($libro);
    }

    public function columnas(User $user): array
    {
        $columnas = [
            'sku' => ['titulo' => 'Código interno', 'ayuda' => 'Código interno o código de barras de un producto ya registrado.', 'obligatoria' => true],
            'almacen' => ['titulo' => 'Almacén', 'ayuda' => 'Nombre del almacén. Vacío = almacén principal de la sucursal principal.'],
            'cantidad' => ['titulo' => 'Cantidad', 'ayuda' => 'Mayor que cero, hasta 6 decimales.', 'obligatoria' => true],
            'costo_unitario' => ['titulo' => 'Costo unitario', 'ayuda' => 'En soles. Sin IGV si lo usa como crédito fiscal.', 'obligatoria' => true],
        ];
        if (! $user->can('productos.ver_costos')) {
            unset($columnas['costo_unitario']);
        }

        return $columnas;
    }

    protected function log(): string
    {
        return 'inventario';
    }

    protected function buscar(array $fila): ?Model
    {
        $clave = ['almacen_id' => $this->almacen($fila)->id, 'producto_id' => $this->producto($fila)->id];

        return MovimientoInventario::query()->where($clave)->exists() ? Stock::query()->where($clave)->sole() : null;
    }

    protected function guardar(array $fila, ?Model $actual): Model
    {
        if ($actual) {
            $this->error('El stock inicial no se actualiza.');
        }
        $conCosto = $this->user->can('productos.ver_costos');
        $numero = ['required', 'numeric', 'decimal:0,6', 'max:999999999'];
        $d = Validator::make([
            'cantidad' => $this->texto($fila['cantidad'] ?? null), 'costo_unitario' => $this->texto($fila['costo_unitario'] ?? null),
        ], ['cantidad' => [...$numero, 'gt:0'], 'costo_unitario' => $conCosto ? [...$numero, 'min:0'] : ['exclude']])->validate();

        $almacen = $this->almacen($fila)->id;
        if (! $this->permitidos->puede($this->user, $almacen)) {
            $this->error("No tiene acceso al almacén {$this->almacen($fila)->nombre}.");
        }
        $producto = $this->producto($fila)->id;
        $operacion = $this->operaciones[$almacen] ??= $this->registrar->crear([
            'tipo' => OperacionInventario::INICIAL, 'almacen_id' => $almacen, 'observacion' => 'Importación desde Excel',
        ], $this->user);
        $stock = $this->kardex->bloquear([[$almacen, $producto]])["{$almacen}-{$producto}"];
        $this->kardex->mover($stock, BigDecimal::of($d['cantidad']), OperacionInventario::INICIAL, $operacion, $this->user->id,
            $conCosto ? BigDecimal::of($d['costo_unitario']) : null);

        return $stock;
    }

    /** @param array<string, scalar|null> $fila */
    private function producto(array $fila): Producto
    {
        $codigo = $this->texto($fila['sku'] ?? null) ?? $this->error('El código interno es obligatorio.');
        $producto = Producto::query()->where('sku', $codigo)->first() ?? Producto::query()->where('codigo_barras', $codigo)->first();

        return match (true) {
            $producto === null => $this->error("No existe un producto con el código \"{$codigo}\"."),
            $producto->tipo !== 'bien' => $this->error("\"{$codigo}\" es un servicio: no maneja stock."),
            default => $producto,
        };
    }

    /** @param array<string, scalar|null> $fila */
    private function almacen(array $fila): Almacen
    {
        $this->almacenes ??= Almacen::query()->with('sucursal')->where('activo', true)->get();
        $nombre = $this->texto($fila['almacen'] ?? null);
        if ($nombre === null) {
            return $this->almacenes->first(fn (Almacen $a) => $a->es_principal && $a->sucursal->es_principal)
                ?? $this->error('Indique el almacén: no hay uno principal.');
        }

        return $this->almacenes->find($this->opcion($nombre, $this->almacenes->pluck('nombre', 'id')->all(), 'Almacén'));
    }
}
