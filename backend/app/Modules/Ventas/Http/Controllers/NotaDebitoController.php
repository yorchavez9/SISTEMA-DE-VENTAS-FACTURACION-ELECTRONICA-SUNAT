<?php

namespace App\Modules\Ventas\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Ventas\Services\NotasDebito;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class NotaDebitoController extends Controller
{
    public function opciones(int $id, NotasDebito $notas): JsonResponse
    {
        return response()->json(['data' => $notas->opciones($id)]);
    }

    public function store(Request $request, int $id, NotasDebito $notas): JsonResponse
    {
        $d = $request->validate([
            'cod_motivo' => ['required', Rule::in(array_map(strval(...), array_keys(NotasDebito::MOTIVOS)))],
            'des_motivo' => ['required', 'string', 'min:3', 'max:100'],
            'descripcion' => ['required', 'string', 'min:3', 'max:250'],
            'monto' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999999'],
            'tip_afe_igv' => ['nullable', Rule::in(['10', '20', '30'])],
            'fecha_vencimiento' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
        ]);

        return response()->json(['data' => $notas->emitir($id, $d, $request->user())], 201);
    }
}
