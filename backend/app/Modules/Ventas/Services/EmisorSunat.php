<?php

namespace App\Modules\Ventas\Services;

use App\Integrations\SunatApi\Resources\ComprobanteApi;
use App\Integrations\SunatApi\ResultadoApi;
use App\Integrations\SunatApi\SunatApiFactory;
use App\Integrations\SunatApi\SunatApiResponse;
use App\Models\Comprobante;

/** Lleva un comprobante a la API y trae su estado. Se puede repetir sin riesgo de duplicar. */
final class EmisorSunat
{
    public function __construct(private readonly SunatApiFactory $factory) {}

    public function api(): ComprobanteApi
    {
        return new ComprobanteApi($this->factory->actual());
    }

    /** @return bool true si hay que volver a intentarlo o consultarlo más tarde */
    public function procesar(Comprobante $c): bool
    {
        if (! in_array($c->sunat_estado, [Comprobante::POR_ENVIAR, Comprobante::ENVIADO, Comprobante::PENDIENTE], true)) {
            return false;
        }
        $api = $this->api();
        if ($c->api_id === null && ! $this->registrar($api, $c)) {
            return $c->sunat_estado === Comprobante::POR_ENVIAR;
        }
        if ($c->wasChanged('api_id')) {
            return $this->sinRespuesta($c); // recién creado: su estado se consulta después
        }

        $r = $api->ver($c);
        if ($r->ok()) {
            $this->guardar($c, $r->datos ?? []);
        }

        return $this->sinRespuesta($c);
    }

    /** Una diferida espera al usuario y una de resumen, a su resumen; una individual pendiente aún espera a SUNAT. */
    private function sinRespuesta(Comprobante $c): bool
    {
        return $c->sunat_estado === Comprobante::ENVIADO
            || ($c->sunat_estado === Comprobante::PENDIENTE && $c->envio_modo === 'individual');
    }

    /** Envía a SUNAT uno que quedó pendiente en la API (envío diferido) o que fue rechazado. */
    public function enviar(Comprobante $c): SunatApiResponse
    {
        $r = $this->api()->enviar($c);
        if ($r->ok()) {
            $c->update(['sunat_estado' => Comprobante::ENVIADO, 'envio_error' => null]);
        }

        return $r;
    }

    /** Crea el comprobante en la API, o adopta el que ya exista con el mismo número. */
    private function registrar(ComprobanteApi $api, Comprobante $c): bool
    {
        // Se busca siempre antes de crear: un intento anterior pudo llegar aunque se perdiera la respuesta.
        $b = $api->buscar($c);
        if (! $b->ok()) {
            return $this->fallo($c, $b);
        }
        $fila = $b->dato('datos.0');
        if (is_array($fila)) {
            return $this->adoptar($c, $fila);
        }

        $r = $api->crear($c, $this->payload($c));
        if (! $r->ok()) {
            return $this->fallo($c, $r);
        }
        if (! is_numeric($r->dato('id'))) {
            $c->update(['envio_error' => 'La API no informó el identificador; se buscará por su número.']);

            return false;
        }
        $this->guardar($c, $r->datos);

        return true;
    }

    /** @param array<string, mixed> $fila */
    private function adoptar(Comprobante $c, array $fila): bool
    {
        $mismo = (string) data_get($fila, 'cliente.num_doc') === $c->cliente_num_doc
            && abs((float) data_get($fila, 'totales.total') - (float) $c->total) < 0.011
            && is_numeric($fila['id'] ?? null);
        if (! $mismo) {
            $c->update(['sunat_estado' => Comprobante::ERROR,
                'envio_error' => "El número {$c->numero} ya existe en la API con otros datos. Sincronice las series, anule esta venta y emítala de nuevo."]);

            return false;
        }
        $this->guardar($c, $fila);

        return true;
    }

    private function fallo(Comprobante $c, SunatApiResponse $r): bool
    {
        // Solo un rechazo de los datos necesita intervención; credenciales, cupo o caídas se reintentan.
        $definitivo = in_array($r->resultado, [ResultadoApi::Validacion, ResultadoApi::Duplicado], true);
        $detalle = collect($r->errores ?? [])->flatten()->filter(fn ($m) => is_string($m))->implode(' ');
        $c->update([
            'sunat_estado' => $definitivo ? Comprobante::ERROR : Comprobante::POR_ENVIAR,
            'envio_error' => mb_substr(trim($r->mensajeError().' '.$detalle), 0, 500),
        ]);

        return false;
    }

    /** @param array<string, mixed> $datos formato comprobado en beta (plan §2.1.2) */
    private function guardar(Comprobante $c, array $datos): void
    {
        $estado = data_get($datos, 'sunat.estado');
        $total = data_get($datos, 'totales.total');
        $c->update([
            'api_id' => $c->api_id ?? (int) $datos['id'],
            'api_total' => is_numeric($total) ? $total : $c->api_total,
            // Un estado desconocido no se da por definitivo: se sigue consultando.
            'sunat_estado' => in_array($estado, [Comprobante::PENDIENTE, Comprobante::ENVIADO, Comprobante::ACEPTADO, Comprobante::RECHAZADO, Comprobante::ANULADO], true)
                ? $estado : ($c->envio_modo === 'resumen' && $c->resumen_id === null ? Comprobante::PENDIENTE : Comprobante::ENVIADO),
            'sunat_codigo' => data_get($datos, 'sunat.codigo'),
            'sunat_mensaje' => data_get($datos, 'sunat.descripcion'),
            'sunat_notas' => data_get($datos, 'sunat.notas') ?: null,
            'hash_cpe' => data_get($datos, 'sunat.hash_cpe'),
            'envio_error' => null,
        ]);
    }

    /** @return array<string, mixed> */
    private function payload(Comprobante $c): array
    {
        $lleno = fn (array $a) => array_filter($a, fn ($v) => $v !== null && $v !== '');
        $payload = [
            'serie' => $c->serie,
            'correlativo' => $c->correlativo,
            'fecha_emision' => $c->fecha_emision->toDateString(),
            'fecha_vencimiento' => $c->fecha_vencimiento?->toDateString(),
            'tipo_moneda' => $c->moneda,
            'forma_pago' => $c->forma_pago === 'credito' ? 'Credito' : 'Contado',
            'cliente' => $lleno([
                'tipo_doc' => $c->cliente_tipo_doc, 'num_doc' => $c->cliente_num_doc,
                'razon_social' => $c->cliente_nombre, 'direccion' => $c->cliente_direccion,
            ]),
            'items' => $c->items->map(fn ($i) => $lleno([
                'codigo' => $i->codigo, 'cod_producto_sunat' => $i->cod_producto_sunat, 'descripcion' => $i->descripcion,
                'unidad' => $i->unidad, 'cantidad' => (float) $i->cantidad, 'precio_unitario' => (float) $i->precio_unitario,
                'tip_afe_igv' => $i->tip_afe_igv, 'tip_sis_isc' => $i->tip_sis_isc,
                'porcentaje_isc' => $i->porcentaje_isc === null ? null : (float) $i->porcentaje_isc,
                'factor_icbper' => $i->factor_icbper === null ? null : (float) $i->factor_icbper,
                'descuentos' => (float) $i->descuento > 0 ? [['cod_tipo' => '00', 'monto' => (float) $i->descuento]] : null,
            ]))->all(),
        ];
        // En boletas la API decide el tipo de operación (0113 en el Nuevo RUS).
        if ($c->tipo_comprobante === Comprobante::FACTURA) {
            $payload['tipo_operacion'] = '0101';
        }
        if ($c->cuotas->isNotEmpty()) {
            $payload['cuotas'] = $c->cuotas->map(fn ($q) => ['monto' => (float) $q->monto, 'fecha_pago' => $q->fecha_pago->toDateString()])->all();
        }
        if ($d = $c->detraccion) {
            $payload['detraccion'] = [
                'tipo_operacion' => '1001', 'cod_bien' => $d['cod_bien'], 'cod_medio_pago' => '001', 'cta_banco' => $d['cta_banco'],
                'porcentaje' => (float) $d['porcentaje'], 'monto' => (float) $d['monto'],
            ];
        }
        if ($c->envio_modo === 'resumen') {
            $payload['solo_registro'] = true;
        }
        if ($c->envio_modo === 'diferido') {
            $payload['enviar_automatico'] = false;
        }

        return $lleno($payload);
    }
}
