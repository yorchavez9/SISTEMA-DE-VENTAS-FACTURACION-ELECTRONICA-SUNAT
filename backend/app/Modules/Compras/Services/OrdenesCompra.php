<?php

namespace App\Modules\Compras\Services;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Empresa;
use App\Models\OrdenCompra;
use App\Models\Producto;
use App\Models\Tercero;
use App\Models\User;
use App\Modules\Organizacion\Support\AlmacenesPermitidos;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/** Órdenes de compra: se emiten, se corrigen mientras nadie las atiende y se cierran con la compra que llega. */
final class OrdenesCompra
{
    public function __construct(private readonly EmpresaContext $context, private readonly AlmacenesPermitidos $almacenes) {}

    /** @param array<string, mixed> $d validados por OrdenCompraController */
    public function crear(array $d, User $user): OrdenCompra
    {
        $this->almacenes->exigir($user, (int) $d['almacen_id']);
        $empresa = $this->context->require();

        return DB::transaction(function () use ($d, $user, $empresa): OrdenCompra {
            Empresa::query()->lockForUpdate()->findOrFail($empresa->id); // números consecutivos sin repetir
            $o = OrdenCompra::create([
                ...$this->datos($d), 'numero' => (int) OrdenCompra::query()->max('numero') + 1,
                'fecha_emision' => today()->toDateString(), 'user_id' => $user->id,
            ]);
            $o->items()->createMany($this->items($d['items']));
            $o->update(['total' => $this->total($o)]);
            activity('compras')->performedOn($o)->withProperties(['total' => $o->total])->log("Orden de compra {$o->codigo}");

            return $o->refresh();
        }, 3);
    }

    /** @param array<string, mixed> $d */
    public function actualizar(int $id, array $d, User $user): OrdenCompra
    {
        $this->almacenes->exigir($user, (int) $d['almacen_id']);

        return DB::transaction(function () use ($id, $d): OrdenCompra {
            $o = OrdenCompra::query()->lockForUpdate()->findOrFail($id);
            abort_unless($o->estado === OrdenCompra::EMITIDA, 422, 'Solo se modifica una orden que aún no se recibió ni se anuló.');
            $o->update($this->datos($d));
            $o->items()->delete();
            $o->items()->createMany($this->items($d['items']));
            $o->update(['total' => $this->total($o)]);
            activity('compras')->performedOn($o)->log("Modificación de la orden {$o->codigo}");

            return $o;
        }, 3);
    }

    public function anular(int $id, string $motivo): OrdenCompra
    {
        return DB::transaction(function () use ($id, $motivo): OrdenCompra {
            $o = OrdenCompra::query()->lockForUpdate()->findOrFail($id);
            abort_unless($o->estado === OrdenCompra::EMITIDA, 422, 'Solo se anula una orden que aún no se recibió.');
            $o->update(['estado' => OrdenCompra::ANULADA, 'motivo_anulacion' => $motivo]);
            activity('compras')->performedOn($o)->withProperties(['motivo' => $motivo])->log("Anulación de la orden {$o->codigo}");

            return $o;
        }, 3);
    }

    /** @param array<string, mixed> $d */
    private function datos(array $d): array
    {
        $p = Tercero::query()->findOrFail($d['tercero_id']);

        return [
            'tercero_id' => $p->id, 'proveedor_num_doc' => $p->num_doc, 'proveedor_nombre' => $p->razon_social, 'almacen_id' => $d['almacen_id'],
            'fecha_entrega' => $d['fecha_entrega'] ?? null, 'condiciones' => $d['condiciones'] ?? null, 'observacion' => $d['observacion'] ?? null, 'total' => '0',
        ];
    }

    /**
     * @param  list<array{producto_id: int, cantidad: string|float, precio: string|float}>  $items
     * @return list<array<string, mixed>>
     */
    private function items(array $items): array
    {
        $productos = Producto::query()->findMany(array_column($items, 'producto_id'))->keyBy('id');

        return array_map(function (array $i) use ($productos): array {
            $p = $productos[$i['producto_id']];
            $cantidad = BigDecimal::of((string) $i['cantidad']);
            $precio = BigDecimal::of((string) $i['precio']);

            return [
                'producto_id' => $p->id, 'codigo' => $p->sku, 'descripcion' => $p->nombre, 'unidad' => $p->unidad,
                'cantidad' => (string) $cantidad, 'precio' => (string) $precio, 'total' => (string) $cantidad->multipliedBy($precio)->toScale(2, RoundingMode::HalfUp),
            ];
        }, $items);
    }

    private function total(OrdenCompra $o): string
    {
        return (string) $o->items()->get()->reduce(fn (BigDecimal $s, $i) => $s->plus($i->total), BigDecimal::zero()->toScale(2));
    }
}
