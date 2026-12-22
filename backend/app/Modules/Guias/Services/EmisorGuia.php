<?php

namespace App\Modules\Guias\Services;

use App\Integrations\SunatApi\Resources\GuiaApi;
use App\Integrations\SunatApi\ResultadoApi;
use App\Integrations\SunatApi\SunatApiFactory;
use App\Integrations\SunatApi\SunatApiResponse;
use App\Models\Guia;
use App\Models\GuiaItem;
use App\Models\Serie;

/**
 * Lleva la guía a la API (POST /guias-remision) y consulta su ticket en SUNAT.
 * La API asigna el número; si se perdió la respuesta de un envío, se busca antes de volver a crearla.
 */
final class EmisorGuia
{
    public function __construct(private readonly SunatApiFactory $factory) {}

    public function api(): GuiaApi
    {
        return new GuiaApi($this->factory->actual());
    }

    /** @return bool true si hay que consultarla o reintentarla más tarde */
    public function procesar(Guia $g): bool
    {
        if (! in_array($g->sunat_estado, Guia::EN_CURSO, true)) {
            return false;
        }
        $api = $this->api();
        if ($g->api_id === null) {
            if ($g->enviado_at !== null && ! $this->recuperar($api, $g)) {
                return $g->sunat_estado === Guia::POR_ENVIAR;
            }
            if ($g->api_id === null) {
                $g->update(['enviado_at' => now()]);
                $r = $api->crear($g, $this->payload($g));
                if (! $r->ok()) {
                    return $this->fallo($g, $r);
                }
                $this->guardar($g, $r->datos ?? []);

                return $g->sunat_estado === Guia::ENVIADO;
            }
        }

        if ($g->sunat_estado === Guia::POR_ENVIAR) { // ya está en la API: se corrigió aquí después de un rechazo
            $r = $api->corregir($g, $this->payload($g));
            if (! $r->ok()) {
                return $this->fallo($g, $r);
            }
            $g->update(['sunat_estado' => Guia::ENVIADO, 'envio_error' => null]);

            return true;
        }

        $e = $api->estado($g);
        if ($e->ok()) {
            $this->guardar($g, $e->datos ?? []);
        }

        return $g->sunat_estado === Guia::ENVIADO;
    }

    /** @return array<string, mixed> como los ejemplos «GRR - …» de la colección */
    public function payload(Guia $g): array
    {
        $p = [
            'serie' => $g->serie,
            'fecha_emision' => $g->fecha_emision->toDateString(),
            'destinatario' => ['tipo_doc' => $g->destinatario_tipo_doc, 'num_doc' => $g->destinatario_num_doc, 'razon_social' => $g->destinatario_nombre],
            'cod_traslado' => $g->cod_traslado,
            'mod_traslado' => $g->mod_traslado,
            'fecha_traslado' => $g->fecha_traslado->toDateString(),
            'peso_total' => (float) $g->peso_total,
            'und_peso_total' => $g->und_peso_total,
            'num_bultos' => $g->num_bultos,
            'partida_ubigeo' => $g->partida_ubigeo,
            'partida_direccion' => $g->partida_direccion,
            'llegada_ubigeo' => $g->llegada_ubigeo,
            'llegada_direccion' => $g->llegada_direccion,
        ];
        if ($g->cod_traslado === Guia::ENTRE_ESTABLECIMIENTOS) { // «GRR - Entre establecimientos propios»
            $p += ['partida_ruc' => $g->destinatario_num_doc, 'partida_cod_local' => $g->partida_cod_local,
                'llegada_ruc' => $g->destinatario_num_doc, 'llegada_cod_local' => $g->llegada_cod_local];
        }
        if ($g->mod_traslado === Guia::PUBLICO) { // «GRR - Transporte público»
            $t = $g->transportista;
            $p['transportista'] = array_filter(['tipo_doc' => '6', 'num_doc' => $t['num_doc'], 'razon_social' => $t['razon_social'], 'nro_mtc' => $t['nro_mtc'] ?? null]);
            $p['fecha_de_entrega_al_transportista'] = ($g->fecha_entrega_transportista ?? $g->fecha_traslado)->toDateString();
        } elseif ($g->vehiculo_m1l) { // «GRR - Vehículo menor M1/L»
            $p['indicadores'] = ['SUNAT_Envio_IndicadorTrasladoVehiculoM1L'];
        } else { // «GRR - Transporte privado» y «Múltiples conductores»
            $v = $g->vehiculo;
            $p['vehiculo'] = array_filter(['placa' => $v['placa'], 'secundarios' => array_map(fn ($s) => ['placa' => $s], $v['secundarias'] ?? [])]);
            $conductores = array_map(fn ($c, $i) => ['tipo' => $i === 0 ? 'Principal' : 'Secundario', ...$c], $g->conductores, array_keys($g->conductores));
            $p[count($conductores) === 1 ? 'conductor' : 'conductores'] = count($conductores) === 1 ? $conductores[0] : $conductores;
        }
        $p['items'] = $g->items->map(fn (GuiaItem $i) => [
            'codigo' => $i->codigo, 'descripcion' => $i->descripcion, 'cantidad' => (float) $i->cantidad, 'unidad' => $i->unidad,
        ])->all();

        return array_filter($p, fn ($v) => $v !== null);
    }

    /** Un envío anterior quedó sin respuesta: la adopta si la API la tiene, o permite crearla si no. */
    private function recuperar(GuiaApi $api, Guia $g): bool
    {
        $l = $api->listar($g);
        if (! $l->ok()) {
            return $this->fallo($g, $l);
        }
        $lista = $l->dato('datos') ?? (array_is_list($l->datos ?? []) ? $l->datos : []);
        $adoptadas = Guia::query()->whereNotNull('api_id')->pluck('api_id')->all();
        $candidatas = collect(is_array($lista) ? $lista : [])
            ->filter(fn ($f) => is_array($f) && ($f['serie'] ?? null) === $g->serie && ! in_array((int) ($f['id'] ?? 0), $adoptadas, true))
            ->filter(fn ($f) => ($num = data_get($f, 'destinatario.num_doc', $f['destinatario_num_doc'] ?? null)) === null || $num === $g->destinatario_num_doc)
            ->filter(fn ($f) => strtotime((string) ($f['created_at'] ?? $f['creado_en'] ?? $f['fecha_emision'] ?? 'now')) >= $g->enviado_at->copy()->subMinutes(5)->getTimestamp());
        if ($candidatas->count() === 1) {
            $this->guardar($g, $candidatas->first());

            return true;
        }
        if ($candidatas->count() > 1) {
            $g->update(['sunat_estado' => Guia::ERROR,
                'envio_error' => 'Un envío anterior no tuvo respuesta y en la API hay varias guías posibles. Revíselas antes de reintentar.']);

            return false;
        }
        $g->update(['enviado_at' => null]);

        return true;
    }

    private function fallo(Guia $g, SunatApiResponse $res): bool
    {
        // Solo un rechazo de los datos necesita intervención; credenciales, cupo o caídas se reintentan.
        $definitivo = in_array($res->resultado, [ResultadoApi::Validacion, ResultadoApi::Duplicado], true);
        $detalle = collect($res->errores ?? [])->flatten()->filter(fn ($m) => is_string($m))->implode(' ');
        $g->update([
            'sunat_estado' => $definitivo ? Guia::ERROR : Guia::POR_ENVIAR,
            // La API rechazó los datos: no quedó creada y se puede volver a enviar sin buscarla.
            'enviado_at' => $definitivo && $g->api_id === null ? null : $g->enviado_at,
            'envio_error' => mb_substr(trim($res->mensajeError().' '.$detalle), 0, 500),
        ]);

        return ! $definitivo;
    }

    /**
     * Sin comprobar en beta: se asume la forma de facturas (datos.id, datos.correlativo, datos.sunat.{estado, codigo, descripcion})
     * y se aceptan también los nombres que usan otros recursos de la misma API.
     *
     * @param  array<string, mixed>  $datos
     */
    private function guardar(Guia $g, array $datos): void
    {
        if ($g->api_id === null && ! is_numeric($datos['id'] ?? null)) {
            $g->update(['sunat_estado' => Guia::ERROR, 'envio_error' => 'La API no informó el identificador de la guía. Revísela en la API antes de reintentar.']);

            return;
        }
        $estado = data_get($datos, 'sunat.estado') ?? $datos['sunat_status'] ?? $datos['estado_sunat'] ?? null;
        $codigo = data_get($datos, 'sunat.codigo') ?? $datos['sunat_code'] ?? $datos['codigo_sunat'] ?? null;
        $mensaje = data_get($datos, 'sunat.descripcion') ?? $datos['descripcion_sunat'] ?? null;
        $g->update([
            'api_id' => $g->api_id ?? (int) $datos['id'],
            'correlativo' => is_numeric($datos['correlativo'] ?? null) ? (int) $datos['correlativo'] : $g->correlativo,
            // Un estado desconocido no se da por definitivo: se sigue consultando.
            'sunat_estado' => in_array($estado, [Guia::ACEPTADO, Guia::RECHAZADO], true) ? $estado : Guia::ENVIADO,
            'sunat_codigo' => is_scalar($codigo) ? mb_substr((string) $codigo, 0, 10) : $g->sunat_codigo,
            'sunat_mensaje' => is_string($mensaje) ? mb_substr($mensaje, 0, 500) : $g->sunat_mensaje,
            'envio_error' => null,
        ]);
        if ($g->correlativo !== null) {
            Serie::query()->whereKey($g->serie_id)->where('correlativo_actual', '<', $g->correlativo)->update(['correlativo_actual' => $g->correlativo]);
        }
    }
}
