<?php

namespace App\Modules\Catalogo\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Core\Tenancy\EmpresaContext;
use App\Http\Controllers\Controller;
use App\Models\Categoria;
use App\Models\ListaPrecio;
use App\Models\Marca;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Categorías, marcas y listas de precio: registros con solo un nombre. */
final class ClasificacionController extends Controller
{
    public const MODELOS = ['categorias' => Categoria::class, 'marcas' => Marca::class, 'listas-precio' => ListaPrecio::class];

    public function __construct(private readonly EmpresaContext $context) {}

    public function index(Request $request, string $recurso): AnonymousResourceCollection
    {
        $query = self::MODELOS[$recurso]::query()
            // Distintos: un producto puede tener varios precios en la misma lista.
            ->withCount(['productos' => fn ($q) => $q->select(DB::raw('count(distinct productos.id)'))]);

        return JsonResource::collection(ListQuery::paginate($query, $request, ['nombre'], ['nombre'], 'nombre'));
    }

    public function store(Request $request, string $recurso): JsonResponse
    {
        $modelo = self::MODELOS[$recurso]::create($this->validar($request, new (self::MODELOS[$recurso])));

        return response()->json(['data' => $modelo], 201);
    }

    public function update(Request $request, string $recurso, int $id): JsonResponse
    {
        $modelo = self::MODELOS[$recurso]::findOrFail($id);
        $modelo->update($this->validar($request, $modelo));

        return response()->json(['data' => $modelo]);
    }

    public function destroy(string $recurso, int $id): JsonResponse
    {
        $modelo = self::MODELOS[$recurso]::findOrFail($id);
        abort_if($modelo->productos()->exists(), 422, 'No se puede eliminar: hay productos que lo usan.');
        $modelo->delete();

        return response()->json(['message' => 'Eliminado.']);
    }

    /** @return array<string, mixed> */
    private function validar(Request $request, Model $modelo): array
    {
        return $request->validate(['nombre' => [
            'required', 'string', 'max:100',
            Rule::unique($modelo->getTable())->where('empresa_id', $this->context->id())->ignore($modelo->getKey()),
        ]]);
    }
}
