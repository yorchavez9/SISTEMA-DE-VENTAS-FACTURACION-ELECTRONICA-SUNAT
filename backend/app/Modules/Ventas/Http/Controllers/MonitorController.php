<?php

namespace App\Modules\Ventas\Http\Controllers;

use App\Core\Tenancy\EmpresaContext;
use App\Http\Controllers\Controller;
use App\Integrations\SunatApi\Resources\EmpresaApi;
use App\Integrations\SunatApi\SunatApiFactory;
use App\Models\Comprobante;
use App\Models\EmpresaIntegracion;
use App\Models\ResumenDiario;
use App\Modules\Ventas\Jobs\EmitirComprobante;
use App\Modules\Ventas\Services\ResumenBoletas;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Lo que aún no aceptó SUNAT y el estado del envío, en un solo lugar. */
final class MonitorController extends Controller
{
    private const POR_LOTE = 500;

    public function index(): JsonResponse
    {
        $abiertos = Comprobante::query()->where('estado', 'emitido')->whereNotIn('sunat_estado', [Comprobante::ACEPTADO, Comprobante::INTERNO]);
        $limite = today()->subDays(ResumenBoletas::PLAZO_DIAS)->toDateString();

        return response()->json(['data' => [
            'conteos' => (clone $abiertos)->toBase()->selectRaw('sunat_estado, count(*) as n')->groupBy('sunat_estado')->pluck('n', 'sunat_estado')->map(fn ($n) => (int) $n),
            'mas_antiguo' => ($fecha = (clone $abiertos)->min('fecha_emision')) ? substr($fecha, 0, 10) : null,
            'por_reenviar' => $this->reenviables()->count(),
            'boletas_fuera_de_plazo' => ResumenBoletas::pendientes(Comprobante::query())->whereDate('fecha_emision', '<', $limite)->count(),
            'resumenes_con_problemas' => ResumenDiario::query()->whereIn('estado', [ResumenDiario::ERROR, ResumenDiario::RECHAZADO])
                ->whereHas('boletas', fn (Builder $q) => $q->where('estado', 'emitido')->where('sunat_estado', '!=', Comprobante::ACEPTADO))->count(),
            'cola_detenida' => $this->colaDetenida(),
        ]]);
    }

    /** Consulta en vivo a la API; se guarda un minuto para no gastar llamadas. */
    public function api(EmpresaContext $context, SunatApiFactory $factory): JsonResponse
    {
        if (! EmpresaIntegracion::query()->first()?->estaVerificada()) {
            return response()->json(['data' => null]);
        }

        return response()->json(['data' => Cache::remember("monitor-api:{$context->require()->id}", 60, function () use ($factory): array {
            $api = new EmpresaApi($factory->actual());
            $uso = $api->uso();

            return ['sunat' => $api->estadoSunat(), 'documentos_mes' => $uso->ok() ? $uso->dato('usage.documents_month') : null];
        })]);
    }

    /** Vuelve a consultar lo que espera respuesta y envía lo que quedó pendiente. Los errores se atienden uno por uno. */
    public function reenviar(): JsonResponse
    {
        $lista = $this->reenviables()->orderBy('id')->limit(self::POR_LOTE)->get(['id', 'empresa_id']);
        $lista->each(fn (Comprobante $c) => EmitirComprobante::dispatch($c->empresa_id, $c->id, true));

        return response()->json(['data' => ['cantidad' => $lista->count()]]);
    }

    /** @return Builder<Comprobante> Las boletas que esperan su resumen no se incluyen: se enviarían dos veces. */
    private function reenviables(): Builder
    {
        return Comprobante::query()->where('estado', 'emitido')->where(fn (Builder $q) => $q
            ->whereIn('sunat_estado', [Comprobante::POR_ENVIAR, Comprobante::ENVIADO])
            ->orWhere(fn (Builder $p) => $p->where('sunat_estado', Comprobante::PENDIENTE)->where('envio_modo', '!=', 'resumen')->whereNull('resumen_id')));
    }

    /** Hay trabajos listos hace más de 5 minutos: el proceso queue:work no está corriendo. */
    private function colaDetenida(): bool
    {
        return config('queue.default') === 'database'
            && DB::table('jobs')->whereNull('reserved_at')->where('available_at', '<', now()->subMinutes(5)->getTimestamp())->exists();
    }
}
