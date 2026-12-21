<?php

namespace App\Modules\Cuentas\Services;

use App\Integrations\SunatApi\Resources\RetencionApi;
use App\Models\ComprobanteTributario;
use App\Models\Retencion;
use App\Models\RetencionDocumento;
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
            // Uno por factura, como el ejemplo «Crear retención múltiples documentos».
            'documentos' => $r->documentos()->with('compra')->get()->map(fn (RetencionDocumento $d) => [
                'tipo_doc' => $d->compra->tipo_comprobante, 'num_doc' => $d->compra->numero, 'fecha_emision' => $d->compra->fecha_emision->toDateString(), 'moneda' => 'PEN',
                'imp_total' => (float) $d->compra->total, 'fecha_retencion' => $fecha, 'imp_retenido' => (float) $d->monto,
                'imp_pagar' => BigDecimal::of($d->importe)->minus($d->monto)->toFloat(),
                'pagos' => [['moneda' => 'PEN', 'importe' => (float) $d->importe, 'fecha' => $fecha]],
            ])->all(),
        ];
    }
}
