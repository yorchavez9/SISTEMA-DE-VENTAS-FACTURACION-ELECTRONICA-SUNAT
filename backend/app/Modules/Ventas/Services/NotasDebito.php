<?php

namespace App\Modules\Ventas\Services;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Baja;
use App\Models\Comprobante;
use App\Models\Serie;
use App\Models\User;
use App\Modules\Saas\Support\LimitesPlan;
use App\Modules\Ventas\Jobs\EmitirComprobante;
use App\Modules\Ventas\Support\CalculadoraComprobante;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Notas de débito (08) sobre facturas y boletas aceptadas: intereses, aumentos de valor o penalidades.
 * No mueven stock. Son una deuda nueva del cliente, con su propio vencimiento, que se cobra en Cuentas por cobrar.
 */
final class NotasDebito
{
    /** Cat. 10. */
    public const MOTIVOS = [
        '01' => 'Intereses por mora',
        '02' => 'Aumento en el valor',
        '03' => 'Penalidades / otros conceptos',
    ];

    public function __construct(
        private readonly EmpresaContext $context,
        private readonly CalculadoraComprobante $calculadora,
        private readonly LimitesPlan $limites,
    ) {}

    /** @return array{serie: string|null, motivos: array<string, string>, afectaciones: list<string>} */
    public function opciones(int $comprobanteId): array
    {
        $c = Comprobante::query()->with('items')->findOrFail($comprobanteId);
        $this->exigirDebitable($c);

        return ['serie' => $this->serie($c)?->serie, 'motivos' => self::MOTIVOS, 'afectaciones' => $this->afectaciones($c)];
    }

    /** @param array{cod_motivo: string, des_motivo: string, descripcion: string, monto: string, tip_afe_igv?: string|null, fecha_vencimiento: string} $d */
    public function emitir(int $comprobanteId, array $d, User $user): Comprobante
    {
        $empresa = $this->context->require();
        $nota = DB::transaction(function () use ($comprobanteId, $d, $user, $empresa): Comprobante {
            $c = Comprobante::query()->with('items')->lockForUpdate()->findOrFail($comprobanteId);
            $this->exigirDebitable($c);
            $afectaciones = $this->afectaciones($c);
            $afectacion = $d['tip_afe_igv'] ?? (count($afectaciones) === 1 ? $afectaciones[0] : null);
            if (! in_array($afectacion, $afectaciones, true)) {
                $this->error('tip_afe_igv', 'Indique si el cargo es gravado, exonerado o inafecto, como alguno de los productos del comprobante.');
            }
            $lineas = [[
                'producto_id' => null, 'codigo' => 'ND'.$d['cod_motivo'], 'cod_producto_sunat' => null, 'descripcion' => $d['descripcion'],
                'unidad' => 'ZZ', 'cantidad' => '1', 'precio_unitario' => (string) $d['monto'], 'descuento' => '0', 'tip_afe_igv' => $afectacion,
                'tip_sis_isc' => null, 'porcentaje_isc' => null, 'factor_icbper' => null, 'afectado_item_id' => null,
            ]];
            $calculo = $this->calculadora->calcular($lineas, $c->tasa_igv);

            $this->limites->exigirComprobante($empresa);
            $id = $this->serie($c)?->id ?? $this->error('cod_motivo', 'La sucursal no tiene una serie de nota de débito '
                .($c->tipo_comprobante === Comprobante::FACTURA ? 'para facturas (FD01)' : 'para boletas (BD01)').' activa y sincronizada con la API.');
            $serie = Serie::query()->lockForUpdate()->findOrFail($id);
            $serie->correlativo_actual++;
            $serie->saveQuietly();

            $nota = Comprobante::create([
                ...$c->only(['sucursal_id', 'almacen_id', 'moneda', 'tipo_cambio', 'tercero_id', 'cliente_tipo_doc', 'cliente_num_doc', 'cliente_nombre', 'cliente_direccion', 'tasa_igv']),
                ...array_intersect_key($calculo['totales'], array_flip(['gravadas', 'exoneradas', 'inafectas', 'exportacion', 'descuentos', 'isc', 'igv', 'icbper', 'total'])),
                'tipo_comprobante' => Comprobante::NOTA_DEBITO, 'afectado_id' => $c->id, 'cod_motivo' => $d['cod_motivo'], 'des_motivo' => $d['des_motivo'],
                'forma_pago' => 'credito', 'fecha_vencimiento' => $d['fecha_vencimiento'],
                'serie_id' => $serie->id, 'serie' => $serie->serie, 'correlativo' => $serie->correlativo_actual,
                'numero' => "{$serie->serie}-{$serie->correlativo_actual}", 'fecha_emision' => today()->toDateString(),
                'envio_modo' => $empresa->envio_diferido ? 'diferido' : 'individual', 'user_id' => $user->id,
            ]);
            $nota->items()->createMany(array_map(fn (array $l, array $x) => [...$l, ...$x], $lineas, $calculo['lineas']));
            // La cuota es solo para Cuentas por cobrar: no se envía a SUNAT.
            $nota->cuotas()->create(['numero' => 1, 'monto' => $calculo['totales']['total'], 'fecha_pago' => $d['fecha_vencimiento']]);
            activity('ventas')->performedOn($nota)->withProperties(['motivo' => $d['des_motivo'], 'total' => $calculo['totales']['total']])
                ->log("Nota de débito {$nota->numero} sobre {$c->numero}");

            return $nota;
        }, 3);
        rescue(fn () => Bus::dispatch(new EmitirComprobante($empresa->id, $nota->id)));

        return $nota->refresh();
    }

    private function exigirDebitable(Comprobante $c): void
    {
        abort_unless(in_array($c->tipo_comprobante, [Comprobante::FACTURA, Comprobante::BOLETA], true) && $c->estado === 'emitido'
            && $c->sunat_estado === Comprobante::ACEPTADO, 422, 'La nota de débito solo se emite sobre una factura o boleta aceptada por SUNAT.');
        abort_if($c->bajas()->whereIn('estado', Baja::EN_CURSO)->exists(), 422, 'Este comprobante tiene una baja en proceso.');
        abort_if($this->afectaciones($c) === [], 422, 'La nota de débito solo cubre ventas gravadas, exoneradas o inafectas: este comprobante no tiene ninguna.');
        abort_if($c->tercero_id === null, 422, 'La nota de débito queda por cobrar al cliente: el comprobante debe tener un cliente registrado.');
    }

    /** @return list<string> afectaciones de IGV de los productos del comprobante (sin exportación ni gratuitas) */
    private function afectaciones(Comprobante $c): array
    {
        return $c->items->pluck('tip_afe_igv')->filter(fn (string $t) => in_array($t, ['10', '20', '30'], true))->unique()->sort()->values()->all();
    }

    private function serie(Comprobante $c): ?Serie
    {
        return Serie::query()->where('sucursal_id', $c->sucursal_id)->where('tipo_comprobante', Comprobante::NOTA_DEBITO)
            ->where('serie', 'like', ($c->tipo_comprobante === Comprobante::FACTURA ? 'F' : 'B').'%')
            ->where('activo', true)->whereNotNull('api_serie_id')->orderBy('id')->first();
    }

    private function error(string $campo, string $mensaje): never
    {
        throw ValidationException::withMessages([$campo => $mensaje]);
    }
}
