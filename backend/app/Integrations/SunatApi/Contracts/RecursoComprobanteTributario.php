<?php

namespace App\Integrations\SunatApi\Contracts;

use App\Integrations\SunatApi\SunatApiResponse;
use App\Models\ComprobanteTributario;

/** Lo común de /retenciones y /percepciones (carpetas 18 y 19 de la colección). */
interface RecursoComprobanteTributario
{
    /** @param array<string, mixed> $payload */
    public function crear(ComprobanteTributario $c, array $payload): SunatApiResponse;

    /** Los del tercero (proveedor o cliente), para recuperar un envío sin respuesta. */
    public function listar(ComprobanteTributario $c, string $numDoc): SunatApiResponse;

    public function ver(ComprobanteTributario $c): SunatApiResponse;

    /**
     * @param  'xml'|'cdr'|'pdf'  $archivo
     * @param  'a4'|'a5'|'ticket-80'|'ticket-58'  $formato  tamaño del PDF (la colección los documenta todos)
     */
    public function archivo(ComprobanteTributario $c, string $archivo, string $formato = 'a4'): SunatApiResponse;
}
