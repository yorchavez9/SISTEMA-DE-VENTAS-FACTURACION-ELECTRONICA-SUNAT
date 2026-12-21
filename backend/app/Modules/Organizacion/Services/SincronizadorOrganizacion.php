<?php

namespace App\Modules\Organizacion\Services;

use App\Integrations\SunatApi\Resources\OrganizacionApi;
use App\Integrations\SunatApi\SunatApiFactory;
use App\Models\EmpresaIntegracion;
use App\Models\Serie;
use App\Models\Sucursal;
use Illuminate\Database\Eloquent\Collection;

/**
 * Lleva sucursales y series locales a la API y guarda sus identificadores.
 * Antes de crear busca coincidencias en la API, así repetir la sincronización no duplica.
 * Los fallos no revierten lo local: quedan en `api_error` para reintentar.
 */
final class SincronizadorOrganizacion
{
    public function __construct(private readonly SunatApiFactory $factory) {}

    public function disponible(): bool
    {
        return (bool) EmpresaIntegracion::query()->first()?->estaVerificada();
    }

    public function api(): OrganizacionApi
    {
        return new OrganizacionApi($this->factory->actual());
    }

    public function todo(): void
    {
        $api = $this->api();

        foreach (Sucursal::query()->whereNull('api_sucursal_id')->orderByDesc('es_principal')->get() as $sucursal) {
            $this->crearSucursal($api, $sucursal);
        }
        foreach (Sucursal::query()->whereNotNull('api_sucursal_id')->whereNotNull('api_error')->get() as $sucursal) {
            $this->sucursal($sucursal);
        }
        $this->vincularSeries($api, Serie::query()->whereNotNull('api_serie_id')->get()); // actualiza la numeración
        $this->series(Serie::query()->whereNull('api_serie_id')->get());
    }

    /** Crea o actualiza en la API. No hace nada si la integración no está verificada. */
    public function sucursal(Sucursal $sucursal): void
    {
        if (! $this->disponible()) {
            return;
        }
        $api = $this->api();

        if (! $sucursal->api_sucursal_id) {
            $this->crearSucursal($api, $sucursal);

            return;
        }
        $r = $api->actualizarSucursal($sucursal->api_sucursal_id, $this->datosSucursal($sucursal));
        $sucursal->update(['api_error' => $r->ok() ? null : $this->recortar($r->mensajeError())]);
    }

    /** @param Collection<int, Serie> $series */
    public function series(Collection $series): void
    {
        if ($series->isEmpty() || ! $this->disponible()) {
            return;
        }
        $api = $this->api();
        $series->load('sucursal');

        [$listas, $sinSucursal] = $series->partition(fn (Serie $s) => $s->sucursal->api_sucursal_id !== null);
        $this->marcar($sinSucursal, 'Primero debe sincronizarse la sucursal.');

        $pendientes = $this->vincularSeries($api, $listas);
        if ($pendientes === null || $pendientes->isEmpty()) {
            return;
        }

        $r = $api->crearSeries($pendientes->map(fn (Serie $s) => [
            'tipo' => $s->tipo_comprobante->nombreApi(),
            'serie' => $s->serie,
            'sucursal_id' => $s->sucursal->api_sucursal_id,
            'correlativo_inicial' => $s->correlativo_actual,
        ])->values()->all());

        if (! $r->ok()) {
            $this->marcar($pendientes, $r->mensajeError());

            return;
        }
        $sinId = $this->vincularSeries($api, $pendientes);
        if ($sinId !== null) {
            $this->marcar($sinId, 'La API aceptó la serie, pero no se encontró en su listado. Reintente la sincronización.');
        }
    }

    private function crearSucursal(OrganizacionApi $api, Sucursal $sucursal): void
    {
        $id = $this->buscarSucursal($api, $sucursal);
        if ($id === false) {
            return;
        }
        if ($id === null) {
            $r = $api->crearSucursal([
                ...$this->datosSucursal($sucursal),
                'cod_local' => $sucursal->cod_local,
                'es_principal' => $sucursal->es_principal,
            ]);
            if (! $r->ok()) {
                $sucursal->update(['api_error' => $this->recortar($r->mensajeError())]);

                return;
            }
            $id = is_numeric($r->dato('id')) ? (int) $r->dato('id') : ($this->buscarSucursal($api, $sucursal) ?: null);
        }

        $sucursal->update([
            'api_sucursal_id' => $id,
            'api_error' => $id ? null : 'La API aceptó la sucursal, pero no informó su identificador. Reintente la sincronización.',
        ]);
    }

    /** @return int|false|null null = no existe; false = no se pudo consultar (queda el error) */
    private function buscarSucursal(OrganizacionApi $api, Sucursal $sucursal): int|false|null
    {
        $r = $api->sucursales();
        if (! $r->ok()) {
            $sucursal->update(['api_error' => $this->recortar($r->mensajeError())]);

            return false;
        }
        foreach (OrganizacionApi::filas($r) as $fila) {
            if ((string) ($fila['cod_local'] ?? '') === $sucursal->cod_local && is_numeric($fila['id'] ?? null)) {
                return (int) $fila['id'];
            }
        }

        return null;
    }

    /**
     * Asigna el id de API y la numeración a las series que ya existen allí.
     *
     * @param  Collection<int, Serie>  $series
     * @return Collection<int, Serie>|null las que no existen; null si no se pudo consultar
     */
    private function vincularSeries(OrganizacionApi $api, Collection $series): ?Collection
    {
        if ($series->isEmpty()) {
            return $series;
        }
        $r = $api->series();
        if (! $r->ok()) {
            $this->marcar($series, $r->mensajeError());

            return null;
        }
        $filas = OrganizacionApi::filas($r);

        return $series->reject(function (Serie $s) use ($filas): bool {
            foreach ($filas as $fila) {
                // El campo del tipo en la respuesta no está documentado: se acepta código o nombre.
                $tipo = $fila['tipo'] ?? $fila['tipo_documento'] ?? $fila['tipo_comprobante'] ?? null;
                $mismoTipo = in_array($tipo, [$s->tipo_comprobante->value, $s->tipo_comprobante->nombreApi()], true);

                if ($mismoTipo && ($fila['serie'] ?? null) === $s->serie && is_numeric($fila['id'] ?? null)) {
                    $s->update(['api_serie_id' => (int) $fila['id'], 'api_error' => null]);
                    // Si ya se emitió con otra herramienta, se continúa desde ese número. Nunca retrocede.
                    $usado = (int) ($fila['correlativo'] ?? 0);
                    if (Serie::query()->whereKey($s->id)->where('correlativo_actual', '<', $usado)->update(['correlativo_actual' => $usado])) {
                        $s->refresh();
                    }

                    return true;
                }
            }

            return false;
        });
    }

    /** @return array<string, mixed> */
    private function datosSucursal(Sucursal $s): array
    {
        return array_filter($s->only(['nombre', 'direccion', 'ubigeo', 'telefono', 'email']), fn ($v) => filled($v));
    }

    /** @param Collection<int, Serie> $series */
    private function marcar(Collection $series, string $error): void
    {
        $series->each(fn (Serie $s) => $s->update(['api_error' => $this->recortar($error)]));
    }

    private function recortar(string $texto): string
    {
        return mb_substr($texto, 0, 500);
    }
}
