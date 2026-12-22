<?php

namespace App\Modules\Catalogo\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Integrations\SunatApi\Exceptions\ApiFacturacionException;
use App\Integrations\SunatApi\Resources\CatalogoApi;
use App\Integrations\SunatApi\SunatApiFactory;
use App\Integrations\SunatApi\SunatApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

/**
 * Ubigeo INEI (departamento, provincia, distrito) desde la API de facturación. Es igual para todos:
 * la caché se comparte entre empresas y ahorra cupo de la API.
 */
final class UbigeoController extends Controller
{
    private const DIAS_CACHE = 30;

    public function __construct(private readonly SunatApiFactory $factory) {}

    public function regiones(): JsonResponse
    {
        return $this->lista('regiones', fn (CatalogoApi $api) => $api->regiones());
    }

    public function provincias(string $region): JsonResponse
    {
        return $this->lista("provincias:{$region}", fn (CatalogoApi $api) => $api->provincias($region));
    }

    public function distritos(string $provincia): JsonResponse
    {
        return $this->lista("distritos:{$provincia}", fn (CatalogoApi $api) => $api->distritos($provincia));
    }

    /**
     * Los errores lanzan excepción y no se guardan; una lista vacía tampoco.
     *
     * @param  callable(CatalogoApi): SunatApiResponse  $consulta
     */
    private function lista(string $clave, callable $consulta): JsonResponse
    {
        $clave = "ubigeo:{$clave}";
        $data = Cache::get($clave);
        if ($data === null) {
            $datos = ApiFacturacionException::exigir($consulta(new CatalogoApi($this->factory->actual())))->datos ?? [];
            $data = collect(is_array($datos) ? $datos : [])->filter(fn ($x) => is_array($x) && isset($x['id'], $x['nombre']))
                ->map(fn (array $x) => ['id' => (string) $x['id'], 'nombre' => (string) $x['nombre']])->sortBy('nombre', SORT_LOCALE_STRING)->values()->all();
            if ($data !== []) {
                Cache::put($clave, $data, now()->addDays(self::DIAS_CACHE));
            }
        }

        return response()->json(['data' => $data]);
    }
}
