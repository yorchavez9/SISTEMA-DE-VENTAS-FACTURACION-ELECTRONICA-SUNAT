<?php

namespace App\Modules\Cuentas\Services;

use App\Integrations\SunatApi\Contracts\RecursoComprobanteTributario;
use App\Integrations\SunatApi\ResultadoApi;
use App\Integrations\SunatApi\SunatApiFactory;
use App\Integrations\SunatApi\SunatApiResponse;
use App\Models\ComprobanteTributario;
use App\Models\Serie;

/**
 * Lleva un comprobante de retención o de percepción a la API y trae su estado.
 * La API asigna el número; si se perdió la respuesta de un envío, se busca antes de volver a crearlo.
 */
abstract class EmisorComprobanteTributario
{
    public function __construct(protected readonly SunatApiFactory $factory) {}

    abstract public function api(): RecursoComprobanteTributario;

    /** @return array<string, mixed> */
    abstract protected function payload(ComprobanteTributario $c): array;

    /** Documento del proveedor o cliente, para buscar en la API un envío sin respuesta. */
    abstract protected function numDocTercero(ComprobanteTributario $c): string;

    /** Campo de la respuesta con lo retenido o percibido según la API (imp_retenido | imp_percibido). */
    abstract protected function campoMonto(): string;

    /** @return bool true si hay que consultarlo o reintentarlo más tarde */
    public function procesar(ComprobanteTributario $c): bool
    {
        if (! in_array($c->sunat_estado, ComprobanteTributario::EN_CURSO, true)) {
            return false;
        }
        $api = $this->api();
        if ($c->api_id === null) {
            if ($c->enviado_at !== null && ! $this->recuperar($api, $c)) {
                return $c->sunat_estado === ComprobanteTributario::POR_ENVIAR;
            }
            if ($c->api_id === null) {
                $c->update(['enviado_at' => now()]);
                $r = $api->crear($c, $this->payload($c));
                if (! $r->ok()) {
                    return $this->fallo($c, $r);
                }
                $this->guardar($c, $r->datos ?? []);

                return $c->sunat_estado === ComprobanteTributario::ENVIADO;
            }
        }

        $v = $api->ver($c);
        if ($v->ok()) {
            $this->guardar($c, $v->datos ?? []);
        }

        return $c->sunat_estado === ComprobanteTributario::ENVIADO;
    }

    /** Un envío anterior quedó sin respuesta: lo adopta si la API lo tiene, o permite crearlo si no. */
    private function recuperar(RecursoComprobanteTributario $api, ComprobanteTributario $c): bool
    {
        $l = $api->listar($c, $this->numDocTercero($c));
        if (! $l->ok()) {
            return $this->fallo($c, $l);
        }
        $adoptados = $c->newQuery()->whereNotNull('api_id')->pluck('api_id')->all();
        $candidatos = collect($l->dato('datos') ?? [])
            ->filter(fn ($f) => is_array($f) && ($f['serie'] ?? null) === $c->serie && ! in_array((int) ($f['id'] ?? 0), $adoptados, true))
            ->filter(fn ($f) => strtotime((string) ($f['created_at'] ?? $f['creado_en'] ?? $f['fecha_emision'] ?? 'now')) >= $c->enviado_at->copy()->subMinutes(5)->getTimestamp());
        if ($candidatos->count() === 1) {
            $this->guardar($c, $candidatos->first());

            return true;
        }
        if ($candidatos->count() > 1) {
            $c->update(['sunat_estado' => ComprobanteTributario::ERROR,
                'envio_error' => 'Un envío anterior no tuvo respuesta y en la API hay varios comprobantes posibles. Revíselos antes de reintentar.']);

            return false;
        }
        $c->update(['enviado_at' => null]);

        return true;
    }

    private function fallo(ComprobanteTributario $c, SunatApiResponse $res): bool
    {
        // Solo un rechazo de los datos necesita intervención; credenciales, cupo o caídas se reintentan.
        $definitivo = in_array($res->resultado, [ResultadoApi::Validacion, ResultadoApi::Duplicado], true);
        $detalle = collect($res->errores ?? [])->flatten()->filter(fn ($m) => is_string($m))->implode(' ');
        $c->update([
            'sunat_estado' => $definitivo ? ComprobanteTributario::ERROR : ComprobanteTributario::POR_ENVIAR,
            // La API rechazó los datos: no quedó creado y se puede volver a enviar sin buscarlo.
            'enviado_at' => $definitivo && $c->api_id === null ? null : $c->enviado_at,
            'envio_error' => mb_substr(trim($res->mensajeError().' '.$detalle), 0, 500),
        ]);

        return ! $definitivo;
    }

    /** La API calcula el monto por su cuenta: si no coincide con lo que se cobró o descontó en caja, hay que revisarlo. */
    private function diferencia(ComprobanteTributario $c, mixed $montoApi): ?string
    {
        if (! is_numeric($montoApi) || abs((float) $montoApi - (float) $c->monto) < 0.005) {
            return null;
        }

        return 'La API registró S/ '.number_format((float) $montoApi, 2, '.', '')." en el comprobante, pero en caja se registraron S/ {$c->monto}. Revíselo con su contador.";
    }

    /** @param array<string, mixed> $datos */
    private function guardar(ComprobanteTributario $c, array $datos): void
    {
        if (! is_numeric($datos['id'] ?? null)) {
            $c->update(['sunat_estado' => ComprobanteTributario::ERROR, 'envio_error' => 'La API no informó el identificador del comprobante. Revíselo en la API antes de reintentar.']);

            return;
        }
        // Respuesta real (beta): sunat_status (enviado | aceptado | rechazado…) y sunat_code; no trae descripción.
        $estado = $datos['sunat_status'] ?? null;
        $c->update([
            'api_id' => $c->api_id ?? (int) $datos['id'],
            'correlativo' => is_numeric($datos['correlativo'] ?? null) ? (int) $datos['correlativo'] : $c->correlativo,
            // Un estado desconocido no se da por definitivo: se sigue consultando.
            'sunat_estado' => in_array($estado, [ComprobanteTributario::ACEPTADO, ComprobanteTributario::RECHAZADO], true) ? $estado : ComprobanteTributario::ENVIADO,
            'sunat_codigo' => is_scalar($datos['sunat_code'] ?? null) ? mb_substr((string) $datos['sunat_code'], 0, 10) : null,
            'envio_error' => $this->diferencia($c, $datos[$this->campoMonto()] ?? null),
        ]);
        if ($c->correlativo !== null) {
            Serie::query()->whereKey($c->serie_id)->where('correlativo_actual', '<', $c->correlativo)->update(['correlativo_actual' => $c->correlativo]);
        }
    }
}
