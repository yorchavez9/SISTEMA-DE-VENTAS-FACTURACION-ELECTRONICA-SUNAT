<?php

namespace App\Modules\Compras\Services;

use App\Core\Tenancy\EmpresaContext;
use App\Integrations\SunatApi\Resources\LiquidacionApi;
use App\Integrations\SunatApi\ResultadoApi;
use App\Models\EmpresaIntegracion;
use App\Models\LiquidacionCompra;
use App\Models\LiquidacionCompraItem;
use App\Models\Producto;
use App\Models\Serie;
use App\Models\Tercero;
use App\Models\User;
use App\Modules\Caja\Services\Tesoreria;
use App\Modules\Compras\Jobs\ProcesarLiquidacion;
use App\Modules\Inventario\Services\Kardex;
use App\Modules\Organizacion\Support\AlmacenesPermitidos;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Compra a un vendedor sin RUC con liquidación de compra (tipo 04): ingresa el stock y la envía a la API.
 * El IGV retenido es crédito fiscal, así que el costo es el valor sin IGV. Los importes finales (IGV,
 * retención de renta y neto a pagar) son los que devuelve la API.
 */
final class RegistrarLiquidacion
{
    private const TASA_IGV = '0.18';

    public function __construct(private readonly EmpresaContext $context, private readonly Kardex $kardex) {}

    /** @param array<string, mixed> $d validados por LiquidacionController */
    public function crear(array $d, User $user): LiquidacionCompra
    {
        abort_unless(EmpresaIntegracion::query()->first()?->estaVerificada(), 422, 'Conecte la API de facturación en Configuración > Facturación electrónica.');
        abort_if($this->context->require()->tax_regime === 'rus', 422, 'Una empresa del Nuevo RUS no emite liquidaciones de compra.');
        app(AlmacenesPermitidos::class)->exigir($user, (int) $d['almacen_id']);
        $serie = Serie::query()->whereKey($d['serie_id'])->where('tipo_comprobante', LiquidacionCompra::TIPO)->where('activo', true)->whereNotNull('api_serie_id')->first()
            ?? $this->error('serie_id', 'Elija una serie de liquidación de compra activa y sincronizada con la API.');

        $vendedor = Tercero::findOrFail($d['tercero_id']);
        if (! in_array($vendedor->tipo_doc, [Tercero::DNI, Tercero::CARNET_EXTRANJERIA], true)) {
            $this->error('tercero_id', 'La liquidación de compra es para un vendedor sin RUC, identificado con DNI o carné de extranjería.');
        }
        if (! $vendedor->direccion || ! preg_match('/^\d{6}$/', (string) $vendedor->ubigeo)) {
            $this->error('tercero_id', "Complete la dirección y el ubigeo de {$vendedor->razon_social} en su ficha.");
        }

        $productos = Producto::query()->findMany(array_column($d['items'], 'producto_id'))->keyBy('id');
        $items = array_map(function (array $i) use ($productos): array {
            $p = $productos[$i['producto_id']];
            if ($p->tip_afe_igv !== '10') {
                $this->error('items', "{$p->nombre}: la liquidación de compra lleva productos gravados con IGV.");
            }
            $valor = BigDecimal::of((string) $i['cantidad'])->multipliedBy((string) $i['valor_unitario'])->toScale(2, RoundingMode::HalfUp);

            return [
                'producto_id' => $p->id, 'descripcion' => $p->nombre, 'unidad' => $p->unidad, 'cod_producto_sunat' => $p->cod_producto_sunat,
                'cantidad' => (string) $i['cantidad'], 'valor_unitario' => (string) $i['valor_unitario'],
                'valor' => (string) $valor, 'igv' => (string) $valor->multipliedBy(self::TASA_IGV)->toScale(2, RoundingMode::HalfUp),
            ];
        }, $d['items']);
        $suma = fn (string $k) => array_reduce($items, fn (BigDecimal $s, array $i) => $s->plus($i[$k]), BigDecimal::zero()->toScale(2));

        $l = DB::transaction(function () use ($d, $user, $serie, $vendedor, $items, $suma, $productos): LiquidacionCompra {
            $l = LiquidacionCompra::create([
                'serie_id' => $serie->id, 'serie' => $serie->serie, 'fecha_emision' => now('America/Lima')->toDateString(), 'almacen_id' => $d['almacen_id'],
                'tercero_id' => $vendedor->id, 'vendedor_tipo_doc' => $vendedor->tipo_doc, 'vendedor_num_doc' => $vendedor->num_doc,
                'vendedor_nombre' => $vendedor->razon_social, 'vendedor_direccion' => $vendedor->direccion, 'vendedor_ubigeo' => $vendedor->ubigeo,
                'lugar_direccion' => $d['lugar_direccion'], 'lugar_ubigeo' => $d['lugar_ubigeo'],
                'gravadas' => (string) $suma('valor'), 'igv' => (string) $suma('igv'), 'total' => (string) $suma('valor')->plus($suma('igv')),
                'observacion' => $d['observacion'] ?? null, 'sunat_estado' => LiquidacionCompra::POR_ENVIAR, 'user_id' => $user->id,
            ]);
            $l->items()->createMany($items);
            $bienes = array_filter($items, fn (array $i) => $productos[$i['producto_id']]->tipo === 'bien');
            $stocks = $this->kardex->bloquear(array_values(array_map(fn (array $i) => [$l->almacen_id, $i['producto_id']], $bienes)));
            foreach ($bienes as $i) {
                $this->kardex->mover($stocks["{$l->almacen_id}-{$i['producto_id']}"], BigDecimal::of($i['cantidad']), 'compra', $l, $user->id, BigDecimal::of($i['valor_unitario']));
            }
            activity('compras')->performedOn($l)->withProperties($l->only(['vendedor_num_doc', 'total']))->log("Liquidación de compra {$l->serie} a {$l->vendedor_nombre}");

            return $l;
        }, 3);
        ProcesarLiquidacion::dispatch($l->empresa_id, $l->id);

        return $l->refresh();
    }

    /** Paga al vendedor el neto que calculó la API (valor menos renta retenida), con un egreso de caja. */
    public function pagar(int $id, string $metodo, ?string $referencia, User $user): LiquidacionCompra
    {
        return DB::transaction(function () use ($id, $metodo, $referencia, $user): LiquidacionCompra {
            $l = LiquidacionCompra::query()->lockForUpdate()->findOrFail($id);
            abort_unless($l->sunat_estado === LiquidacionCompra::ACEPTADO && $l->neto !== null, 422, 'Se paga una liquidación aceptada por SUNAT.');
            abort_if($l->pagos()->exists(), 422, "La liquidación {$l->numero} ya está pagada.");
            app(Tesoreria::class)->pagarLiquidacion($l, $metodo, $referencia, $user);
            activity('compras')->performedOn($l)->withProperties(['metodo' => $metodo, 'monto' => $l->neto])->log("Pago de liquidación {$l->numero} al vendedor");

            return $l;
        }, 3);
    }

    /**
     * Pide a SUNAT la reversión (RR) de una liquidación aceptada y sin pagos. La mercadería sale antes de pedirla, para
     * no quedar con stock negativo; si la API no la registra, vuelve.
     */
    public function revertir(int $id, string $causal, string $motivo, User $user, LiquidacionApi $api): LiquidacionCompra
    {
        $l = DB::transaction(function () use ($id, $causal, $motivo, $user): LiquidacionCompra {
            $l = LiquidacionCompra::query()->with('items.producto')->lockForUpdate()->findOrFail($id);
            abort_unless($l->sunat_estado === LiquidacionCompra::ACEPTADO, 422, 'Solo se revierte una liquidación aceptada por SUNAT.');
            abort_if($l->pagos()->exists(), 422, 'No se puede revertir: ya se pagó al vendedor.');
            $this->mover($l, false, $user->id, 'No se puede revertir');
            $l->update(['sunat_estado' => LiquidacionCompra::ANULANDO, 'reversion_causal' => $causal, 'reversion_motivo' => $motivo, 'envio_error' => null]);

            return $l;
        }, 3);

        $r = $api->revertir($l, $causal, $motivo);
        if ($r->ok()) {
            $l->update(['reversion_ticket' => is_string($r->dato('identifier')) ? mb_substr($r->dato('identifier'), 0, 40) : null]);
            activity('compras')->performedOn($l)->withProperties(['causal' => $causal, 'motivo' => $motivo])->log("Reversión de liquidación {$l->numero} pedida");
            ProcesarLiquidacion::dispatch($l->empresa_id, $l->id);
        } elseif (in_array($r->resultado, [ResultadoApi::Validacion, ResultadoApi::Duplicado], true)) {
            // La API no la registró (por ejemplo, fuera de plazo): sigue vigente.
            $this->reponer($l, mb_substr(trim($r->mensajeError().' '.collect($r->errores ?? [])->flatten()->filter(fn ($m) => is_string($m))->implode(' ')), 0, 500));
            abort(422, $l->envio_error);
        }
        // Sin respuesta clara (caída, tiempo agotado): queda «anulando» y la consulta del detalle dirá si llegó.

        return $l->refresh();
    }

    /** La reversión no se registró: la liquidación vuelve a estar vigente y la mercadería, en el almacén. */
    public function reponer(LiquidacionCompra $l, string $motivo): void
    {
        DB::transaction(function () use ($l, $motivo): void {
            $l = LiquidacionCompra::query()->with('items.producto')->lockForUpdate()->findOrFail($l->id);
            if ($l->sunat_estado !== LiquidacionCompra::ANULANDO) {
                return;
            }
            $this->mover($l, true, null, '');
            $l->update(['sunat_estado' => LiquidacionCompra::ACEPTADO, 'envio_error' => $motivo, 'reversion_ticket' => null]);
            activity('compras')->performedOn($l)->log("Reversión de liquidación {$l->numero} no registrada: {$motivo}");
        }, 3);
        $l->refresh();
    }

    /** Ingresa (true) o retira (false) del almacén los bienes de la liquidación, al costo con que entraron. */
    private function mover(LiquidacionCompra $l, bool $entra, ?int $userId, string $error): void
    {
        $bienes = $l->items->filter(fn (LiquidacionCompraItem $i) => $i->producto->tipo === 'bien');
        $stocks = $this->kardex->bloquear($bienes->map(fn (LiquidacionCompraItem $i) => [$l->almacen_id, $i->producto_id])->values()->all());
        foreach ($bienes as $i) {
            $stock = $stocks["{$l->almacen_id}-{$i->producto_id}"];
            abort_if(! $entra && BigDecimal::of($stock->cantidad)->isLessThan($i->cantidad), 422,
                "{$error}: de {$i->descripcion} solo quedan ".Kardex::legible($stock->cantidad).' en el almacén.');
            $cantidad = BigDecimal::of($i->cantidad);
            $this->kardex->mover($stock, $entra ? $cantidad : $cantidad->negated(), $entra ? 'compra' : 'anulacion_compra', $l, $userId, BigDecimal::of($i->valor_unitario));
        }
    }

    /** Deja sin efecto una liquidación que SUNAT nunca aceptó y retira del almacén lo que ingresó. */
    public function descartar(int $id, User $user): LiquidacionCompra
    {
        return DB::transaction(function () use ($id, $user): LiquidacionCompra {
            $l = LiquidacionCompra::query()->with('items.producto')->lockForUpdate()->findOrFail($id);
            abort_unless($l->descartable(), 422, 'Solo se descarta una liquidación que no llegó a la API o que SUNAT rechazó.');
            $this->mover($l, false, $user->id, 'No se puede descartar');
            $l->update(['sunat_estado' => LiquidacionCompra::DESCARTADO]);
            activity('compras')->performedOn($l)->log("Liquidación de compra {$l->numero} descartada");

            return $l;
        }, 3);
    }

    private function error(string $campo, string $mensaje): never
    {
        throw ValidationException::withMessages([$campo => $mensaje]);
    }
}
