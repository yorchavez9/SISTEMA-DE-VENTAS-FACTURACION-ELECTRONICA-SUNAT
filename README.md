# Sistema de Ventas y Facturación Electrónica SUNAT (SaaS)

Manual de usuario: [`docs/MANUAL_USUARIO.md`](docs/MANUAL_USUARIO.md) · Cómo funciona el sistema: [`docs/SISTEMA.md`](docs/SISTEMA.md) · Plan maestro: [`docs/PLAN_MAESTRO.md`](docs/PLAN_MAESTRO.md) · Producción: [`docs/DESPLIEGUE.md`](docs/DESPLIEGUE.md).

| Carpeta | Stack |
|---|---|
| `backend/` | Laravel 13 · PHP 8.3 · MySQL 8 · Sanctum (SPA) · spatie/permission (teams = empresa) · spatie/activitylog |
| `frontend/` | React 19 · Vite · TypeScript · Tailwind 4 · shadcn/ui · TanStack Query/Table · React Hook Form + Zod |

## Desarrollo local (Laragon)

```bash
# Backend
cd backend
composer install
cp .env.example .env && php artisan key:generate   # DB_DATABASE=sistema_ventas (MySQL); QUEUE_CONNECTION=sync: los envíos a la API van en la misma petición
php artisan migrate --seed                           # permisos, planes y tasas tributarias (sin empresas)
php artisan serve --port=8000

# Frontend (otra terminal)
cd frontend
npm install
npm run dev                                          # http://localhost:5173 (proxy /api y /sanctum → :8000)
```

Sin datos de ejemplo: la cuenta, la empresa y su configuración se crean desde el registro (`/registro`). Para probar ventas con un catálogo listo (categorías, marcas, 30 productos y servicios con stock inicial en el almacén principal), fuera de producción: `DEMO_RUC=<ruc> php artisan db:seed --class=DemoVentasSeeder` (se puede repetir sin duplicar). El superadmin del panel de plataforma se crea la primera vez que se abre el sistema (pantalla `/instalacion`, solo mientras no exista ninguno; en producción pide el `INSTALACION_TOKEN` del `.env`).

Producción: ver [docs/DESPLIEGUE.md](docs/DESPLIEGUE.md) y comprobar con `php artisan sistema:verificar-produccion`.

Pruebas: `cd backend && php artisan test` · Calidad: `vendor/bin/pint`, `cd frontend && npm run lint && npm run build`.

Tras cambiar `backend/config/permisos.php`: `php artisan permisos:sincronizar`.

## Convenciones

- **Multiempresa**: todo modelo de negocio usa el trait `App\Core\Tenancy\BelongsToEmpresa` (scope por empresa activa, falla cerrado sin contexto). La empresa activa viaja en la cabecera `X-Empresa-Id`.
- **Permisos**: `modulo.accion` (catálogo en `config/permisos.php`); rutas con `can:`; en React `<Can permiso>` / `RequirePermiso`.
- **Listados**: `?search=&sort=campo|-campo&page=&per_page=` (`App\Core\Http\ListQuery`) + `<DataTable>` en el frontend.
- **Idempotencia**: POST críticos con middleware `idempotente` y cabecera `Idempotency-Key`.
- **API SUNAT**: solo vía `App\Integrations\SunatApi\SunatApiFactory` (credenciales por empresa, URL validada anti-SSRF, log sanitizado en `integracion_logs`).
