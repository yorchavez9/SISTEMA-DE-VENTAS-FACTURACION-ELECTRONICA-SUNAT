<?php

namespace App\Modules\Auditoria\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Core\Tenancy\EmpresaContext;
use App\Http\Controllers\Controller;
use App\Models\Actividad;
use App\Models\IntegracionLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

final class AuditoriaController extends Controller
{
    public function __construct(private readonly EmpresaContext $context) {}

    public function actividades(Request $request): AnonymousResourceCollection
    {
        $filtros = $request->validate([
            'log_name' => ['nullable', 'string', 'max:50'],
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date'],
        ]);

        $query = Actividad::query()
            ->where('empresa_id', $this->context->id())
            ->with('causer:id,name,email')
            ->when($filtros['log_name'] ?? null, fn ($q, $v) => $q->where('log_name', $v))
            ->when($filtros['desde'] ?? null, fn ($q, $v) => $q->whereDate('created_at', '>=', $v))
            ->when($filtros['hasta'] ?? null, fn ($q, $v) => $q->whereDate('created_at', '<=', $v));

        $pagina = ListQuery::paginate($query, $request, ['description', 'log_name'], ['created_at'], '-created_at');

        return JsonResource::collection($pagina->through(fn (Actividad $a) => [
            'id' => $a->id,
            'log_name' => $a->log_name,
            'event' => $a->event,
            'description' => $a->description,
            'subject_type' => $a->subject_type ? class_basename($a->subject_type) : null,
            'subject_id' => $a->subject_id,
            'causer' => $a->causer?->only(['id', 'name', 'email']),
            'properties' => $a->properties,
            'ip' => $a->ip,
            'created_at' => $a->created_at?->toIso8601String(),
        ]));
    }

    public function integracionLogs(Request $request): AnonymousResourceCollection
    {
        $filtros = $request->validate([
            'resultado' => ['nullable', 'string', 'max:30'],
            'correlation_id' => ['nullable', 'uuid'],
        ]);

        $query = IntegracionLog::query()
            ->when($filtros['resultado'] ?? null, fn ($q, $v) => $q->where('resultado', $v))
            ->when($filtros['correlation_id'] ?? null, fn ($q, $v) => $q->where('correlation_id', $v));

        return JsonResource::collection(
            ListQuery::paginate($query, $request, ['endpoint'], ['created_at', 'duracion_ms'], '-created_at')
        );
    }
}
