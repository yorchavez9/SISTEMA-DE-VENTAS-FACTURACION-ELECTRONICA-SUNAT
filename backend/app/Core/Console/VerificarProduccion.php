<?php

namespace App\Core\Console;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Revisión antes de publicar: lo que el .env del servidor debe tener para operar seguro. Solo lee la configuración;
 * no muestra valores secretos. Sale con error si falta algo obligatorio (sirve en el script de despliegue).
 */
final class VerificarProduccion extends Command
{
    protected $signature = 'sistema:verificar-produccion';

    protected $description = 'Revisa que la configuración del servidor esté lista para producción';

    /** @var list<array{string, string, string}> */
    private array $filas = [];

    private int $errores = 0;

    public function handle(): int
    {
        // Laravel reutiliza la instancia del comando: cada ejecución empieza limpia.
        [$this->filas, $this->errores] = [[], 0];
        $https = fn (string $url) => str_starts_with($url, 'https://');

        $this->revisar(app()->isProduction(), 'APP_ENV=production', 'Con otro entorno se omiten protecciones (token de instalación, cookies).');
        $this->revisar(! config('app.debug'), 'APP_DEBUG=false', 'Con debug activo los errores muestran código y datos internos.');
        $this->revisar(filled(config('app.key')), 'APP_KEY definida', 'Ejecute php artisan key:generate (una sola vez: cambiarla impide leer lo cifrado).');
        $this->revisar($https((string) config('app.url')), 'APP_URL con https', 'Sin https las contraseñas y cookies viajan sin cifrar.');
        $this->revisar($https((string) config('app.frontend_url')), 'FRONTEND_URL con https', 'Los enlaces de los correos apuntan ahí.');
        $this->revisar((bool) config('session.secure'), 'Cookie de sesión solo por https', 'SESSION_SECURE_COOKIE=true o APP_URL con https.');
        $this->revisar((bool) config('session.encrypt'), 'SESSION_ENCRYPT=true', 'Cifra los datos de sesión guardados en la base.');
        $this->revisar(! in_array(config('logging.channels.single.level'), ['debug', 'info', 'notice'], true), 'LOG_LEVEL=warning o mayor', 'En debug el log crece rápido y guarda detalles de más.', aviso: true);
        $this->revisar(! in_array(config('mail.default'), ['log', 'array'], true), 'Correo real (MAIL_MAILER=smtp)', 'Sin correo no llegan la recuperación de contraseña, los avisos ni los comprobantes.');
        $this->revisar(config('queue.default') !== 'sync', 'Cola de trabajos (QUEUE_CONNECTION=database)', 'Con sync el envío a SUNAT se hace dentro de la petición del usuario. Requiere php artisan queue:work.', aviso: true);
        $this->revisar(config('services.sunat_api.allowed_hosts', []) !== [], 'SUNAT_API_ALLOWED_HOSTS definido', 'Limita a qué servidor puede conectarse la integración (anti-SSRF).');

        try {
            DB::connection()->getPdo();
            $superadmins = User::query()->where('es_superadmin', true)->get();
            $this->revisar(true, 'Conexión a la base de datos', '');
            if ($superadmins->isEmpty()) {
                $this->revisar(strlen((string) config('auth.instalacion_token')) >= 32, 'INSTALACION_TOKEN de 32+ caracteres', 'Protege la creación del primer superadmin en /instalacion.');
            } else {
                $this->revisar($superadmins->every(fn (User $u) => $u->tieneDosPasos()), 'Superadmin con dos pasos', 'Active la verificación en dos pasos del superadmin.');
                $this->revisar(blank(config('auth.instalacion_token')), 'INSTALACION_TOKEN vacío tras instalar', 'Ya no se usa: bórrelo del .env.', aviso: true);
            }
        } catch (Throwable) {
            $this->revisar(false, 'Conexión a la base de datos', 'Revise DB_HOST, DB_DATABASE, DB_USERNAME y DB_PASSWORD.');
        }
        $this->revisar(app()->configurationIsCached(), 'Configuración en caché (php artisan optimize)', 'Más rápido y evita leer el .env en cada petición.', aviso: true);

        $this->table(['', 'Revisión', 'Qué hacer'], $this->filas);
        if ($this->errores > 0) {
            $this->error("Faltan {$this->errores} puntos obligatorios.");

            return self::FAILURE;
        }
        $this->info('Lista para producción.');

        return self::SUCCESS;
    }

    private function revisar(bool $ok, string $titulo, string $ayuda, bool $aviso = false): void
    {
        if (! $ok && ! $aviso) {
            $this->errores++;
        }
        $this->filas[] = [$ok ? 'OK' : ($aviso ? 'AVISO' : 'FALTA'), $titulo, $ok ? '' : $ayuda];
    }
}
