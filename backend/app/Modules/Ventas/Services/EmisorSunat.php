<?php

namespace App\Modules\Ventas\Services;

use App\Integrations\SunatApi\Exceptions\ApiFacturacionException;
use App\Integrations\SunatApi\Resources\ComprobanteApi;
use App\Integrations\SunatApi\ResultadoApi;
use App\Integrations\SunatApi\SunatApiFactory;
use App\Integrations\SunatApi\SunatApiResponse;
use App\Models\Comprobante;
use Illuminate\Support\Facades\DB;

/** Lleva un comprobante a la API y trae su estado. Se puede repetir sin riesgo de duplicar. */
final class EmisorSunat
{
    public function __construct(private readonly SunatApiFactory $factory, private readonly NotasCredito $notas) {}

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

        if ($c->sunat_estado === Comprobante::POR_ENVIAR) {
            return $this->corregir($api, $c); // ya existe en la API: se corrigió aquí después de un rechazo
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
        } else {
            $c->update(['envio_error' => mb_substr($r->mensajeError(), 0, 500)]);
        }

        return $r;
    }

    /** Saca de la API uno que SUNAT no aceptó, para poder anularlo aquí. Falla si allí ya sigue su curso. */
    public function retirar(Comprobante $c): void
    {
        $api = $this->api();
        $boleta = $c->tipo_comprobante === Comprobante::BOLETA;
        $v = $api->ver($c);
        if ($boleta && $v->resultado === ResultadoApi::NoEncontrado) {
            return; // un intento anterior ya la eliminó
        }
        $estado = ApiFacturacionException::exigir($v)->dato('sunat.estado');
        abort_unless($estado === Comprobante::RECHAZADO || ($boleta && $estado === Comprobante::PENDIENTE), 422,
            "No se puede anular: en la API figura como {$estado}. Actualice su estado.");
        if ($boleta) {
            ApiFacturacionException::exigir($api->eliminar($c));
        }
    }

    /** @return bool true si hay que volver a intentarlo o consultarlo más tarde */
    private function corregir(ComprobanteApi $api, Comprobante $c): bool
    {
        $v = $api->ver($c);
        if (! $v->ok()) {
            $this->fallo($c, $v);

            return $c->sunat_estado === Comprobante::POR_ENVIAR;
        }
        if (in_array($v->dato('sunat.estado'), [Comprobante::ENVIADO, Comprobante::ACEPTADO], true)) {
            // Una corrección anterior llegó aunque se perdiera la respuesta.
            if ($this->coincide($c, $v->datos)) {
                $this->guardar($c, $v->datos);

                return $this->sinRespuesta($c);
            }
            $c->update(['sunat_estado' => Comprobante::ERROR, 'envio_error' => 'En la API ya está enviado o aceptado con otros datos: no se puede corregir.']);

            return false;
        }

        $payload = array_diff_key($this->payload($c), array_flip(['serie', 'correlativo', 'fecha_emision', 'solo_registro', 'enviar_automatico']));
        $r = $api->corregir($c, $payload);
        if (! $r->ok()) {
            $this->fallo($c, $r);

            return $c->sunat_estado === Comprobante::POR_ENVIAR;
        }
        $c->update(['sunat_estado' => Comprobante::ENVIADO, 'envio_error' => null]);

        return true;
    }

    /** @param array<string, mixed> $fila */
    private function coincide(Comprobante $c, array $fila): bool
    {
        return (string) data_get($fila, 'cliente.num_doc') === $c->cliente_num_doc
            && abs((float) data_get($fila, 'totales.total') - (float) $c->total) < 0.011;
    }

    /** Crea el comprobante en la API, o adopta el que ya exista con el mismo número. */
    private function registrar(ComprobanteApi $api, Comprobante $c): bool
    {
        // Se busca siempre antes de crear: un intento anterior pudo llegar aunque se perdiera la respuesta.
        $b = $api->buscar($c);
        if (! $b->ok()) {
            return $this->fallo($c, $b);
        }
        // En notas de crédito no está documentado el filtro por correlativo: se comprueba aquí.
        $fila = collect($b->dato('datos'))->first(fn ($f) => (int) ($f['correlativo'] ?? 0) === $c->correlativo);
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
        if (! $this->coincide($c, $fila) || ! is_numeric($fila['id'] ?? null)) {
            $c->update(['sunat_estado' => Comprobante::ERROR,
                'envio_error' => "El número {$c->numero} ya existe en la API con otros datos. Sincronice las series, anule esta venta y emítala de nuevo."]);

            return false;
        }
        $this->guardar($c, $fila);

        return true;
    }

    private function fallo(Comprobante $c, SunatApiResponse $r): bool
    {
        // Solo un rechazo de los datos es definitivo; con credenciales, cupo o caídas la venta queda por enviar
        // (el cupo agotado no se reintenta solo: se envía desde el Monitor tras mejorar el plan).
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
        $cambios = [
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
        ];
        DB::transaction(function () use ($c, $cambios): void {
            $c->update($cambios);
            if ($c->tipo_comprobante === Comprobante::NOTA_CREDITO && $c->sunat_estado === Comprobante::ACEPTADO) {
                $this->notas->devolverStock($c);
            }
        });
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
        $nota = in_array($c->tipo_comprobante, [Comprobante::NOTA_CREDITO, Comprobante::NOTA_DEBITO], true);
        if ($nota) {
            $a = $c->afectado;
            unset($payload['fecha_vencimiento']);
            unset($payload['forma_pago']);
            $payload += [
                'doc_afectado_tipo' => $a->tipo_comprobante, 'doc_afectado_serie' => $a->serie, 'doc_afectado_correlativo' => (string) $a->correlativo,
                'cod_motivo' => $c->cod_motivo, 'des_motivo' => $c->des_motivo,
            ];
        }
        // En boletas la API decide el tipo de operación (0113 en el Nuevo RUS).
        if ($c->tipo_comprobante === Comprobante::FACTURA) {
            $payload['tipo_operacion'] = (float) $c->exportacion > 0 ? '0200' : '0101';
        }
        // La cuota de una nota de débito es solo para Cuentas por cobrar.
        if (! $nota && $c->cuotas->isNotEmpty()) {
            $payload['cuotas'] = $c->cuotas->map(fn ($q) => ['monto' => (float) $q->monto, 'fecha_pago' => $q->fecha_pago->toDateString()])->all();
        }
        if ($d = $c->detraccion) {
            $payload['detraccion'] = [
                'tipo_operacion' => '1001', 'cod_bien' => $d['cod_bien'], 'cod_medio_pago' => '001', 'cta_banco' => $d['cta_banco'],
                'porcentaje' => (float) $d['porcentaje'], 'monto' => (float) $d['monto'],
            ];
        }
        // Al crédito la percepción no va en la factura: se emite un comprobante 40 con cada cobro.
        if (($p = $c->percepcion) && ! ($p['en_cobro'] ?? false)) {
            $payload['percepcion'] = [
                'tipo_operacion' => '2001', 'cod_regimen' => $p['cod_regimen'], 'porcentaje' => (float) $p['porcentaje'], 'base' => (float) $p['base'], 'monto' => (float) $p['monto'],
            ];
        }
        if ($c->anticiposAplicados->isNotEmpty()) {
            $payload['anticipos'] = $c->anticiposAplicados->load('anticipo:id,tipo_comprobante,serie,correlativo')->map(fn ($x) => [
                'tipo_doc' => Anticipos::tipoDocumento($x->anticipo), 'serie' => $x->anticipo->serie, 'correlativo' => (string) $x->anticipo->correlativo, 'monto' => (float) $x->monto,
            ])->all();
        }
        // Como el ejemplo «Factura + Guía de Remisión».
        $guias = $c->tipo_comprobante === Comprobante::FACTURA ? $c->guias()->where('en_factura', true)->get() : collect();
        if ($guias->isNotEmpty()) {
            $payload['guias'] = $guias->map(fn ($g) => ['tipo_doc' => '09', 'nro_doc' => $g->numero])->all();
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
