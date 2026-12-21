# Sistema de Ventas y Facturación Electrónica SUNAT (SaaS)

Plan maestro: [`docs/PLAN_MAESTRO.md`](docs/PLAN_MAESTRO.md).

| Carpeta | Stack |
|---|---|
| `backend/` | Laravel 13 · PHP 8.3 · MySQL 8 · Sanctum (SPA) · spatie/permission (teams = empresa) · spatie/activitylog |
| `frontend/` | React 19 · Vite · TypeScript · Tailwind 4 · shadcn/ui · TanStack Query/Table · React Hook Form + Zod |

## Desarrollo local (Laragon)

```bash
# Backend
cd backend
composer install
cp .env.example .env && php artisan key:generate   # DB_DATABASE=sistema_ventas (MySQL)
php artisan migrate --seed                           # permisos + datos demo
php artisan serve --port=8000
php artisan queue:work                               # otra terminal: envía los comprobantes a SUNAT
php artisan schedule:work                            # otra terminal: retoma los envíos que quedaron pendientes

# Frontend (otra terminal)
cd frontend
npm install
npm run dev                                          # http://localhost:5173 (proxy /api y /sanctum → :8000)
```

Usuarios demo (contraseña `Password123`): `admin@demo.test` (propietario, 2 empresas), `vendedor@demo.test` (rol Vendedor), `superadmin@sistema.test` (plataforma, panel en F1).

Pruebas: `cd backend && php artisan test` · Calidad: `vendor/bin/pint`, `cd frontend && npm run lint && npm run build`.

Tras cambiar `backend/config/permisos.php`: `php artisan permisos:sincronizar`.

## Convenciones

- **Multiempresa**: todo modelo de negocio usa el trait `App\Core\Tenancy\BelongsToEmpresa` (scope por empresa activa, falla cerrado sin contexto). La empresa activa viaja en la cabecera `X-Empresa-Id`.
- **Permisos**: `modulo.accion` (catálogo en `config/permisos.php`); rutas con `can:`; en React `<Can permiso>` / `RequirePermiso`.
- **Listados**: `?search=&sort=campo|-campo&page=&per_page=` (`App\Core\Http\ListQuery`) + `<DataTable>` en el frontend.
- **Idempotencia**: POST críticos con middleware `idempotente` y cabecera `Idempotency-Key`.
- **API SUNAT**: solo vía `App\Integrations\SunatApi\SunatApiFactory` (credenciales por empresa, URL validada anti-SSRF, log sanitizado en `integracion_logs`).
