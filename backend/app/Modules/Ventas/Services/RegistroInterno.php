<?php

namespace App\Modules\Ventas\Services;

use App\Integrations\SunatApi\Exceptions\IntegracionNoConfiguradaException;
use App\Integrations\SunatApi\Resources\DocumentoInternoApi;
use App\Integrations\SunatApi\ResultadoApi;
use App\Integrations\SunatApi\SunatApiFactory;
use App\Integrations\SunatApi\SunatApiResponse;
use App\Models\Comprobante;
use App\Models\Cotizacion;
use App\Models\CotizacionItem;
use App\Modules\Caja\Services\Tesoreria;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Registra cotizaciones y notas de venta en la API (documentos internos: no van a SUNAT). El documento ya está guardado
 * en el sistema; si la API falla no se interrumpe la venta: el motivo queda en el documento y se reintenta a mano.
 */
final class RegistroInterno
{
    public function __construct(private readonly SunatApiFactory $factory, private readonly Tesoreria $tesoreria) {}

    /** Crea o actualiza la cotización en la API y le pone el mismo estado. */
    public function cotizacion(Cotizacion $c): void
    {
        if (! $api = $this->api()) {
            return;
        }
        $c->loadMissing('items.producto');
        $nueva = $c->api_id === null;
        $r = $nueva ? $api->crear(DocumentoInternoApi::COTIZACIONES, $this->payloadCotizacion($c), $c)
            : $api->actualizar(DocumentoInternoApi::COTIZACIONES, $c->api_id, $this->payloadCotizacion($c), $c);
        if (! $this->guardarId($c, $r, 'api_id', 'api_error')) {
            return;
        }
        // Recién creada queda como borrador en la API; editada, vuelve al estado que tiene en el sistema.
        if (! $nueva || $c->estado !== 'borrador') {
            $this->estadoCotizacion($c);
        }
    }

    public function estadoCotizacion(Cotizacion $c): void
    {
        if ($c->api_id === null) {
            $this->cotizacion($c);

            return;
        }
        if ($api = $this->api()) {
            $r = $api->estadoCotizacion($c->api_id, $c->estado, $c);
            $c->update(['api_error' => $r->ok() ? null : $this->motivo($r)]);
        }
    }

    /** Registra la nota de venta (si aún no lo está) y deja sus pagos en la API iguales a lo cobrado en caja. */
    public function notaVenta(Comprobante $c): void
    {
        if (! $api = $this->api()) {
            return;
        }
        if ($c->nota_venta_api_id === null) {
            $r = $api->crear(DocumentoInternoApi::NOTAS_VENTA, $this->payloadNotaVenta($c->loadMissing('items')), $c);
            if (! $this->guardarId($c, $r, 'nota_venta_api_id', 'nota_venta_api_error')) {
                return;
            }
        }
        $this->pagos($api, $c);
    }

    /** Anota en la nota de venta de la API en qué comprobante se convirtió. */
    public function notaVentaConvertida(Comprobante $c, string $notaVenta): void
    {
        if ($c->nota_venta_api_id === null || ! $api = $this->api()) {
            return;
        }
        $r = $api->actualizar(DocumentoInternoApi::NOTAS_VENTA, $c->nota_venta_api_id, ['observacion' => "{$notaVenta} convertida en {$c->numero}"], $c);
        $c->update(['nota_venta_api_error' => $r->ok() ? null : $this->motivo($r)]);
    }

    /** @param 'a4'|'a5'|'ticket-80'|'ticket-58' $formato */
    public function pdf(Cotizacion|Comprobante $doc, string $formato): SunatApiResponse
    {
        $api = $this->api() ?? throw new IntegracionNoConfiguradaException;
        [$recurso, $id] = $doc instanceof Cotizacion ? [DocumentoInternoApi::COTIZACIONES, $doc->api_id] : [DocumentoInternoApi::NOTAS_VENTA, $doc->nota_venta_api_id];
        abort_if($id === null, 422, 'El documento todavía no está registrado en la API.');

        return $api->pdf($recurso, $id, $formato, $doc);
    }

    /**
     * Los pagos que el sistema registró en la API se reemplazan por lo cobrado hoy, neto por medio de pago: así un cobro,
     * una devolución o una anulación quedan reflejados sin llevar la cuenta de cada movimiento.
     */
    private function pagos(DocumentoInternoApi $api, Comprobante $c): void
    {
        $registrados = $c->nota_venta_api_pagos ?? [];
        foreach ($registrados as $i => $pagoId) {
            $r = $api->eliminarPago($c->nota_venta_api_id, $pagoId, $c);
            if (! $r->ok() && $r->resultado !== ResultadoApi::NoEncontrado) {
                $c->update(['nota_venta_api_pagos' => array_values(array_slice($registrados, $i)), 'nota_venta_api_error' => $this->motivo($r)]);

                return;
            }
        }

        $nuevos = [];
        $cobros = $c->cobros()->get();
        foreach ($this->tesoreria->cobrado($c) as $metodo => $soles) {
            if (! $soles->isPositive()) {
                continue;
            }
            $ultimo = $cobros->where('metodo', $metodo)->last();
            $r = $api->registrarPago($c->nota_venta_api_id, array_filter([
                'monto' => $c->enMoneda($soles)->toFloat(), 'fecha' => ($ultimo?->created_at ?? now())->toDateString(), 'metodo' => $metodo, 'referencia' => $ultimo?->referencia,
            ], fn ($v) => $v !== null), $c);
            $pagoId = $r->ok() ? $this->idDe($r) : null;
            if ($pagoId === null) {
                $c->update(['nota_venta_api_pagos' => $nuevos, 'nota_venta_api_error' => $r->ok() ? 'La API no devolvió el id del pago.' : $this->motivo($r)]);

                return;
            }
            $nuevos[] = $pagoId;
        }
        $c->update(['nota_venta_api_pagos' => $nuevos, 'nota_venta_api_error' => null]);
    }

    private function guardarId(Cotizacion|Comprobante $doc, SunatApiResponse $r, string $campoId, string $campoError): bool
    {
        if (! $r->ok()) {
            $doc->update([$campoError => $this->motivo($r)]);

            return false;
        }
        $id = $doc->{$campoId} ?? $this->idDe($r);
        $doc->update([$campoId => $id, $campoError => $id === null ? 'La API no devolvió el id del documento.' : null]);

        return $id !== null;
    }

    /** Como el resto de recursos de la API: el registro creado llega en datos.id. */
    private function idDe(SunatApiResponse $r): ?int
    {
        $id = $r->dato('id');

        return is_numeric($id) ? (int) $id : null;
    }

    private function motivo(SunatApiResponse $r): string
    {
        return mb_substr($r->mensajeError(), 0, 500);
    }

    private function api(): ?DocumentoInternoApi
    {
        try {
            return new DocumentoInternoApi($this->factory->actual());
        } catch (IntegracionNoConfiguradaException) {
            return null; // sin API conectada, el documento sigue siendo válido en el sistema
        }
    }

    /** @return array<string, mixed> */
    private function payloadCotizacion(Cotizacion $c): array
    {
        return array_filter([
            'fecha_emision' => $c->fecha->toDateString(),
            'fecha_validez' => $c->valida_hasta->toDateString(),
            'tipo_moneda' => 'PEN',
            'cliente' => $this->cliente($c->cliente_tipo_doc, $c->cliente_num_doc, $c->cliente_nombre),
            'items' => $c->items->map(fn (CotizacionItem $i) => $this->item(
                $i->codigo, $i->descripcion, $i->unidad, $i->cantidad, $this->precio($i->precio_unitario, $i->descuento, $i->total, '0', $i->cantidad), $i->producto->tip_afe_igv,
            ))->all(),
            'observacion' => $c->condiciones,
        ], fn ($v) => $v !== null);
    }

    /** @return array<string, mixed> */
    private function payloadNotaVenta(Comprobante $c): array
    {
        return array_filter([
            'fecha_emision' => $c->fecha_emision->toDateString(),
            'tipo_moneda' => $c->moneda,
            'forma_pago' => $c->forma_pago === 'credito' ? 'Crédito' : 'Contado',
            'cliente' => $this->cliente($c->cliente_tipo_doc, $c->cliente_num_doc, $c->cliente_nombre),
            'items' => $c->items->map(fn ($i) => $this->item(
                $i->codigo, $i->descripcion, $i->unidad, $i->cantidad, $this->precio($i->precio_unitario, $i->descuento, $i->total, $i->icbper, $i->cantidad), $i->tip_afe_igv,
            ))->all(),
            'observacion' => $c->observacion,
        ], fn ($v) => $v !== null);
    }

    /** @return array<string, string> */
    private function cliente(string $tipoDoc, string $numDoc, string $nombre): array
    {
        return ['tipo_doc' => $tipoDoc, 'num_doc' => $numDoc, 'razon_social' => $nombre];
    }

    /** @return array<string, mixed> */
    private function item(string $codigo, string $descripcion, string $unidad, string $cantidad, float $precio, string $afectacion): array
    {
        return ['codigo' => $codigo, 'descripcion' => $descripcion, 'unidad' => $unidad, 'cantidad' => (float) $cantidad, 'precio_unitario' => $precio, 'tip_afe_igv' => $afectacion];
    }

    /** La colección no documenta descuentos en estos documentos: con descuento se envía el precio realmente cobrado. */
    private function precio(string $unitario, ?string $descuento, string $total, ?string $icbper, string $cantidad): float
    {
        if (BigDecimal::of($descuento ?? '0')->isZero()) {
            return (float) $unitario;
        }

        return BigDecimal::of($total)->minus($icbper ?? '0')->dividedBy($cantidad, 6, RoundingMode::HalfUp)->toFloat();
    }
}
