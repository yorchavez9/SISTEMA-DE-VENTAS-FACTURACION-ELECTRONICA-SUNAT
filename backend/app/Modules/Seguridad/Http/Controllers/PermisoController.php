<?php

namespace App\Modules\Seguridad\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Seguridad\Support\CatalogoPermisos;
use Illuminate\Http\JsonResponse;

final class PermisoController extends Controller
{
    public function index(CatalogoPermisos $catalogo): JsonResponse
    {
        return response()->json(['data' => $catalogo->agrupado()]);
    }
}
