<?php

use App\Core\Http\CabecerasSeguridad;
use App\Core\Http\EnsureCuentaVigente;
use App\Core\Http\EnsureSuperadmin;
use App\Core\Http\EnsureUserIsActive;
use App\Core\Http\LimitarImpersonacion;
use App\Core\Idempotency\IdempotencyMiddleware;
use App\Core\Tenancy\ResolveEmpresa;
use App\Core\Tenancy\SinEmpresaActivaException;
use App\Integrations\SunatApi\Exceptions\UrlNoPermitidaException;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withCommands([
        __DIR__.'/../app/Core/Console',
        __DIR__.'/../app/Modules/Auth/Console',
        __DIR__.'/../app/Modules/Seguridad/Console',
        __DIR__.'/../app/Modules/Ventas/Console',
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        // Tope general por usuario (o IP sin sesión) en toda la API: limiter 'api' de AppServiceProvider.
        $middleware->throttleApi();
        $middleware->append(CabecerasSeguridad::class);
        $middleware->api(append: [LimitarImpersonacion::class]);

        $middleware->alias([
            'empresa' => ResolveEmpresa::class,
            'activo' => EnsureUserIsActive::class,
            'vigente' => EnsureCuentaVigente::class,
            'superadmin' => EnsureSuperadmin::class,
            'idempotente' => IdempotencyMiddleware::class,
        ]);

        // La empresa activa (y el team de permisos) debe fijarse antes de autorizar.
        $middleware->prependToPriorityList(Authorize::class, ResolveEmpresa::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(fn (SinEmpresaActivaException $e) => response()->json(
            ['message' => $e->getMessage(), 'code' => 'empresa_requerida'], 403,
        ));

        $exceptions->render(fn (UrlNoPermitidaException $e) => response()->json(
            ['message' => $e->getMessage(), 'errors' => ['api_base_url' => [$e->getMessage()]]], 422,
        ));
    })->create();
