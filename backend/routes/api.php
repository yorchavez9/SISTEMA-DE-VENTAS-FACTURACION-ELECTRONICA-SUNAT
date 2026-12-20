<?php

use App\Modules\Auditoria\Http\Controllers\AuditoriaController;
use App\Modules\Auth\Http\Controllers\AuthController;
use App\Modules\Seguridad\Http\Controllers\PermisoController;
use App\Modules\Seguridad\Http\Controllers\RolController;
use App\Modules\Seguridad\Http\Controllers\UsuarioController;
use Illuminate\Support\Facades\Route;

/*
| API interna del sistema (prefijo /api). Autenticación: Sanctum SPA (cookie de sesión).
| Contexto de empresa: cabecera X-Empresa-Id (middleware "empresa").
*/

Route::prefix('auth')->group(function () {
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');

    Route::middleware(['auth:sanctum', 'activo'])->group(function () {
        Route::post('logout', [AuthController::class, 'logout']);
        Route::get('me', [AuthController::class, 'me']);
        Route::post('empresa-activa', [AuthController::class, 'cambiarEmpresa']);
    });
});

Route::middleware(['auth:sanctum', 'activo', 'empresa'])->group(function () {
    // Seguridad
    Route::get('permisos', [PermisoController::class, 'index'])->middleware('can:roles.ver');

    Route::get('roles', [RolController::class, 'index'])->middleware('can:roles.ver');
    Route::get('roles/{rol}', [RolController::class, 'show'])->middleware('can:roles.ver')->whereNumber('rol');
    Route::post('roles', [RolController::class, 'store'])->middleware('can:roles.crear');
    Route::put('roles/{rol}', [RolController::class, 'update'])->middleware('can:roles.editar')->whereNumber('rol');
    Route::delete('roles/{rol}', [RolController::class, 'destroy'])->middleware('can:roles.eliminar')->whereNumber('rol');

    Route::get('usuarios', [UsuarioController::class, 'index'])->middleware('can:usuarios.ver');
    Route::get('usuarios/{usuario}', [UsuarioController::class, 'show'])->middleware('can:usuarios.ver')->whereNumber('usuario');
    Route::post('usuarios', [UsuarioController::class, 'store'])->middleware(['can:usuarios.crear', 'idempotente:opcional']);
    Route::put('usuarios/{usuario}', [UsuarioController::class, 'update'])->middleware('can:usuarios.editar')->whereNumber('usuario');
    Route::delete('usuarios/{usuario}', [UsuarioController::class, 'destroy'])->middleware('can:usuarios.eliminar')->whereNumber('usuario');

    // Auditoría
    Route::get('auditoria', [AuditoriaController::class, 'actividades'])->middleware('can:auditoria.ver');
    Route::get('integracion/logs', [AuditoriaController::class, 'integracionLogs'])->middleware('can:auditoria.ver');
});
