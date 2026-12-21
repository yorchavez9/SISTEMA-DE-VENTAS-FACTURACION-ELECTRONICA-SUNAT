<?php

namespace App\Modules\Cuentas\Services;

use App\Integrations\SunatApi\Resources\PercepcionApi;
use App\Models\ComprobanteTributario;
use App\Models\Percepcion;

/** Comprobante de percepción (POST /percepciones). */
final class EmisorPercepcion extends EmisorComprobanteTributario
{
    public function api(): PercepcionApi
    {
        return new PercepcionApi($this->factory->actual());
    }

    protected function campoMonto(): string
    {
        return 'imp_percibido';
    }

    protected function numDocTercero(ComprobanteTributario $c): string
    {
        /** @var Percepcion $c */
        return $c->comprobante->cliente_num_doc;
    }

    /**
     * Como el ejemplo «Crear percepción venta interna (2%)»: la API calcula lo percibido sobre lo cobrado.
     *
     * @return array<string, mixed>
     */
    protected function payload(ComprobanteTributario $p): array
    {
        /** @var Percepcion $p */
        $c = $p->comprobante;
        $fecha = $p->fecha_emision->toDateString();

        return [
            'serie' => $p->serie,
            'fecha_emision' => $fecha,
            'cod_local' => $c->sucursal()->value('cod_local'),
            'cliente' => array_filter([
                'tipo_doc' => $c->cliente_tipo_doc, 'num_doc' => $c->cliente_num_doc, 'razon_social' => $c->cliente_nombre, 'direccion' => $c->cliente_direccion,
            ], fn ($v) => $v !== null && $v !== ''),
            'regimen' => $c->percepcion['cod_regimen'],
            'tasa' => (float) $p->porcentaje,
            'documentos' => [[
                'tipo_doc' => $c->tipo_comprobante, 'num_doc' => $c->numero, 'fecha_emision' => $c->fecha_emision->toDateString(),
                'imp_total' => (float) $c->total, 'moneda' => 'PEN', 'fecha_percepcion' => $fecha,
                'cobros' => [['fecha' => $fecha, 'importe' => (float) $p->importe]],
            ]],
        ];
    }
}
