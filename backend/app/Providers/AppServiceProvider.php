<?php

namespace App\Providers;

use App\Core\Tenancy\EmpresaContext;
use App\Models\User;
use App\Modules\Saas\Support\ModulosPlan;
use App\Modules\Seguridad\Support\CatalogoPermisos;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // scoped: se reinicia en cada petición/job (seguro también con Octane/colas).
        $this->app->scoped(EmpresaContext::class);
        $this->app->singleton(CatalogoPermisos::class);
        $this->app->scoped(ModulosPlan::class);
    }

    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());

        // Lo que el plan de la cuenta no incluye se niega a todos; dentro del plan, el Administrador tiene todos los permisos.
        Gate::before(function (User $user, string $permiso): ?bool {
            $empresa = app(EmpresaContext::class)->empresa();
            if ($empresa === null) {
                return null;
            }
            if (! app(ModulosPlan::class)->permite($permiso, $empresa->cuenta_id)) {
                return false;
            }

            return $user->hasRole(config('permisos.rol_administrador')) ? true : null;
        });

        RateLimiter::for('registro', fn (Request $request) => Limit::perHour(10)->by($request->ip()));
        RateLimiter::for('correo', fn (Request $request) => Limit::perMinute(3)->by($request->user()?->id ?: $request->ip()));
        $this->configurarCorreos();

        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
        RateLimiter::for('dos-pasos', fn (Request $request) => Limit::perMinute(10)->by('dos-pasos:'.$request->user()?->id));
        RateLimiter::for('integracion', fn (Request $request) => Limit::perMinute(15)->by('integracion:'.$request->user()?->id));
        RateLimiter::for('consulta', fn (Request $request) => Limit::perMinute(30)->by('consulta:'.$request->user()?->id));
        RateLimiter::for('catalogo', fn (Request $request) => Limit::perMinute(60)->by('catalogo:'.$request->user()?->id));
        RateLimiter::for('importacion', fn (Request $request) => Limit::perMinute(10)->by('importacion:'.$request->user()?->id));
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(240)->by($request->user()?->id ?: $request->ip()));
    }

    /** Los enlaces apuntan al frontend, que reenvía /api al backend (mismo origen). */
    private function configurarCorreos(): void
    {
        VerifyEmail::createUrlUsing(fn (User $user): string => config('app.frontend_url').URL::temporarySignedRoute(
            'correo.verificar', now()->addDay(), ['id' => $user->id, 'hash' => sha1($user->getEmailForVerification())], absolute: false,
        ));
        VerifyEmail::toMailUsing(fn (User $user, string $url): MailMessage => (new MailMessage)
            ->subject('Confirme su correo')->greeting("Hola, {$user->name}")
            ->line('Confirme su correo para terminar de activar su cuenta.')
            ->action('Confirmar correo', $url)
            ->line('El enlace vence en 24 horas.')->salutation(config('app.name')));

        ResetPassword::toMailUsing(fn (User $user, string $token): MailMessage => (new MailMessage)
            ->subject('Cambie su contraseña')->greeting("Hola, {$user->name}")
            ->line('Recibimos una solicitud para cambiar su contraseña.')
            ->action('Cambiar contraseña', config('app.frontend_url').'/restablecer?'.http_build_query(['token' => $token, 'email' => $user->email]))
            ->line('El enlace vence en 60 minutos. Si no lo solicitó, ignore este mensaje.')->salutation(config('app.name')));
    }
}
