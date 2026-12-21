<?php

namespace App\Modules\Importacion\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Importacion\Services\Importador;
use App\Modules\Importacion\Services\ImportadorProductos;
use App\Modules\Importacion\Services\ImportadorStock;
use App\Modules\Importacion\Services\ImportadorTerceros;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Los permisos son los del módulo importado: "{recurso}.crear", y "{recurso}.editar" para actualizar.
 * El stock inicial usa "inventario.ajustar" y no se actualiza.
 */
final class ImportacionController extends Controller
{
    public const IMPORTADORES = ['productos' => ImportadorProductos::class, 'terceros' => ImportadorTerceros::class, 'stock' => ImportadorStock::class];

    public function plantilla(Request $request, string $recurso): BinaryFileResponse
    {
        $this->autorizarCrear($recurso);

        return response()->download($this->importador($recurso)->plantilla($request->user()), "plantilla-{$recurso}.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }

    public function importar(Request $request, string $recurso): JsonResponse
    {
        $this->autorizarCrear($recurso);
        $d = $request->validate([
            'archivo' => ['required', 'file', 'extensions:xlsx', 'max:2048'],
            'simular' => ['required', 'boolean'],
            'actualizar' => ['required', 'boolean'],
        ]);
        $actualizar = (bool) $d['actualizar'];
        if ($actualizar) {
            abort_if($recurso === 'stock', 422, 'El stock inicial no se actualiza: use un ajuste o un conteo.');
            $this->authorize("{$recurso}.editar");
        }
        set_time_limit(180);

        return response()->json(['data' => $this->importador($recurso)->ejecutar(
            $request->file('archivo')->getRealPath(), $request->user(), (bool) $d['simular'], $actualizar)]);
    }

    private function importador(string $recurso): Importador
    {
        return app(self::IMPORTADORES[$recurso]);
    }

    private function autorizarCrear(string $recurso): void
    {
        $this->authorize($recurso === 'stock' ? 'inventario.ajustar' : "{$recurso}.crear");
    }

    private function authorize(string $permiso): void
    {
        abort_unless(request()->user()->can($permiso), 403);
    }
}
