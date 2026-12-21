<?php

namespace App\Modules\Cuentas\Services;

use App\Integrations\SunatApi\Resources\RetencionApi;
use App\Integrations\SunatApi\ResultadoApi;
use App\Integrations\SunatApi\SunatApiFactory;
use App\Integrations\SunatApi\SunatApiResponse;
use App\Models\Retencion;
use App\Models\Serie;
use App\Models\Tercero;
use Brick\Math\BigDecimal;

/**
 * Lleva un comprobante de retención a la API (POST /retenciones) y trae su estado.
 * La API asigna el número; si se perdió la respuesta de un envío, se busca antes de volver a crearlo.
 */
final class EmisorRetencion
{
    public function __construct(private readonly SunatApiFactory $factory) {}

    public function api(): RetencionApi
    {
        return new RetencionApi($this->factory->actual());
    }

    /** @return bool true si hay que consultarlo o reintentarlo más tarde */
    public function procesar(Retencion $r): bool
    {
        if (! in_array($r->sunat_estado, Retencion::EN_CURSO, true)) {
            return false;
        }
        $api = $this->api();
        if ($r->api_id === null) {
            if ($r->enviado_at !== null && ! $this->recuperar($api, $r)) {
                return $r->sunat_estado === Retencion::POR_ENVIAR;
            }
            if ($r->api_id === null) {
                $r->update(['enviado_at' => now()]);
                $c = $api->crear($r, $this->payload($r));
                if (! $c->ok()) {
                    return $this->fallo($r, $c);
                }
                $this->guardar($r, $c->datos ?? []);

                return $r->sunat_estado === Retencion::ENVIADO;
            }
        }

        $v = $api->ver($r);
        if ($v->ok()) {
            $this->guardar($r, $v->datos ?? []);
        }

        return $r->sunat_estado === Retencion::ENVIADO;
    }

    /** Un envío anterior quedó sin respuesta: lo adopta si la API lo tiene, o permite crearlo si no. */
    private function recuperar(RetencionApi $api, Retencion $r): bool
    {
        $l = $api->listar($r, $r->compra->proveedor_num_doc);
        if (! $l->ok()) {
            return $this->fallo($r, $l);
        }
        $adoptados = Retencion::query()->whereNotNull('api_id')->pluck('api_id')->all();
        $candidatos = collect($l->dato('datos') ?? [])
            ->filter(fn ($f) => is_array($f) && ($f['serie'] ?? null) === $r->serie && ! in_array((int) ($f['id'] ?? 0), $adoptados, true))
            ->filter(fn ($f) => strtotime((string) ($f['creado_en'] ?? $f['fecha_emision'] ?? 'now')) >= $r->enviado_at->copy()->subMinutes(5)->getTimestamp());
        if ($candidatos->count() === 1) {
            $this->guardar($r, $candidatos->first());

            return true;
        }
        if ($candidatos->count() > 1) {
            $r->update(['sunat_estado' => Retencion::ERROR,
                'envio_error' => 'Un envío anterior no tuvo respuesta y en la API hay varias retenciones posibles. Revíselas antes de reintentar.']);

            return false;
        }
        $r->update(['enviado_at' => null]);

        return true;
    }

    private function fallo(Retencion $r, SunatApiResponse $res): bool
    {
        // Solo un rechazo de los datos necesita intervención; credenciales, cupo o caídas se reintentan.
        $definitivo = in_array($res->resultado, [ResultadoApi::Validacion, ResultadoApi::Duplicado], true);
        $detalle = collect($res->errores ?? [])->flatten()->filter(fn ($m) => is_string($m))->implode(' ');
        $r->update([
            'sunat_estado' => $definitivo ? Retencion::ERROR : Retencion::POR_ENVIAR,
            // La API rechazó los datos: no quedó creada y se puede volver a enviar sin buscarla.
            'enviado_at' => $definitivo && $r->api_id === null ? null : $r->enviado_at,
            'envio_error' => mb_substr(trim($res->mensajeError().' '.$detalle), 0, 500),
        ]);

        return ! $definitivo;
    }

    /** @param array<string, mixed> $datos */
    private function guardar(Retencion $r, array $datos): void
    {
        if (! is_numeric($datos['id'] ?? null)) {
            $r->update(['sunat_estado' => Retencion::ERROR, 'envio_error' => 'La API no informó el identificador de la retención. Revísela en la API antes de reintentar.']);

            return;
        }
        // Respuesta real (beta): sunat_status (enviado | aceptado | rechazado…) y sunat_code; no trae descripción.
        $estado = $datos['sunat_status'] ?? null;
        $r->update([
            'api_id' => $r->api_id ?? (int) $datos['id'],
            'correlativo' => is_numeric($datos['correlativo'] ?? null) ? (int) $datos['correlativo'] : $r->correlativo,
            // Un estado desconocido no se da por definitivo: se sigue consultando.
            'sunat_estado' => in_array($estado, [Retencion::ACEPTADO, Retencion::RECHAZADO], true) ? $estado : Retencion::ENVIADO,
            'sunat_codigo' => is_scalar($datos['sunat_code'] ?? null) ? mb_substr((string) $datos['sunat_code'], 0, 10) : null,
            'envio_error' => null,
        ]);
        if ($r->correlativo !== null) {
            Serie::query()->whereKey($r->serie_id)->where('correlativo_actual', '<', $r->correlativo)->update(['correlativo_actual' => $r->correlativo]);
        }
    }

    /** @return array<string, mixed> como el ejemplo «Crear retención (régimen general 3%)» */
    private function payload(Retencion $r): array
    {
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
