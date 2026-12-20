<?php

namespace App\Providers;

use App\Core\Tenancy\EmpresaContext;
use App\Models\User;
use App\Modules\Seguridad\Support\CatalogoPermisos;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // scoped: se reinicia en cada petición/job (seguro también con Octane/colas).
        $this->app->scoped(EmpresaContext::class);
        $this->app->singleton(CatalogoPermisos::class);
    }

    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());

        // El rol Administrador de la empresa activa tiene todos los permisos.
        Gate::before(function (User $user): ?bool {
            if (! app(EmpresaContext::class)->has()) {
                return null;
            }

            return $user->hasRole(config('permisos.rol_administrador')) ? true : null;
        });

        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(240)->by($request->user()?->id ?: $request->ip()));
    }
}
