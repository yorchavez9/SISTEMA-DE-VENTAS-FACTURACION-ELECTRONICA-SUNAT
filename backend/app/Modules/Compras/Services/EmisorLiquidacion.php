<?php

namespace App\Modules\Compras\Services;

use App\Integrations\SunatApi\Resources\LiquidacionApi;
use App\Integrations\SunatApi\ResultadoApi;
use App\Integrations\SunatApi\SunatApiFactory;
use App\Integrations\SunatApi\SunatApiResponse;
use App\Models\LiquidacionCompra;
use App\Models\LiquidacionCompraItem;
use App\Models\Serie;

/**
 * Lleva la liquidación a la API (POST /liquidaciones-compra) y consulta su estado SUNAT con GET /{id}.
 * La API asigna el número y calcula IGV, retención de renta y neto; si se perdió la respuesta de un envío,
 * se busca antes de volver a crearla.
 */
final class EmisorLiquidacion
{
    public function __construct(private readonly SunatApiFactory $factory, private readonly RegistrarLiquidacion $liquidaciones) {}

    public function api(): LiquidacionApi
    {
        return new LiquidacionApi($this->factory->actual());
    }

    /** @return bool true si hay que consultarla o reintentarla más tarde */
    public function procesar(LiquidacionCompra $l): bool
    {
        if (! in_array($l->sunat_estado, LiquidacionCompra::EN_CURSO, true)) {
            return false;
        }
        $api = $this->api();
        if ($l->api_id === null) {
            if ($l->enviado_at !== null && ! $this->recuperar($api, $l)) {
                return $l->sunat_estado === LiquidacionCompra::POR_ENVIAR;
            }
            if ($l->api_id === null) {
                $l->update(['enviado_at' => now()]);
                $r = $api->crear($l, $this->payload($l));
                if (! $r->ok()) {
                    return $this->fallo($l, $r);
                }
                $this->guardar($l, $r->datos ?? []);

                return $l->sunat_estado === LiquidacionCompra::ENVIADO;
            }
        }

        $r = $api->ver($l);
        if ($r->ok()) {
            $this->guardar($l, $r->datos ?? []);
        }

        return $l->sunat_estado === LiquidacionCompra::ENVIADO;
    }

    /**
     * Como el ejemplo «Crear liquidación de compra» de la colección. `tipo_operacion`, `tipo_domicilio` y `lugar.tipo`
     * llevan los valores de ese ejemplo (0501 y 01).
     *
     * @return array<string, mixed>
     */
    public function payload(LiquidacionCompra $l): array
    {
        return [
            'serie' => $l->serie,
            'fecha_emision' => $l->fecha_emision->toDateString(),
            'tipo_operacion' => '0501',
            'vendedor' => [
                'tipo_doc' => $l->vendedor_tipo_doc, 'num_doc' => $l->vendedor_num_doc, 'nombre' => $l->vendedor_nombre,
                'direccion' => $l->vendedor_direccion, 'ubigeo' => $l->vendedor_ubigeo, 'tipo_domicilio' => '01',
            ],
            'lugar' => ['direccion' => $l->lugar_direccion, 'ubigeo' => $l->lugar_ubigeo, 'tipo' => '01'],
            'items' => $l->items->map(fn (LiquidacionCompraItem $i) => array_filter([
                'descripcion' => $i->descripcion, 'cantidad' => (float) $i->cantidad, 'valor_unitario' => (float) $i->valor_unitario,
                'unidad' => $i->unidad, 'cod_producto_sunat' => $i->cod_producto_sunat, 'tip_afe_igv' => '10',
            ], fn ($v) => $v !== null))->all(),
        ];
    }

    /** Un envío anterior quedó sin respuesta: la adopta si la API la tiene, o permite crearla si no. */
    private function recuperar(LiquidacionApi $api, LiquidacionCompra $l): bool
    {
        $r = $api->listar($l);
        if (! $r->ok()) {
            return $this->fallo($l, $r);
        }
        $lista = $r->dato('datos') ?? [];
        $adoptadas = LiquidacionCompra::query()->whereNotNull('api_id')->pluck('api_id')->all();
        $candidatas = collect(is_array($lista) ? $lista : [])
            ->filter(fn ($f) => is_array($f) && ($f['serie'] ?? null) === $l->serie && ! in_array((int) ($f['id'] ?? 0), $adoptadas, true))
            ->filter(fn ($f) => data_get($f, 'vendedor.num_doc') === $l->vendedor_num_doc)
            ->filter(fn ($f) => strtotime((string) ($f['creado_en'] ?? 'now')) >= $l->enviado_at->copy()->subMinutes(5)->getTimestamp());
        if ($candidatas->count() === 1) {
            $this->guardar($l, $candidatas->first());

            return true;
        }
        if ($candidatas->count() > 1) {
            $l->update(['sunat_estado' => LiquidacionCompra::ERROR,
                'envio_error' => 'Un envío anterior no tuvo respuesta y en la API hay varias liquidaciones posibles. Revíselas antes de reintentar.']);

            return false;
        }
        $l->update(['enviado_at' => null]);

        return true;
    }

    private function fallo(LiquidacionCompra $l, SunatApiResponse $res): bool
    {
        // Solo un rechazo de los datos necesita intervención; credenciales, cupo o caídas se reintentan.
        $definitivo = in_array($res->resultado, [ResultadoApi::Validacion, ResultadoApi::Duplicado], true);
        $detalle = collect($res->errores ?? [])->flatten()->filter(fn ($m) => is_string($m))->implode(' ');
        $l->update([
            'sunat_estado' => $definitivo ? LiquidacionCompra::ERROR : LiquidacionCompra::POR_ENVIAR,
            'enviado_at' => $definitivo && $l->api_id === null ? null : $l->enviado_at,
            'envio_error' => mb_substr(trim($res->mensajeError().' '.$detalle), 0, 500),
        ]);

        return ! $definitivo;
    }

    /**
     * Respuesta comprobada en beta: datos.{id, correlativo, totales.{gravadas, igv, porcentaje_renta, retencion_renta, neto_a_pagar},
     * sunat.{estado, codigo, descripcion}}.
     *
     * @param  array<string, mixed>  $d
     */
    private function guardar(LiquidacionCompra $l, array $d): void
    {
        if ($l->api_id === null && ! is_numeric($d['id'] ?? null)) {
            $l->update(['sunat_estado' => LiquidacionCompra::ERROR, 'envio_error' => 'La API no informó el identificador de la liquidación. Revísela en la API antes de reintentar.']);

            return;
        }
        $estado = data_get($d, 'sunat.estado');
        $codigo = data_get($d, 'sunat.codigo');
        $mensaje = data_get($d, 'sunat.descripcion');
        $t = is_array($d['totales'] ?? null) ? $d['totales'] : [];
        $monto = fn (string $k, ?string $actual) => is_numeric($t[$k] ?? null) ? number_format((float) $t[$k], 2, '.', '') : $actual;
        $nuevo = match ($estado) {
            LiquidacionCompra::ACEPTADO, LiquidacionCompra::RECHAZADO, LiquidacionCompra::ANULADO => $estado,
            'anulacion_en_proceso' => LiquidacionCompra::ANULANDO,
            default => LiquidacionCompra::ENVIADO, // un estado desconocido no se da por definitivo: se sigue consultando
        };
        // Con la reversión pedida la mercadería ya salió: solo «anulado» la cierra y solo «aceptado» la devuelve.
        if ($l->sunat_estado === LiquidacionCompra::ANULANDO && ! in_array($nuevo, [LiquidacionCompra::ACEPTADO, LiquidacionCompra::ANULADO], true)) {
            $nuevo = LiquidacionCompra::ANULANDO;
        }
        if ($l->sunat_estado === LiquidacionCompra::ANULANDO && $nuevo === LiquidacionCompra::ACEPTADO) {
            // SUNAT no tomó la reversión (o nunca llegó): sigue vigente y la mercadería vuelve al almacén.
            $this->liquidaciones->reponer($l, 'SUNAT no registró la reversión: la liquidación sigue vigente.');

            return;
        }
        $l->update([
            'api_id' => $l->api_id ?? (int) $d['id'],
            'correlativo' => is_numeric($d['correlativo'] ?? null) ? (int) $d['correlativo'] : $l->correlativo,
            'sunat_estado' => $nuevo,
            'sunat_codigo' => is_scalar($codigo) ? mb_substr((string) $codigo, 0, 10) : $l->sunat_codigo,
            'sunat_mensaje' => is_string($mensaje) ? mb_substr($mensaje, 0, 500) : $l->sunat_mensaje,
            // Los montos que valen son los de la API: ella calcula IGV y retenciones.
            'gravadas' => $monto('gravadas', $l->gravadas), 'igv' => $monto('igv', $l->igv), 'total' => $monto('sub_total', $l->total),
            'porcentaje_renta' => $monto('porcentaje_renta', $l->porcentaje_renta), 'renta' => $monto('retencion_renta', $l->renta),
            'neto' => $monto('neto_a_pagar', $l->neto),
            'envio_error' => null,
        ]);
        if ($l->correlativo !== null) {
            Serie::query()->whereKey($l->serie_id)->where('correlativo_actual', '<', $l->correlativo)->update(['correlativo_actual' => $l->correlativo]);
        }
    }
}
