<?php

namespace App\Modules\Organizacion\Services;

use App\Core\Tenancy\EmpresaContext;
use App\Integrations\SunatApi\Resources\OrganizacionApi;
use App\Integrations\SunatApi\SunatApiFactory;
use App\Models\EmpresaIntegracion;
use App\Models\Serie;
use App\Models\Sucursal;
use App\Modules\Organizacion\Enums\TipoSerie;
use App\Modules\Saas\Support\LimitesPlan;
use Illuminate\Database\Eloquent\Collection;

/**
 * Lleva sucursales y series locales a la API y guarda sus identificadores, e importa las que solo existen en la API.
 * Antes de crear busca coincidencias en la API, así repetir la sincronización no duplica.
 * Los fallos no revierten lo local: quedan en `api_error` para reintentar.
 */
final class SincronizadorOrganizacion
{
    public function __construct(
        private readonly SunatApiFactory $factory,
        private readonly EmpresaContext $context,
        private readonly LimitesPlan $limites,
    ) {}

    public function disponible(): bool
    {
        return (bool) EmpresaIntegracion::query()->first()?->estaVerificada();
    }

    public function api(): OrganizacionApi
    {
        return new OrganizacionApi($this->factory->actual());
    }

    /** @return array{sucursales: int, series: int} importadas desde la API */
    public function todo(): array
    {
        $api = $this->api();
        $importadas = $this->importar($api);

        foreach (Sucursal::query()->whereNull('api_sucursal_id')->orderByDesc('es_principal')->get() as $sucursal) {
            $this->crearSucursal($api, $sucursal);
        }
        foreach (Sucursal::query()->whereNotNull('api_sucursal_id')->whereNotNull('api_error')->get() as $sucursal) {
            $this->sucursal($sucursal);
        }
        $this->vincularSeries($api, Serie::query()->whereNotNull('api_serie_id')->get()); // actualiza la numeración
        $this->series(Serie::query()->whereNull('api_serie_id')->get());

        return $importadas;
    }

    /**
     * Crea aquí las sucursales y series que existen en la API y no en este sistema (por ejemplo, creadas con Postman),
     * para que la numeración local parta de la de la API. Se identifican por cod_local y por tipo + serie.
     *
     * @return array{sucursales: int, series: int}
     */
    private function importar(OrganizacionApi $api): array
    {
        $n = ['sucursales' => 0, 'series' => 0];
        $rs = $api->sucursales();
        $rr = $api->series();
        if (! $rs->ok() || ! $rr->ok()) {
            return $n; // la sincronización de lo local informará el error
        }
        $limite = $this->limites->restantesSucursales($this->context->require());
        $hayPrincipal = Sucursal::query()->where('es_principal', true)->exists();
        $idsApi = collect(OrganizacionApi::filas($rs))->pluck('id')->filter(fn ($id) => is_numeric($id))->map(fn ($id) => (int) $id)->all();
        foreach (OrganizacionApi::filas($rs) as $f) {
            $cod = (string) ($f['cod_local'] ?? '');
            // La que ya existe aquí con ese código queda vinculada (así sus series se pueden importar),
            // también si apuntaba a una sucursal que ya no está en la API (p. ej., la recrearon allí).
            if (is_numeric($f['id'] ?? null) && ! Sucursal::query()->where('api_sucursal_id', $f['id'])->exists()) {
                Sucursal::query()->where('cod_local', $cod)
                    ->where(fn ($q) => $q->whereNull('api_sucursal_id')->orWhereNotIn('api_sucursal_id', $idsApi))
                    ->update(['api_sucursal_id' => (int) $f['id'], 'api_error' => null]);
            }
            if (! is_numeric($f['id'] ?? null) || ! preg_match('/^\d{4}$/', $cod) || Sucursal::query()->where('cod_local', $cod)->orWhere('api_sucursal_id', $f['id'])->exists()) {
                continue;
            }
            if ($limite !== null && $limite-- <= 0) {
                break; // el plan del sistema no admite más sucursales
            }
            $principal = ! $hayPrincipal && (bool) ($f['es_principal'] ?? false);
            $hayPrincipal = $hayPrincipal || $principal;
            Sucursal::create([
                'nombre' => mb_substr((string) ($f['nombre'] ?? "Sucursal {$cod}"), 0, 100), 'cod_local' => $cod,
                'direccion' => $f['direccion'] ?? null, 'ubigeo' => preg_match('/^\d{6}$/', (string) ($f['ubigeo'] ?? '')) ? $f['ubigeo'] : null,
                'telefono' => $f['telefono'] ?? null, 'email' => $f['email'] ?? null, 'es_principal' => $principal,
                'activo' => (bool) ($f['activo'] ?? true), 'api_sucursal_id' => (int) $f['id'],
            ]);
            $n['sucursales']++;
        }

        $sucursales = Sucursal::query()->whereNotNull('api_sucursal_id')->pluck('id', 'api_sucursal_id');
        foreach (OrganizacionApi::filas($rr) as $f) {
            $tipo = TipoSerie::desdeApi($f['tipo'] ?? $f['tipo_documento'] ?? null);
            $sucursal = $sucursales[(int) data_get($f, 'sucursal.id', $f['sucursal_id'] ?? 0)] ?? null;
            $serie = (string) ($f['serie'] ?? '');
            if (! $tipo || ! $sucursal || ! is_numeric($f['id'] ?? null) || ! preg_match($tipo->patron(), $serie)
                || Serie::query()->where('api_serie_id', $f['id'])->orWhere(fn ($q) => $q->where('tipo_comprobante', $tipo->value)->where('serie', $serie))->exists()) {
                continue;
            }
            Serie::create([
                'sucursal_id' => $sucursal, 'tipo_comprobante' => $tipo->value, 'serie' => $serie, 'correlativo_actual' => max(0, (int) ($f['correlativo'] ?? 0)),
                'activo' => (bool) ($f['activo'] ?? $f['is_active'] ?? true), 'api_serie_id' => (int) $f['id'],
            ]);
            $n['series']++;
        }

        return $n;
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
