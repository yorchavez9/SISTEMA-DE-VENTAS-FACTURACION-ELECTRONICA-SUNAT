<?php

namespace App\Modules\Compras\Services;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Compra;
use App\Models\CompraItem;
use App\Models\OrdenCompra;
use App\Models\Producto;
use App\Models\Retencion;
use App\Models\Tercero;
use App\Models\User;
use App\Modules\Caja\Services\Tesoreria;
use App\Modules\Cuentas\Services\Pagos;
use App\Modules\Inventario\Services\Kardex;
use App\Modules\Organizacion\Support\AlmacenesPermitidos;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RegistrarCompra
{
    /** Máxima diferencia aceptada entre lo calculado y el total impreso, por redondeos del proveedor. */
    private const TOLERANCIA = 1;

    public function __construct(
        private readonly EmpresaContext $context,
        private readonly Kardex $kardex,
        private readonly Tesoreria $tesoreria,
        private readonly Pagos $pagos,
    ) {}

    /** @param array<string, mixed> $d validados por CompraController */
    public function ejecutar(array $d, User $user): Compra
    {
        app(AlmacenesPermitidos::class)->exigir($user, (int) $d['almacen_id']);
        $proveedor = Tercero::findOrFail($d['tercero_id']);
        if ($d['tipo_comprobante'] === Compra::FACTURA && $proveedor->tipo_doc !== '6') {
            $this->error('tercero_id', 'Una factura solo la emite un proveedor con RUC.');
        }
        // Solo la factura da crédito fiscal, y nunca a una empresa del NRUS.
        $creditoFiscal = $d['credito_fiscal'] && $d['tipo_comprobante'] === Compra::FACTURA && $this->context->require()->tax_regime !== 'rus';
        $productos = Producto::query()->findMany(array_column($d['items'], 'producto_id'))->keyBy('id');
        $items = array_map(fn (array $i) => $this->item($i, $productos[$i['producto_id']], $d, $creditoFiscal), $d['items']);

        $suma = fn (string $campo, ?bool $gravado = null) => array_reduce($items,
            fn (BigDecimal $s, array $i) => $gravado === null || $i['gravado'] === $gravado ? $s->plus($i[$campo]) : $s, BigDecimal::zero()->toScale(2));
        $redondeo = BigDecimal::of((string) $d['total_documento'])->minus($suma('total'))->toScale(2);
        if ($redondeo->abs()->isGreaterThan(self::TOLERANCIA)) {
            $this->error('total_documento', "Los productos suman S/ {$suma('total')}. Revise cantidades, precios e IGV.");
        }

        $serie = strtoupper($d['serie']);
        $correlativo = ltrim($d['correlativo'], '0');
        $cabecera = [
            'almacen_id' => $d['almacen_id'], 'tercero_id' => $proveedor->id, 'proveedor_num_doc' => $proveedor->num_doc, 'proveedor_nombre' => $proveedor->razon_social,
            'tipo_comprobante' => $d['tipo_comprobante'], 'serie' => $serie, 'correlativo' => $correlativo, 'numero' => "{$serie}-{$correlativo}",
            'fecha_emision' => $d['fecha_emision'], 'fecha_vencimiento' => $d['forma_pago'] === 'credito' ? $d['fecha_vencimiento'] : $d['fecha_emision'],
            'forma_pago' => $d['forma_pago'], 'credito_fiscal' => $creditoFiscal, 'tasa_igv' => $d['tasa_igv'],
            'gravadas' => (string) $suma('valor', true), 'no_gravadas' => (string) $suma('valor', false), 'igv' => (string) $suma('igv'),
            'redondeo' => (string) $redondeo, 'total' => (string) $d['total_documento'], 'observacion' => $d['observacion'] ?? null, 'user_id' => $user->id,
        ];

        $retencion = null;
        try {
            $compra = DB::transaction(function () use ($cabecera, $items, $productos, $d, $user, &$retencion): Compra {
                $compra = Compra::create($cabecera);
                if ($ordenId = $d['orden_compra_id'] ?? null) {
                    $this->atender($ordenId, $compra);
                }
                $compra->items()->createMany($items);
                $this->ingresar($compra, $items, $productos, $user);
                if ($d['pago'] ?? null) {
                    [, $retencion] = $this->pagos->aplicar($compra, $d['pago']['metodo'], BigDecimal::of($compra->total), $d['pago']['referencia'] ?? null, $user, 'pago.metodo', $d['pago']['sin_retencion'] ?? null);
                }
                activity('compras')->performedOn($compra)->withProperties($compra->only(['proveedor_num_doc', 'total']))->log("Compra {$compra->numero}");

                return $compra->refresh();
            }, 3);
            $this->pagos->despachar($retencion);

            return $compra;
        } catch (UniqueConstraintViolationException) {
            $this->error('correlativo', "{$cabecera['numero']} de este proveedor ya está registrado.");
        }
    }

    /** Retira la mercadería al costo con que entró y devuelve a la caja lo pagado. */
    public function anular(int $id, string $motivo, User $user): Compra
    {
        return DB::transaction(function () use ($id, $motivo, $user): Compra {
            $compra = Compra::query()->with('items.producto')->lockForUpdate()->findOrFail($id);
            abort_unless($compra->estado === 'registrada', 422, 'Esta compra ya está anulada.');
            // Una retención que llegó a la API solo se deja sin efecto revirtiéndola ante SUNAT.
            $vigentes = $compra->retenciones()->with('documentos:id,retencion_id,compra_id')->where('sunat_estado', '!=', Retencion::ANULADO)->get();
            $emitida = $vigentes->first(fn (Retencion $r) => $r->api_id !== null || $r->enviado_at !== null);
            abort_if($emitida !== null, 422, "No se puede anular: tiene el comprobante de retención {$emitida?->numero}. Reviértalo antes en Facturación SUNAT > Retenciones.");
            // Una retención aún no enviada que agrupa otras facturas también les rebaja la deuda: no se descarta en silencio.
            abort_if($vigentes->contains(fn (Retencion $r) => $r->documentos->contains(fn ($d) => $d->compra_id !== $compra->id)), 422,
                'No se puede anular: su retención pendiente de envío también cubre otras facturas. Espere a que se emita y reviértala.');
            Retencion::query()->whereKey($vigentes->modelKeys())->update(['sunat_estado' => Retencion::ANULADO]);

            $bienes = $compra->items->filter(fn (CompraItem $i) => $i->producto->tipo === 'bien');
            $stocks = $this->kardex->bloquear($bienes->map(fn (CompraItem $i) => [$compra->almacen_id, $i->producto_id])->values()->all());
            foreach ($bienes as $i) {
                $stock = $stocks["{$compra->almacen_id}-{$i->producto_id}"];
                abort_if(BigDecimal::of($stock->cantidad)->isLessThan($i->cantidad), 422,
                    "No se puede anular: de {$i->descripcion} solo quedan ".Kardex::legible($stock->cantidad).' en el almacén.');
                $this->kardex->mover($stock, BigDecimal::of($i->cantidad)->negated(), 'anulacion_compra', $compra, $user->id, BigDecimal::of($i->costo_unitario));
            }
            $this->tesoreria->devolverPagos($compra, $user);
            // La orden que atendía vuelve a quedar pendiente.
            OrdenCompra::query()->where('compra_id', $compra->id)->update(['estado' => OrdenCompra::EMITIDA, 'compra_id' => null]);
            $compra->update(['estado' => 'anulada', 'motivo_anulacion' => $motivo, 'vigente' => null]);
            activity('compras')->performedOn($compra)->withProperties(['motivo' => $motivo])->log("Anulación de compra {$compra->numero}");

            return $compra;
        }, 3);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  Collection<int, Producto>  $productos
     */
    private function ingresar(Compra $compra, array $items, Collection $productos, User $user): void
    {
        $bienes = array_filter($items, fn (array $i) => $productos[$i['producto_id']]->tipo === 'bien');
        $stocks = $this->kardex->bloquear(array_values(array_map(fn (array $i) => [$compra->almacen_id, $i['producto_id']], $bienes)));
        foreach ($bienes as $i) {
            $this->kardex->mover($stocks["{$compra->almacen_id}-{$i['producto_id']}"], BigDecimal::of($i['cantidad']), 'compra', $compra, $user->id,
                BigDecimal::of($i['costo_unitario']));
        }
        // Precio de compra de referencia del catálogo: el último, con impuestos.
        foreach ($items as $i) {
            $productos[$i['producto_id']]->update(['precio_compra' => (string) BigDecimal::of($i['total'])->dividedBy($i['cantidad'], 6, RoundingMode::HalfUp)]);
        }
    }

    /**
     * @param  array<string, mixed>  $i
     * @param  array<string, mixed>  $d
     * @return array<string, mixed>
     */
    private function item(array $i, Producto $p, array $d, bool $creditoFiscal): array
    {
        $cantidad = BigDecimal::of((string) $i['cantidad']);
        $importe = $cantidad->multipliedBy((string) $i['precio'])->toScale(2, RoundingMode::HalfUp);
        $tasa = $i['gravado'] ? BigDecimal::of((string) $d['tasa_igv'])->dividedBy(100, 4) : BigDecimal::zero();
        if ($d['precios_con_igv']) {
            $valor = $importe->dividedBy($tasa->plus(1), 2, RoundingMode::HalfUp);
            $igv = $importe->minus($valor);
        } else {
            $valor = $importe;
            $igv = $importe->multipliedBy($tasa)->toScale(2, RoundingMode::HalfUp);
        }
        $total = $valor->plus($igv);

        return [
            'producto_id' => $p->id, 'codigo' => $p->sku, 'descripcion' => $p->nombre, 'unidad' => $p->unidad, 'gravado' => (bool) $i['gravado'],
            'cantidad' => (string) $cantidad, 'valor' => (string) $valor, 'igv' => (string) $igv, 'total' => (string) $total,
            'costo_unitario' => (string) ($creditoFiscal ? $valor : $total)->dividedBy($cantidad, 6, RoundingMode::HalfUp),
        ];
    }

    /** La compra cierra la orden de compra del mismo proveedor que atiende. */
    private function atender(int $ordenId, Compra $compra): void
    {
        $o = OrdenCompra::query()->lockForUpdate()->find($ordenId) ?? $this->error('orden_compra_id', 'La orden de compra no existe.');
        if ($o->estado !== OrdenCompra::EMITIDA) {
            $this->error('orden_compra_id', "La orden {$o->codigo} ya está ".($o->estado === OrdenCompra::RECIBIDA ? 'recibida' : 'anulada').'.');
        }
        if ($o->tercero_id !== $compra->tercero_id) {
            $this->error('orden_compra_id', "La orden {$o->codigo} es de otro proveedor.");
        }
        $o->update(['estado' => OrdenCompra::RECIBIDA, 'compra_id' => $compra->id]);
    }

    private function error(string $campo, string $mensaje): never
    {
        throw ValidationException::withMessages([$campo => $mensaje]);
    }
}
