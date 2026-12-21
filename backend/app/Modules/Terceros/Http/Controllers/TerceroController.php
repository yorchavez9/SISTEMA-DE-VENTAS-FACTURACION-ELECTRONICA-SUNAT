<?php

namespace App\Modules\Terceros\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Http\Controllers\Controller;
use App\Integrations\ApisPeru\ConsultaDocumento;
use App\Models\Compra;
use App\Models\Comprobante;
use App\Models\Cotizacion;
use App\Models\Tercero;
use App\Modules\Terceros\Support\ValidadorTercero;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Validation\Rule;

final class TerceroController extends Controller
{
    public function __construct(private readonly ValidadorTercero $validador) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $f = $request->validate(['rol' => ['nullable', Rule::in(['cliente', 'proveedor'])], 'activo' => ['nullable', 'boolean']]);
        $query = Tercero::query()
            ->when($f['rol'] ?? null, fn ($q, string $v) => $q->where('es_'.$v, true))
            ->when(isset($f['activo']), fn ($q) => $q->where('activo', (bool) $f['activo']));

        return JsonResource::collection(ListQuery::paginate(
            $query, $request, ['razon_social', 'nombre_comercial', 'num_doc'], ['razon_social', 'num_doc', 'created_at'], 'razon_social'));
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json(['data' => Tercero::create($this->validador->validar($request->all()))->refresh()], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $tercero = Tercero::findOrFail($id);
        $tercero->update($this->validador->validar($request->all(), $tercero));

        return response()->json(['data' => $tercero]);
    }

    // Desde F4, la clave foránea de comprobantes impedirá borrar terceros con movimientos.
    public function destroy(int $id): JsonResponse
    {
        $tercero = Tercero::findOrFail($id);
        abort_if(Comprobante::query()->where('tercero_id', $id)->exists(), 422, 'Tiene comprobantes emitidos. Desactívelo en lugar de eliminarlo.');
        abort_if(Compra::query()->where('tercero_id', $id)->exists(), 422, 'Tiene compras registradas. Desactívelo en lugar de eliminarlo.');
        abort_if(Cotizacion::query()->where('tercero_id', $id)->exists(), 422, 'Tiene cotizaciones. Desactívelo en lugar de eliminarlo.');
        $tercero->delete();

        return response()->json(['message' => 'Registro eliminado.']);
    }

    /** Datos de RENIEC/SUNAT para llenar el formulario; no guarda nada. */
    public function consultar(Request $request, ConsultaDocumento $consulta): JsonResponse
    {
        abort_unless($request->user()->canAny(['terceros.crear', 'terceros.editar']), 403);
        $d = $request->validate([
            'tipo_doc' => ['required', Rule::in([Tercero::DNI, Tercero::RUC])],
            'num_doc' => ['required', 'string', ...$this->validador->reglasNumero($request->input('tipo_doc'))],
        ]);

        return response()->json([
            'data' => $d['tipo_doc'] === Tercero::RUC ? $consulta->ruc($d['num_doc']) : $consulta->dni($d['num_doc']),
        ])->header('Cache-Control', 'no-store');
    }
}
