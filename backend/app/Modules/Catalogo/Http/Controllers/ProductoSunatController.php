<?php

namespace App\Modules\Catalogo\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Integrations\SunatApi\Exceptions\ApiFacturacionException;
use App\Integrations\SunatApi\Resources\CatalogoApi;
use App\Integrations\SunatApi\SunatApiFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Códigos de producto SUNAT (Cat.25), consultados con las credenciales de la empresa.
 * El catálogo es público e igual para todos: la caché se comparte entre empresas y ahorra cupo de la API.
 */
final class ProductoSunatController extends Controller
{
    private const DIAS_CACHE = 7;

    public function __construct(private readonly SunatApiFactory $factory) {}

    public function index(Request $request): JsonResponse
    {
        $q = mb_strtolower(trim($request->validate(['q' => ['required', 'string', 'min:2', 'max:100']])['q']));

        return response()->json($this->recordar('q:'.md5($q), function () use ($q): array {
            $r = ApiFacturacionException::exigir($this->api()->buscarProductos($q));
            $items = array_map($this->item(...), array_values(array_filter($r->datos ?? [], 'is_array')));

            // "total" viene fuera de "datos" y puede superar los 20 devueltos.
            return ['data' => $items, 'total' => (int) (json_decode($r->cuerpo, true)['total'] ?? count($items))];
        }));
    }

    public function show(string $codigo): JsonResponse
    {
        return response()->json($this->recordar("codigo:{$codigo}", function () use ($codigo): array {
            $datos = ApiFacturacionException::exigir($this->api()->producto($codigo))->datos ?? [];

            return ['data' => $this->item($datos)];
        }));
    }

    /**
     * @param  array<string, mixed>  $datos
     * @return array{codigo: string, descripcion: string}
     */
    private function item(array $datos): array
    {
        return ['codigo' => (string) ($datos['codigo'] ?? ''), 'descripcion' => (string) ($datos['descripcion'] ?? '')];
    }

    /**
     * Los errores lanzan excepción y no se guardan.
     *
     * @param  callable(): array<string, mixed>  $consulta
     * @return array<string, mixed>
     */
    private function recordar(string $clave, callable $consulta): array
    {
        return Cache::remember("producto-sunat:{$clave}", now()->addDays(self::DIAS_CACHE), $consulta(...));
    }

    private function api(): CatalogoApi
    {
        return new CatalogoApi($this->factory->actual());
    }
}
