<?php

namespace App\Modules\Reportes\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Comprobante;
use App\Modules\Cuentas\Services\Cobranzas;
use App\Modules\Cuentas\Services\Pagos;
use App\Modules\Reportes\Services\Tablero;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lo que requiere que alguien actúe, para la campana de la barra superior.
 * Cada alerta sale solo si el usuario tiene el permiso del módulo; montos en soles.
 */
final class AlertasController extends Controller
{
    public function __invoke(Request $request, Tablero $tablero, Cobranzas $cobranzas, Pagos $pagos): JsonResponse
    {
        $user = $request->user();
        $alertas = [];

        if ($user->can('facturacion.ver')) {
            $n = $tablero->porAtender();
            if ($n > 0) {
                $alertas[] = ['clave' => 'sunat_observados', 'nivel' => 'critica', 'cantidad' => $n, 'ruta' => '/facturacion/monitor'];
            }
            $n = Comprobante::query()->where('estado', 'emitido')
                ->whereIn('sunat_estado', [Comprobante::POR_ENVIAR, Comprobante::ENVIADO, Comprobante::PENDIENTE])->count();
            if ($n > 0) {
                $alertas[] = ['clave' => 'sunat_en_proceso', 'nivel' => 'aviso', 'cantidad' => $n, 'ruta' => '/facturacion/monitor'];
            }
        }
        if ($user->can('cuentas.ver')) {
            $cobrar = $cobranzas->resumen();
            if ((float) $cobrar['vencido'] > 0) {
                $alertas[] = ['clave' => 'cobrar_vencido', 'nivel' => 'critica', 'monto' => $cobrar['vencido'], 'ruta' => '/cuentas/cobrar'];
            }
            $pagar = $pagos->resumen();
            if ((float) $pagar['vencido'] > 0) {
                $alertas[] = ['clave' => 'pagar_vencido', 'nivel' => 'aviso', 'monto' => $pagar['vencido'], 'ruta' => '/cuentas/pagar'];
            }
        }
        if ($user->can('inventario.ver')) {
            $stock = $tablero->stockBajo();
            if ($stock['cantidad'] > 0) {
                $alertas[] = ['clave' => 'stock_bajo', 'nivel' => 'aviso', 'cantidad' => $stock['cantidad'], 'ruta' => '/inventario/stock'];
            }
        }

        return response()->json(['data' => $alertas]);
    }
}
