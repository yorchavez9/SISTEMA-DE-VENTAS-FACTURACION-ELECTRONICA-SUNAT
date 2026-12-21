<?php

namespace App\Modules\Ventas\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Ventas\Services\NotasCredito;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class NotaCreditoController extends Controller
{
    public function opciones(int $id, NotasCredito $notas): JsonResponse
    {
        return response()->json(['data' => $notas->opciones($id)]);
    }

    public function store(Request $request, int $id, NotasCredito $notas): JsonResponse
    {
        $descuento = NotasCredito::DESCUENTO;
        $porItem = NotasCredito::DEVOLUCION_ITEMS;
        $d = $request->validate([
            'cod_motivo' => ['required', Rule::in(array_map(strval(...), array_keys(NotasCredito::MOTIVOS)))],
            'des_motivo' => ['required', 'string', 'min:3', 'max:100'],
            'monto' => ["required_if:cod_motivo,{$descuento}", 'nullable', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999999'],
            'items' => ["required_if:cod_motivo,{$porItem}", 'nullable', 'array', 'list', 'max:200'],
            'items.*.id' => ['required', 'integer', 'distinct'],
            'items.*.cantidad' => ['required', 'numeric', 'decimal:0,6', 'gt:0', 'max:999999999'],
        ]);

        return response()->json(['data' => $notas->emitir($id, $d, $request->user())], 201);
    }
}
