<?php

namespace App\Modules\Terceros\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Core\Rules\RucValido;
use App\Core\Tenancy\EmpresaContext;
use App\Http\Controllers\Controller;
use App\Integrations\ApisPeru\ConsultaDocumento;
use App\Models\Tercero;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Validation\Rule;

final class TerceroController extends Controller
{
    public function __construct(private readonly EmpresaContext $context) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $rol = $request->validate(['rol' => ['nullable', Rule::in(['cliente', 'proveedor'])]])['rol'] ?? null;
        $query = Tercero::query()->when($rol, fn ($q, string $v) => $q->where('es_'.$v, true));

        return JsonResource::collection(ListQuery::paginate(
            $query, $request, ['razon_social', 'nombre_comercial', 'num_doc'], ['razon_social', 'num_doc', 'created_at'], 'razon_social'));
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json(['data' => Tercero::create($this->validar($request))->refresh()], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $tercero = Tercero::findOrFail($id);
        $tercero->update($this->validar($request, $tercero));

        return response()->json(['data' => $tercero]);
    }

    // Desde F4, la clave foránea de comprobantes impedirá borrar terceros con movimientos.
    public function destroy(int $id): JsonResponse
    {
        Tercero::findOrFail($id)->delete();

        return response()->json(['message' => 'Registro eliminado.']);
    }

    /** Datos de RENIEC/SUNAT para llenar el formulario; no guarda nada. */
    public function consultar(Request $request, ConsultaDocumento $consulta): JsonResponse
    {
        abort_unless($request->user()->canAny(['terceros.crear', 'terceros.editar']), 403);
        $d = $request->validate([
            'tipo_doc' => ['required', Rule::in([Tercero::DNI, Tercero::RUC])],
            'num_doc' => ['required', 'string', ...$this->reglasNumero($request->input('tipo_doc'))],
        ]);

        return response()->json([
            'data' => $d['tipo_doc'] === Tercero::RUC ? $consulta->ruc($d['num_doc']) : $consulta->dni($d['num_doc']),
        ])->header('Cache-Control', 'no-store');
    }

    /** @return array<string, mixed> */
    private function validar(Request $request, ?Tercero $actual = null): array
    {
        $tipo = $request->input('tipo_doc');

        return $request->validate([
            'tipo_doc' => ['required', 'string', Rule::in(Tercero::TIPOS_DOC)],
            'num_doc' => [
                'required', 'string', ...$this->reglasNumero($tipo),
                Rule::unique('terceros')->where('empresa_id', $this->context->id())
                    ->where('tipo_doc', is_string($tipo) ? $tipo : '')->ignore($actual?->id),
            ],
            'razon_social' => ['required', 'string', 'max:200'],
            'nombre_comercial' => ['nullable', 'string', 'max:200'],
            'direccion' => ['nullable', 'string', 'max:250'],
            'ubigeo' => ['nullable', 'digits:6'],
            'departamento' => ['nullable', 'string', 'max:60'],
            'provincia' => ['nullable', 'string', 'max:60'],
            'distrito' => ['nullable', 'string', 'max:60'],
            'email' => ['nullable', 'email', 'max:150'],
            'telefono' => ['nullable', 'string', 'max:30'],
            'es_cliente' => ['required', 'boolean'],
            'es_proveedor' => ['required', 'boolean', function (string $campo, mixed $valor, Closure $fail) use ($request): void {
                if (! $valor && ! $request->boolean('es_cliente')) {
                    $fail('Marque si es cliente, proveedor o ambos.');
                }
            }],
            'es_agente_retencion' => ['required', 'boolean'],
            'es_agente_percepcion' => ['required', 'boolean'],
            'limite_credito' => ['nullable', 'decimal:0,2', 'min:0', 'max:999999999'],
            'dias_credito' => ['required', 'integer', 'min:0', 'max:365'],
            'estado_ruc' => ['nullable', 'string', 'max:40'],
            'condicion_ruc' => ['nullable', 'string', 'max:40'],
            'activo' => ['required', 'boolean'],
        ], ['num_doc.unique' => 'Ya existe un registro con ese documento.']);
    }

    /** @return list<mixed> */
    private function reglasNumero(mixed $tipo): array
    {
        return match ($tipo) {
            Tercero::DNI => ['digits:8'],
            Tercero::RUC => [new RucValido],
            Tercero::SIN_DOCUMENTO => ['regex:/^[A-Za-z0-9-]{1,15}$/'],
            default => ['regex:/^[A-Za-z0-9]{1,12}$/'],
        };
    }
}
