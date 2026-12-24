# Despliegue en producción

Guía para publicar el sistema en un servidor Linux (Ubuntu/Debian) con Nginx, PHP-FPM y MySQL. Frontend y API van en el
**mismo dominio** (las cookies de sesión de Sanctum lo necesitan): Nginx sirve el frontend compilado y manda `/api` y
`/sanctum` a Laravel.

## 1. Requisitos

- PHP 8.3 (8.4 recomendado: permite actualizar `openspout`, ver PLAN_MAESTRO) con `bcmath`, `curl`, `gd`, `intl`,
  `mbstring`, `mysql`, `xml`, `zip`.
- MySQL 8, Nginx, Composer 2, Node 20+ (solo para compilar el frontend), Supervisor, certificado HTTPS (Let's Encrypt).

## 2. Primera instalación

```bash
cd /var/www/sistema
git clone <repositorio> .
cd backend
composer install --no-dev --optimize-autoloader
cp .env.example .env          # editar según la sección 3
php artisan key:generate      # UNA sola vez: cambiarla impide leer los datos cifrados
php artisan migrate --force
php artisan db:seed --force   # permisos, planes y tasas (no crea usuarios)
php artisan optimize
chown -R www-data:www-data storage bootstrap/cache

cd ../frontend
npm ci && npm run build       # genera frontend/dist
```

Después abra `https://su-dominio.pe/instalacion` y cree el superadmin con el `INSTALACION_TOKEN`. Al entrar, active la
verificación en dos pasos y borre `INSTALACION_TOKEN` del `.env` (`php artisan optimize` otra vez).

## 3. `.env` de producción

| Variable | Valor |
|---|---|
| `APP_ENV` / `APP_DEBUG` | `production` / `false` |
| `APP_URL` / `FRONTEND_URL` | `https://su-dominio.pe` (los dos iguales) |
| `SANCTUM_STATEFUL_DOMAINS` | `su-dominio.pe` |
| `SESSION_ENCRYPT` | `true` (la cookie pasa a ser solo https por `APP_URL`) |
| `LOG_LEVEL` | `warning` |
| `QUEUE_CONNECTION` | `database` (envíos a SUNAT en segundo plano) |
| `MAIL_*` | servidor SMTP real (recuperación de contraseña, avisos, comprobantes) |
| `SUNAT_API_ALLOWED_HOSTS` | host de su API de facturación |
| `INSTALACION_TOKEN` | 32+ caracteres al azar hasta crear el superadmin (`openssl rand -hex 32`) |
| `DB_*` | usuario de MySQL propio del sistema, no `root` |

Compruebe todo con:

```bash
php artisan sistema:verificar-produccion
```

Sale con error mientras falte algo obligatorio; úselo también en el script de despliegue.

## 4. Nginx

```nginx
server {
    listen 443 ssl http2;
    server_name su-dominio.pe;
    # ssl_certificate / ssl_certificate_key de Let's Encrypt

    root /var/www/sistema/frontend/dist;
    index index.html;
    client_max_body_size 10m;
    server_tokens off;

    # Cabeceras del frontend (la API pone las suyas).
    add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header X-Frame-Options "DENY" always;
    add_header Referrer-Policy "no-referrer" always;
    add_header Permissions-Policy "camera=(), microphone=(), geolocation=()" always;
    add_header Content-Security-Policy-Report-Only "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; frame-src 'self' blob:; worker-src 'self' blob:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'" always;

    location /assets/ {
        add_header Cache-Control "public, max-age=31536000, immutable";
        try_files $uri =404;
    }

    location ~ ^/(api|sanctum)/ {
        root /var/www/sistema/backend/public;
        try_files $uri /index.php?$query_string;
    }

    location = /index.php {
        root /var/www/sistema/backend/public;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root/index.php;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
    }

    location / {
        try_files $uri /index.html;
    }
}

server {
    listen 80;
    server_name su-dominio.pe;
    return 301 https://$host$request_uri;
}
```

**CSP:** empieza como `Content-Security-Policy-Report-Only`. Navegue el sistema (ventas, impresión, visor PDF,
configuración) con la consola del navegador abierta; si no aparecen avisos de «Content Security Policy», cambie el
nombre de la cabecera a `Content-Security-Policy` para que se aplique.

## 5. Cola y tareas programadas

Supervisor (`/etc/supervisor/conf.d/sistema-cola.conf`):

```ini
[program:sistema-cola]
command=php /var/www/sistema/backend/artisan queue:work --sleep=3 --tries=3 --max-time=3600
user=www-data
autostart=true
autorestart=true
stopwaitsecs=3600
stdout_logfile=/var/www/sistema/backend/storage/logs/cola.log
```

Cron de `www-data` (`crontab -u www-data -e`): resúmenes diarios y reintentos de comprobantes pendientes.

```cron
* * * * * php /var/www/sistema/backend/artisan schedule:run >> /dev/null 2>&1
```

## 6. Copias de seguridad

`backend/scripts/respaldo.sh` guarda la base de datos y los archivos (logos, iconos, fotos) y borra los de más de 30
días. Lee las credenciales de `~/.my.cnf` del usuario que lo ejecuta (permisos 600) o de `RESPALDO_MY_CNF=/ruta/archivo.cnf`, nunca de la línea de comandos. Escribe primero en un temporal: si algo falla no queda un respaldo a medias.

```cron
30 2 * * * /var/www/sistema/backend/scripts/respaldo.sh /var/backups/sistema >> /var/log/sistema-respaldo.log 2>&1
```

Guarde además una copia **fuera del servidor** (otro proveedor o almacenamiento de objetos) y **pruebe restaurarla**
cada cierto tiempo. Respalde también el `.env`: sin la misma `APP_KEY` los datos cifrados (credenciales SOL, tokens)
no se pueden leer.

## 7. Actualizar

```bash
cd /var/www/sistema && git pull
cd backend && composer install --no-dev --optimize-autoloader
php artisan down
php artisan migrate --force && php artisan permisos:sincronizar && php artisan optimize
php artisan queue:restart && php artisan up
cd ../frontend && npm ci && npm run build
php ../backend/artisan sistema:verificar-produccion
```

## 8. Acceso de emergencia

Superadmin sin contraseña ni teléfono: `php artisan superadmin:recuperar su-correo` en el servidor.
