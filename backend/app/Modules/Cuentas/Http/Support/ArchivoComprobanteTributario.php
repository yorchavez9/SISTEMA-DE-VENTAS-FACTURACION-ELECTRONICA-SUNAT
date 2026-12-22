<?php

namespace App\Modules\Cuentas\Http\Support;

use App\Integrations\SunatApi\Contracts\RecursoComprobanteTributario;
use App\Integrations\SunatApi\Exceptions\ApiFacturacionException;
use App\Models\ComprobanteTributario;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** PDF (en el tamaño pedido), XML o CDR de una retención o percepción, tal como los genera la API. */
final class ArchivoComprobanteTributario
{
    private const TIPOS = ['pdf' => ['application/pdf', 'pdf'], 'xml' => ['application/xml', 'xml'], 'cdr' => ['application/zip', 'zip']];

    public static function responder(Request $request, RecursoComprobanteTributario $api, ComprobanteTributario $c, string $archivo, string $sinEnviar): Response
    {
        $formato = $request->validate(['formato' => ['nullable', Rule::in(['a4', 'a5', 'ticket-80', 'ticket-58'])]])['formato'] ?? 'a4';
        abort_if($c->api_id === null, 422, $sinEnviar);

        $res = ApiFacturacionException::exigir($api->archivo($c, $archivo, $formato));
        abort_if(str_contains((string) $res->contentType, 'json'), 422, 'La API todavía no tiene ese archivo.');
        [$tipo, $extension] = self::TIPOS[$archivo];

        return response($res->cuerpo, 200, [
            'Content-Type' => $tipo, 'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => ($archivo === 'pdf' ? 'inline' : 'attachment')."; filename=\"{$c->numero}.{$extension}\"",
        ]);
    }
}
