<?php

namespace App\Modules\Empresas\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\TipoCambio;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Tipo de cambio venta del día (USD → PEN) para emitir en dólares. Lo registra la empresa: la API no lo ofrece. */
final class TipoCambioController extends Controller
{
    /** Los últimos 30 registrados. */
    public function index(): JsonResponse
    {
        return response()->json(['data' => TipoCambio::query()->with('usuario:id,name')->orderByDesc('fecha')->limit(30)->get(['id', 'fecha', 'venta', 'user_id', 'updated_at'])]);
    }

    /**
     * Registra o corrige el de un día. Los comprobantes ya emitidos conservan el suyo.
     */
    public function store(Request $request): JsonResponse
    {
        $d = $request->validate([
            'fecha' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'venta' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:100'],
        ], [], ['venta' => 'tipo de cambio']);
        $tc = TipoCambio::query()->updateOrCreate(['fecha' => $d['fecha']], ['venta' => (string) $d['venta'], 'user_id' => $request->user()->id]);
        activity('empresa')->performedOn($tc)->withProperties($d)->log("Tipo de cambio del {$d['fecha']}: {$d['venta']}");

        return response()->json(['data' => $tc], $tc->wasRecentlyCreated ? 201 : 200);
    }
}
