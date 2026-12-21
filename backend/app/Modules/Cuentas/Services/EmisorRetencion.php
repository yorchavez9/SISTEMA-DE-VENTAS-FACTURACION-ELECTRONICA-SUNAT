<?php

namespace App\Modules\Cuentas\Services;

use App\Integrations\SunatApi\Resources\RetencionApi;
use App\Models\ComprobanteTributario;
use App\Models\Retencion;
use App\Models\Tercero;
use Brick\Math\BigDecimal;

/** Comprobante de retención (POST /retenciones). */
final class EmisorRetencion extends EmisorComprobanteTributario
{
    public function api(): RetencionApi
    {
        return new RetencionApi($this->factory->actual());
    }

    protected function campoMonto(): string
    {
        return 'imp_retenido';
    }

    protected function numDocTercero(ComprobanteTributario $c): string
    {
        /** @var Retencion $c */
        return $c->compra->proveedor_num_doc;
    }

    /** @return array<string, mixed> como el ejemplo «Crear retención (régimen general 3%)» */
    protected function payload(ComprobanteTributario $r): array
    {
        /** @var Retencion $r */
        $c = $r->compra;
        $p = Tercero::query()->findOrFail($c->tercero_id);
        $fecha = $r->fecha_emision->toDateString();

        return [
            'serie' => $r->serie,
            'fecha_emision' => $fecha,
            'regimen' => '01',
            'tasa' => (float) $r->porcentaje,
            'proveedor' => ['tipo_doc' => $p->tipo_doc, 'num_doc' => $c->proveedor_num_doc, 'razon_social' => $c->proveedor_nombre],
            'documentos' => [[
                'tipo_doc' => $c->tipo_comprobante, 'num_doc' => $c->numero, 'fecha_emision' => $c->fecha_emision->toDateString(), 'moneda' => 'PEN',
                'imp_total' => (float) $c->total, 'fecha_retencion' => $fecha, 'imp_retenido' => (float) $r->monto,
                'imp_pagar' => BigDecimal::of($r->importe)->minus($r->monto)->toFloat(),
                'pagos' => [['moneda' => 'PEN', 'importe' => (float) $r->importe, 'fecha' => $fecha]],
            ]],
        ];
    }
}
