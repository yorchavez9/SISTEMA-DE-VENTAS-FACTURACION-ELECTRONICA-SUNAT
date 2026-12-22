<?php

namespace App\Modules\Ventas\Http\Support;

use App\Integrations\SunatApi\Exceptions\ApiFacturacionException;
use App\Models\Comprobante;
use App\Models\Cotizacion;
use App\Modules\Ventas\Services\RegistroInterno;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** PDF de una cotización o nota de venta, tal como lo genera la API, en el tamaño pedido. */
final class PdfInterno
{
    public static function responder(Request $request, RegistroInterno $registro, Cotizacion|Comprobante $doc, string $nombre): Response
    {
        $formato = $request->validate(['formato' => ['nullable', Rule::in(['a4', 'a5', 'ticket-80', 'ticket-58'])]])['formato'] ?? 'a4';
        $r = ApiFacturacionException::exigir($registro->pdf($doc, $formato));
        abort_if(str_contains((string) $r->contentType, 'json'), 422, 'La API todavía no tiene ese archivo.');

        return response($r->cuerpo, 200, [
            'Content-Type' => 'application/pdf', 'X-Content-Type-Options' => 'nosniff', 'Content-Disposition' => "inline; filename=\"{$nombre}.pdf\"",
        ]);
    }
}
