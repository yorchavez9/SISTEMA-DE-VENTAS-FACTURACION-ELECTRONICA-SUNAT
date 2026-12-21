<?php

namespace App\Modules\Ventas\Services;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Comprobante;
use App\Models\EmpresaIntegracion;
use App\Models\MovimientoInventario;
use App\Models\Serie;
use App\Models\User;
use App\Modules\Inventario\Services\Kardex;
use App\Modules\Saas\Support\LimitesPlan;
use App\Modules\Ventas\Jobs\EmitirComprobante;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Guarda la venta (número, importes y salida de stock) en una transacción; el envío a SUNAT va después, en cola. */
final class RegistrarVenta
{
    public function __construct(
        private readonly EmpresaContext $context,
        private readonly PreparadorVenta $preparador,
        private readonly Kardex $kardex,
        private readonly LimitesPlan $limites,
    ) {}

    /** @param array<string, mixed> $entrada */
    public function emitir(array $entrada, User $user): Comprobante
    {
        $empresa = $this->context->require();
        $venta = $this->preparador->preparar($entrada, $user);
        abort_unless((bool) EmpresaIntegracion::query()->first()?->estaVerificada(), 422,
            'Conecte la API de facturación en Configuración > Facturación electrónica antes de emitir.');
        if ($venta['serie']->api_serie_id === null) {
            throw ValidationException::withMessages(['serie_id' => 'La serie no está sincronizada con la API. Sincronícela en Sucursales y series.']);
        }

        $comprobante = DB::transaction(function () use ($empresa, $venta, $user): Comprobante {
            $this->limites->exigirComprobante($empresa);
            // El bloqueo de la serie garantiza números consecutivos y sin repetir.
            $serie = Serie::query()->lockForUpdate()->findOrFail($venta['serie']->id);
            $serie->correlativo_actual++;
            $serie->saveQuietly();

            $c = Comprobante::create([
                ...$venta['cabecera'],
                'serie_id' => $serie->id, 'serie' => $serie->serie, 'correlativo' => $serie->correlativo_actual,
                'numero' => "{$serie->serie}-{$serie->correlativo_actual}", 'fecha_emision' => today()->toDateString(),
                'user_id' => $user->id,
            ]);
            $c->items()->createMany($venta['items']);
            $c->cuotas()->createMany($venta['cuotas']);
            $this->descontarStock($c, $venta, $user);

            return $c;
        }, 3);

        // La venta ya está guardada: si la cola falla no se devuelve error (se repetiría la venta); lo retoma ventas:pendientes.
        rescue(fn () => Bus::dispatch(new EmitirComprobante($empresa->id, $comprobante->id)));

        return $comprobante->refresh();
    }

    /** Solo para comprobantes que la API nunca aceptó: SUNAT no los conoce. Devuelve el stock. */
    public function anular(int $id, User $user): Comprobante
    {
        return DB::transaction(function () use ($id, $user): Comprobante {
            $c = Comprobante::query()->lockForUpdate()->findOrFail($id);
            abort_unless($c->estado === 'emitido' && $c->sunat_estado === Comprobante::ERROR && $c->api_id === null, 422,
                'Solo se puede anular aquí un comprobante con error que no llegó a la API.');

            $salidas = $c->movimientos()->get();
            $stocks = $this->kardex->bloquear($salidas->map(fn (MovimientoInventario $m) => [$m->almacen_id, $m->producto_id])->all());
            foreach ($salidas as $m) {
                $this->kardex->mover($stocks["{$m->almacen_id}-{$m->producto_id}"], BigDecimal::of($m->cantidad), 'anulacion_venta', $c, $user->id,
                    $m->costo_unitario === null ? null : BigDecimal::of($m->costo_unitario));
            }
            $c->update(['estado' => 'anulado', 'sunat_estado' => Comprobante::ANULADO]);
            activity('ventas')->performedOn($c)->log("Anulación de {$c->numero} (no llegó a SUNAT)");

            return $c;
        }, 3);
    }

    /** @param array{items: list<array<string, mixed>>, controla_stock: list<bool>} $venta */
    private function descontarStock(Comprobante $c, array $venta, User $user): void
    {
        $items = array_filter($venta['items'], fn (int $i) => $venta['controla_stock'][$i], ARRAY_FILTER_USE_KEY);
        $stocks = $this->kardex->bloquear(array_values(array_map(fn (array $i) => [$c->almacen_id, $i['producto_id']], $items)));

        $errores = [];
        foreach ($items as $i => $item) {
            $hay = BigDecimal::of($stocks["{$c->almacen_id}-{$item['producto_id']}"]->cantidad);
            if ($hay->isLessThan($item['cantidad'])) {
                $errores["items.{$i}.cantidad"] = 'Stock insuficiente: hay '.Kardex::legible($hay).'.';
            }
        }
        if ($errores !== []) {
            throw ValidationException::withMessages($errores);
        }
        foreach ($items as $item) {
            $this->kardex->mover($stocks["{$c->almacen_id}-{$item['producto_id']}"], BigDecimal::of($item['cantidad'])->negated(), 'venta', $c, $user->id);
        }
    }
}
