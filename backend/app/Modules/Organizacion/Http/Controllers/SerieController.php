<?php

namespace App\Modules\Organizacion\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Core\Tenancy\EmpresaContext;
use App\Http\Controllers\Controller;
use App\Integrations\SunatApi\Exceptions\ApiFacturacionException;
use App\Integrations\SunatApi\Resources\OrganizacionApi;
use App\Models\Comprobante;
use App\Models\Retencion;
use App\Models\Serie;
use App\Models\Sucursal;
use App\Modules\Organizacion\Enums\TipoSerie;
use App\Modules\Organizacion\Services\SincronizadorOrganizacion;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class SerieController extends Controller
{
    public function __construct(
        private readonly EmpresaContext $context,
        private readonly SincronizadorOrganizacion $sincronizador,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $f = $request->validate([
            'sucursal_id' => ['nullable', 'integer'],
            'tipo_comprobante' => ['nullable', Rule::enum(TipoSerie::class)],
        ]);
        $query = Serie::query()->with('sucursal:id,nombre,cod_local')
            ->when($f['sucursal_id'] ?? null, fn ($q, $v) => $q->where('sucursal_id', $v))
            ->when($f['tipo_comprobante'] ?? null, fn ($q, $v) => $q->where('tipo_comprobante', $v));

        return JsonResource::collection(ListQuery::paginate($query, $request, ['serie'], ['serie', 'tipo_comprobante'], 'tipo_comprobante'));
    }

    public function store(Request $request): JsonResponse
    {
        $request->merge(['serie' => strtoupper((string) $request->input('serie'))]);
        $d = $request->validate([
            'sucursal_id' => $this->reglaSucursal(),
            'tipo_comprobante' => ['required', Rule::enum(TipoSerie::class)],
            'serie' => ['required', 'string', 'size:4', Rule::unique('series')
                ->where('empresa_id', $this->context->id())->where('tipo_comprobante', $request->input('tipo_comprobante'))],
            'correlativo_actual' => ['required', 'integer', 'min:0', 'max:99999999'],
        ]);
        $tipo = TipoSerie::from($d['tipo_comprobante']);

        if (! preg_match($tipo->patron(), $d['serie'])) {
            $letras = implode(' o ', str_split($tipo->prefijos()));
            throw ValidationException::withMessages(['serie' => "La serie debe empezar con {$letras} y tener 4 letras o números."]);
        }
        if ($this->esRus() && ! $tipo->permitidoEnRus()) {
            throw ValidationException::withMessages(['tipo_comprobante' => 'El Nuevo RUS no emite facturas ni notas.']);
        }

        $serie = Serie::create($d);
        $this->sincronizador->series(new Collection([$serie]));

        return response()->json(['data' => $serie->refresh()->load('sucursal:id,nombre,cod_local')], 201);
    }

    /** Crea el juego habitual (factura, boleta, notas y guía) con el primer número libre: F001, B001, FC01… */
    public function porDefecto(Request $request): JsonResponse
    {
        $sucursalId = $request->validate(['sucursal_id' => $this->reglaSucursal()])['sucursal_id'];

        $plantillas = collect([
            [TipoSerie::Factura, 'F%03d'], [TipoSerie::Boleta, 'B%03d'],
            [TipoSerie::NotaCredito, 'FC%02d'], [TipoSerie::NotaCredito, 'BC%02d'],
            [TipoSerie::NotaDebito, 'FD%02d'], [TipoSerie::NotaDebito, 'BD%02d'],
            [TipoSerie::GuiaRemitente, 'T%03d'],
        ])->filter(fn (array $p) => ! $this->esRus() || $p[0]->permitidoEnRus());

        $series = DB::transaction(function () use ($plantillas, $sucursalId): Collection {
            // Bloquea la sucursal para que dos clics simultáneos no elijan el mismo número.
            Sucursal::query()->lockForUpdate()->findOrFail($sucursalId);
            $usadas = Serie::query()->pluck('serie')->flip();
            $numero = collect(range(1, 99))->first(
                fn (int $n) => $plantillas->every(fn (array $p) => ! $usadas->has(sprintf($p[1], $n))),
            );
            abort_if($numero === null, 422, 'No hay numeración libre para las series por defecto.');

            return new Collection($plantillas->map(fn (array $p) => Serie::create([
                'sucursal_id' => $sucursalId, 'tipo_comprobante' => $p[0],
                'serie' => sprintf($p[1], $numero), 'correlativo_actual' => 0,
            ]))->values()->all());
        });
        $this->sincronizador->series($series);

        return response()->json(['data' => $series->fresh()], 201);
    }

    public function cambiarEstado(Request $request, int $id): JsonResponse
    {
        $activo = $request->boolean('activo');
        $request->validate(['activo' => ['required', 'boolean']]);
        $serie = Serie::findOrFail($id);

        if ($serie->api_serie_id) {
            ApiFacturacionException::exigir($this->sincronizador->api()->activarSerie($serie->api_serie_id, $activo));
        }
        $serie->update(['activo' => $activo]);

        return response()->json(['data' => $serie]);
    }

    /** Solo una serie sin uso: sin documentos aquí y, si está en la API, con su numeración en cero allí. */
    public function destroy(int $id): JsonResponse
    {
        $serie = Serie::findOrFail($id);
        $usada = $serie->correlativo_actual > 0 || Comprobante::query()->where('serie_id', $id)->exists() || Retencion::query()->where('serie_id', $id)->exists();
        abort_if($usada, 422, 'La serie ya se usó: desactívela en lugar de eliminarla, para conservar la numeración.');
        if ($serie->api_serie_id !== null) {
            $api = $this->sincronizador->api();
            $fila = collect(OrganizacionApi::filas(ApiFacturacionException::exigir($api->series())))->firstWhere('id', $serie->api_serie_id);
            abort_if((int) ($fila['correlativo'] ?? 0) > 0, 422, 'En la API la serie ya tiene comprobantes: desactívela en lugar de eliminarla.');
            if ($fila !== null) {
                ApiFacturacionException::exigir($api->eliminarSerie($serie->api_serie_id));
            }
        }
        $serie->delete();

        return response()->json(['message' => 'Serie eliminada.']);
    }

    public function sincronizar(): JsonResponse
    {
        $importadas = $this->sincronizador->todo();
        $errores = Serie::query()->whereNotNull('api_error')->count() + Sucursal::query()->whereNotNull('api_error')->count();
        $traidas = array_filter(['sucursal(es)' => $importadas['sucursales'], 'serie(s)' => $importadas['series']]);
        $detalle = $traidas ? ' Se importaron de la API '.implode(' y ', array_map(fn ($n, $que) => "{$n} {$que}", $traidas, array_keys($traidas))).'.' : '';

        return response()->json([
            'message' => ($errores ? "Quedaron {$errores} registro(s) sin sincronizar. Revise el detalle." : 'Sucursales y series sincronizadas.').$detalle,
            'data' => ['errores' => $errores, 'importadas' => $importadas],
        ]);
    }

    private function esRus(): bool
    {
        return $this->context->require()->tax_regime === 'rus';
    }

    /** @return list<mixed> */
    private function reglaSucursal(): array
    {
        return ['required', 'integer', Rule::exists('sucursales', 'id')->where('empresa_id', $this->context->id())->where('activo', true)];
    }
}
