# Documentación del sistema

**Sistema de Ventas y Facturación Electrónica SUNAT (SaaS)**

| | |
|---|---|
| Versión del documento | 1.0 · 24/12/2026 |
| Alcance | Funcionamiento del sistema construido: arquitectura, módulos, flujos, seguridad y operación |
| Público | Desarrolladores, soporte técnico y responsables de producto |
| Documentos relacionados | [`MANUAL_USUARIO.md`](MANUAL_USUARIO.md) (uso, pantalla por pantalla) · [`PLAN_MAESTRO.md`](PLAN_MAESTRO.md) (diseño, decisiones y análisis de la API) · [`DESPLIEGUE.md`](DESPLIEGUE.md) (producción) · [`README.md`](../README.md) (arranque local) |

> Este documento describe **cómo funciona** el sistema. El *porqué* de cada decisión está en el plan maestro, y los pasos de instalación en producción, en la guía de despliegue. Si cambia el comportamiento de un módulo, actualice su sección aquí y anote el cambio en el [historial](#16-historial-del-documento).

---

## Índice

1. [Visión general](#1-visión-general)
2. [Arquitectura](#2-arquitectura)
3. [Modelo SaaS y multiempresa](#3-modelo-saas-y-multiempresa)
4. [Autenticación y sesión](#4-autenticación-y-sesión)
5. [Roles y permisos](#5-roles-y-permisos)
6. [Integración con la API de facturación](#6-integración-con-la-api-de-facturación)
7. [Módulos funcionales](#7-módulos-funcionales)
8. [Flujos principales](#8-flujos-principales)
9. [Estados de los documentos](#9-estados-de-los-documentos)
10. [Tareas programadas y colas](#10-tareas-programadas-y-colas)
11. [Seguridad](#11-seguridad)
12. [Frontend](#12-frontend)
13. [Convenciones de desarrollo](#13-convenciones-de-desarrollo)
14. [Pruebas y calidad](#14-pruebas-y-calidad)
15. [Operación y soporte](#15-operación-y-soporte)
16. [Historial del documento](#16-historial-del-documento)
17. [Glosario](#17-glosario)

---

## 1. Visión general

Es una plataforma web en la que **cada cliente (cuenta) administra una o varias empresas con RUC** y opera con ellas su negocio: ventas, punto de venta, compras, inventario, caja, cuentas por cobrar y pagar, reportes y facturación electrónica ante SUNAT.

La facturación electrónica no se hace directamente contra SUNAT. Pasa por una **API de facturación externa**, y **cada empresa usa sus propias credenciales** de esa API. La plataforma no tiene credenciales globales.

**Principios de funcionamiento**

- **El sistema es la fuente de verdad.** Toda operación se guarda primero en la base de datos local, en una transacción. El envío a la API va después y nunca bloquea la venta.
- **Aislamiento por empresa.** Cada dato de negocio pertenece a una empresa, y ningún usuario ve datos de otra.
- **Sin stock negativo.** Ninguna salida de inventario puede dejar un almacén por debajo de cero.
- **Trazabilidad.** Los cambios relevantes quedan en la auditoría, y cada llamada a la API, en un log sanitizado (sin secretos).

---

## 2. Arquitectura

### 2.1 Vista de componentes

```mermaid
flowchart LR
  U[Navegador<br/>React SPA] -- HTTPS JSON<br/>cookie de sesión + X-Empresa-Id --> B[Laravel API REST<br/>/api]
  B --> DB[(MySQL 8)]
  B --> Q[[Cola de trabajos]]
  Q --> B
  S[Scheduler<br/>cron] --> B
  B -- X-Api-Key / Secret<br/>por empresa --> API[API de facturación<br/>externa]
  API --> SUNAT[(SUNAT)]
  B -- consulta DNI/RUC --> AP[Servicio de consulta<br/>DNI/RUC]
  B -- SMTP --> M[Correo]
```

| Capa | Tecnología |
|---|---|
| Frontend | React 19, TypeScript, Vite, Tailwind 4, shadcn/ui, TanStack Query y Table, React Hook Form + Zod, Recharts |
| Backend | Laravel 13, PHP 8.3, Sanctum (SPA por cookie), spatie/laravel-permission (teams = empresa), spatie/laravel-activitylog |
| Datos | MySQL 8 (InnoDB, utf8mb4, `DECIMAL` para dinero) |
| Asíncrono | Colas de Laravel (`sync` en desarrollo; base de datos o Redis en producción) y Scheduler |

### 2.2 Estilo arquitectónico

Es un **monolito modular**: una sola aplicación con módulos de dominio independientes, sin microservicios.

```
backend/app/
├── Core/              Infraestructura transversal
│   ├── Tenancy/       EmpresaContext, BelongsToEmpresa, EmpresaScope, ResolveEmpresa
│   ├── Http/          ListQuery, cabeceras de seguridad, cuenta vigente, superadmin, impersonación
│   ├── Idempotency/   Middleware Idempotency-Key
│   ├── Rules/         Reglas de validación compartidas (RucValido)
│   └── Console/       sistema:verificar-produccion
├── Integrations/
│   ├── SunatApi/      Cliente HTTP, fábrica por empresa, clasificación de respuestas, sanitizador, recursos
│   └── ApisPeru/      Consulta DNI/RUC
├── Models/            Modelos Eloquent (compartidos por los módulos)
└── Modules/<Módulo>/
    ├── Http/          Controllers delgados, FormRequests, Resources
    ├── Services/      Casos de uso (una responsabilidad por clase)
    ├── Actions/       Operaciones puntuales reutilizables
    ├── Jobs/          Trabajos en cola (envíos a la API)
    ├── Support/       Ayudantes del dominio (calculadoras, validadores)
    └── Console/       Comandos programados
```

**Reglas de dependencia**

- Los *controllers* solo validan, autorizan y delegan en un *Service*.
- Los *Services* contienen la lógica de negocio y abren las transacciones.
- Solo `Integrations/SunatApi` habla con la API externa; los módulos usan sus recursos (`ComprobanteApi`, `GuiaApi`, etc.).
- `Core` no depende de ningún módulo.

### 2.3 Estructura del frontend

```
frontend/src/
├── app/               router.tsx (rutas y carga diferida), navigation.ts (menú), layout/
├── components/ui/     Componentes shadcn/ui
├── components/shared/ DataTable, PageHeader, FormDialog, ConfirmDialog, VisorPdf, ...
├── features/<módulo>/ Páginas, diálogos y api.ts (consultas TanStack Query) de cada módulo
├── hooks/             Hooks genéricos
└── lib/               http.ts (axios), format.ts, errors.ts, impresion.ts, utils.ts
```

---

## 3. Modelo SaaS y multiempresa

### 3.1 Jerarquía

```mermaid
flowchart TD
  P[Plataforma<br/>superadmin] --> C1[Cuenta<br/>suscriptor + plan]
  C1 --> E1[Empresa A<br/>RUC]
  C1 --> E2[Empresa B<br/>RUC]
  E1 --> S1[Sucursal] --> A1[Almacenes] & K1[Cajas]
  E1 --> U1[Usuarios con rol<br/>por empresa]
```

- **Plataforma:** el superadmin administra cuentas, planes, suscripciones, pagos y las tablas tributarias generales. Puede entrar como soporte a una cuenta (impersonación con tiempo limitado y auditada).
- **Cuenta:** el suscriptor. Tiene un plan con límites (empresas, usuarios, sucursales, comprobantes por mes y módulos habilitados) y un estado de suscripción.
- **Empresa:** un RUC, con su configuración tributaria y su propia conexión a la API de facturación.
- **Sucursal → almacenes y cajas:** una sucursal se corresponde con un establecimiento SUNAT (`cod_local`).

### 3.2 Alta de una cuenta

1. **Primera instalación:** mientras no exista ningún superadmin, `/instalacion` permite crearlo. En producción exige el `INSTALACION_TOKEN` del `.env`.
2. **Registro público (`/registro`):** crea la cuenta en periodo de prueba, el usuario propietario y su primera empresa. A la empresa se le crean la organización inicial (sucursal, almacén y caja) y los roles base.
3. **Verificación del correo:** se hace con un enlace firmado.
4. **Facturación electrónica:** el cliente la configura en **Configuración ▸ Facturación electrónica**. Mientras no esté verificada, no puede emitir comprobantes electrónicos, pero sí usar el resto del sistema.

### 3.3 Suscripción y límites

| Mecanismo | Dónde | Efecto |
|---|---|---|
| `EnsureCuentaVigente` (middleware `vigente`) | Rutas de negocio | Una cuenta vencida o suspendida queda en solo lectura. Las descargas de XML, CDR y PDF nunca se bloquean |
| `LimitesPlan` | Alta de empresas, usuarios, sucursales y emisión | Rechaza la operación al superar el plan |
| `ModulosPlan` | Menú y rutas | Oculta y bloquea los módulos opcionales no incluidos (`pos`, `cotizaciones`, `compras`, `guias`, `cuentas`, `reportes`, `sire`) |

### 3.4 Aislamiento de datos

Toda la información está en una sola base de datos con esquema compartido, y cada tabla de negocio lleva `empresa_id`.

```mermaid
sequenceDiagram
  participant F as Frontend
  participant R as ResolveEmpresa
  participant Ctx as EmpresaContext
  participant M as Modelo (BelongsToEmpresa)
  F->>R: Petición + X-Empresa-Id
  R->>R: ¿El usuario pertenece a esa empresa y está activo en ella?
  R->>Ctx: Fija la empresa activa
  R->>R: setPermissionsTeamId(empresa)
  F->>M: Consulta o creación
  M->>Ctx: Scope global: WHERE empresa_id = activa
  Note over M: Sin contexto la consulta falla cerrada<br/>(SinEmpresaActivaException → 403)
```

- `BelongsToEmpresa` añade el filtro global y asigna `empresa_id` al crear.
- El *route model binding* respeta el filtro, así que un id de otra empresa responde 404.
- Las validaciones `exists`/`unique` se filtran por empresa.
- Cada trabajo en cola recibe el `empresa_id` y restablece el contexto antes de ejecutarse.

---

## 4. Autenticación y sesión

| Aspecto | Funcionamiento |
|---|---|
| Mecanismo | Sanctum en modo SPA: cookie de sesión HttpOnly + token CSRF (`/sanctum/csrf-cookie`) |
| Inicio de sesión | Correo y contraseña, con límite de intentos (`throttle:login`) |
| Dos pasos (2FA) | Opcional por usuario (TOTP y códigos de recuperación). Un administrador puede quitarlo a otro usuario confirmando su propia contraseña |
| Recuperar contraseña | `/olvide` envía un enlace por correo; `/restablecer` fija la nueva contraseña |
| Usuario inactivo | El middleware `activo` corta la sesión de un usuario desactivado |
| Superadmin olvidado | Comando `php artisan superadmin:recuperar {email}` |
| Empresa activa | Selector en la cabecera; el frontend envía `X-Empresa-Id` en cada petición |

---

## 5. Roles y permisos

- **Modelo:** RBAC por empresa (spatie/permission con *teams* = empresa). Un mismo usuario puede tener roles distintos en cada empresa.
- **Catálogo:** `backend/config/permisos.php`, con permisos de la forma `modulo.accion` (por ejemplo `ventas.crear`, `caja.cerrar`, `facturacion.consultas`).
- **Backend:** las rutas usan `can:modulo.accion`. El rol `Administrador` tiene acceso total (`Gate::before`) y no se puede editar ni eliminar.
- **Frontend:** `<Can permiso>` y `RequirePermiso` ocultan acciones y rutas. Es solo presentación: la autorización real la decide el backend.

**Roles base creados en cada empresa nueva**

| Rol | Enfoque |
|---|---|
| Administrador | Todo |
| Vendedor | Ventas, POS, cotizaciones, clientes, consulta de productos y stock |
| Cajero | POS, ventas, caja (abrir, cerrar, movimientos) y cobranzas |
| Almacenero | Productos, inventario (ajustes, transferencias, inventario físico), guías y consulta de compras |
| Contador | Lectura amplia, reportes comerciales y tributarios, SIRE, consultas SUNAT y auditoría |

> Tras cambiar `config/permisos.php`, ejecute `php artisan permisos:sincronizar`.

---

## 6. Integración con la API de facturación

### 6.1 Componentes

| Clase | Responsabilidad |
|---|---|
| `SunatApiFactory` | Construye el cliente con la URL y las credenciales **de la empresa activa** |
| `UrlGuard` | Valida la URL base (anti-SSRF y lista `SUNAT_API_ALLOWED_HOSTS`) |
| `SunatApiClient` | Hace las llamadas HTTP con timeout (`SUNAT_API_TIMEOUT`) y registra cada una en `integracion_logs` |
| `Sanitizador` | Quita claves, secretos y certificados antes de guardar el log |
| `ResultadoApi` | Clasifica cada respuesta (tabla 6.2) |
| `Resources/*Api` | Un recurso por dominio: `ComprobanteApi`, `ResumenApi`, `BajaApi`, `GuiaApi`, `RetencionApi`, `PercepcionApi`, `ReversionApi`, `LiquidacionApi`, `ConsultaCpeApi`, `ReporteApi`, `SireApi`, `EmpresaApi`, `OrganizacionApi`, `DocumentoInternoApi`, `CatalogoApi` |

### 6.2 Clasificación de respuestas

| Resultado | Señal | Qué hace el sistema |
|---|---|---|
| `Ok` | 2xx sin `estado=error` | Guarda el id de la API y el estado SUNAT |
| `Validacion` | 400, 422 o `estado=error` | Error definitivo: muestra el motivo y no reintenta |
| `Duplicado` | 409 | Definitivo; se revisa el documento existente |
| `Credenciales` | 401, 403 | Avisa que hay que revisar la conexión en Configuración |
| `Cupo` | `codigo_error` `limite_alcanzado` o `suscripcion_vencida`, o 402 | Avisa que se alcanzó el límite del plan de la API; el documento sigue válido en el sistema |
| `NoEncontrado` | 404 | Según el caso: el documento no existe en la API |
| `Transitorio` | 408, 429, 5xx, timeout | Se reintenta más tarde (cola y tarea `ventas:pendientes`) |

### 6.3 Configuración por empresa

Se hace en **Configuración ▸ Facturación electrónica**, por pasos:

1. **Conexión:** URL base, `api_key` y `api_secret`. Se verifica que el RUC que devuelve la API sea el de la empresa.
2. **Datos SUNAT:** usuario y clave SOL, certificado y entorno (beta o producción). **Estos datos se envían a la API y no se guardan en el sistema.**
3. **Régimen tributario:** régimen, agentes de retención y percepción, y cuenta de detracciones.
4. **Plan:** uso del plan de la API.

Las credenciales (`api_key`, `api_secret`, token de consulta) se guardan **cifradas**. Nunca se devuelven en las respuestas ni se escriben en los logs.

### 6.4 Copia de documentos internos

Las cotizaciones y notas de venta se guardan en el sistema, que es su fuente de verdad. Además se registra una copia en la API (`DocumentoInternoApi`). Si esa copia falla, el documento sigue siendo válido: la pantalla lo indica con un aviso neutro y no bloquea nada.

---

## 7. Módulos funcionales

| Módulo (backend) | Pantallas | Qué hace |
|---|---|---|
| Auth | `/login`, `/registro`, `/olvide`, `/restablecer`, `/cuenta`, `/seguridad` | Sesión, 2FA, perfil, recuperación de contraseña |
| Saas | `/plataforma` | Cuentas, planes, suscripciones, pagos, impersonación (superadmin) |
| Empresas | Configuración ▸ Empresa, Facturación electrónica | Datos fiscales, logo, integración con la API, régimen |
| Organizacion | Configuración ▸ Sucursales | Sucursales, almacenes y cajas, sincronizadas con la API |
| Seguridad | Configuración ▸ Usuarios, Roles | Usuarios por empresa, roles y permisos |
| Terceros | Clientes y proveedores | Clientes y proveedores en una sola tabla con roles; consulta DNI/RUC |
| Catalogo | Inventario ▸ Productos | Productos y servicios, categorías, marcas, unidades, listas de precios, imágenes, catálogos SUNAT |
| Inventario | Inventario ▸ Stock, Movimientos | Stock por almacén, kardex valorizado (costo promedio), ajustes, transferencias, inventario físico |
| Importacion | Importar desde Excel | Carga masiva de productos, clientes y stock |
| Ventas | Ventas, POS, Facturación SUNAT | Comprobantes (01, 03, 07, 08), notas de venta, cotizaciones, anticipos, resúmenes diarios, bajas, correo del comprobante |
| Guias | Ventas ▸ Guías | Guías de remisión remitente |
| Compras | Compras, Órdenes, Liquidaciones | Registro de compras (con validación del CPE), órdenes de compra, liquidaciones de compra (04) |
| Cuentas | Cuentas ▸ Por cobrar / Por pagar; Facturación ▸ Retenciones, Percepciones | Cuotas, cobros, pagos, estado de cuenta, retenciones, percepciones y reversiones |
| Caja | Caja, Cuentas bancarias | Turnos (apertura y cierre con arqueo), ingresos y egresos, métodos de pago |
| Reportes | Dashboard, Reportes comerciales y tributarios | Tablero, ventas, compras, caja, inventario, kardex SUNAT y reportes tributarios de la API |
| Sire | Compras ▸ SIRE | Registro de compras electrónico vía API |
| Auditoria | Configuración ▸ Auditoría | Bitácora de cambios y logs de integración |

---

## 8. Flujos principales

### 8.1 Venta (formulario o POS)

```mermaid
sequenceDiagram
  autonumber
  participant UI as Frontend
  participant RV as RegistrarVenta
  participant DB as MySQL
  participant J as Job EmitirComprobante
  participant API as API de facturación
  UI->>RV: POST venta (Idempotency-Key)
  RV->>RV: PreparadorVenta + CalculadoraComprobante (totales, IGV, descuentos)
  RV->>RV: ¿La emisión electrónica está habilitada?
  rect rgb(240,240,240)
  Note over RV,DB: Una sola transacción
  RV->>DB: Bloquea la serie → siguiente correlativo
  RV->>DB: Comprobante + ítems + cuotas/anticipos (sunat_estado = por_enviar)
  RV->>DB: Kardex: salida por ítem (bloquea el stock; sin negativos)
  RV->>DB: Caja (contado) o cuenta por cobrar (crédito)
  end
  RV-->>UI: 201 Comprobante registrado
  RV->>J: Encola el envío (después del commit)
  J->>API: Crear comprobante
  API-->>J: Respuesta
  J->>DB: Guarda el id de la API y el estado (aceptado / rechazado / pendiente / error)
```

- **Idempotencia:** un doble clic o un reintento de red con la misma `Idempotency-Key` devuelve la misma respuesta sin crear otra venta.
- **Si la API no responde,** la venta ya está guardada. El trabajo queda pendiente y la tarea `ventas:pendientes` lo retoma.
- **Desde una cotización:** se bloquea la cotización y se marca como convertida dentro de la misma transacción.
- **Nota de venta:** usa una numeración interna por empresa y no se envía a SUNAT. Después puede convertirse en boleta o factura sin volver a descontar stock.

### 8.2 Boletas: envío individual o por resumen diario

- **Individual:** la boleta se envía sola, igual que una factura.
- **Resumen diario:** queda `pendiente`. A las 23:30 se ejecuta `ventas:resumenes`, que agrupa las boletas por fecha y envía el resumen. También puede enviarse a mano en **Facturación ▸ Resúmenes diarios**.
- El estado del resumen se consulta hasta obtener la respuesta de SUNAT, y cada boleta toma ese estado.

### 8.3 Corrección de un rechazado

El comprobante se abre en `ventas/comprobantes/:id/corregir`. Al guardar:

1. En una transacción, se revierten y vuelven a aplicar el kardex y la cuenta por cobrar.
2. Se reenvía el comprobante a la API.

### 8.4 Anulación

```mermaid
flowchart TD
  A[Anular comprobante] --> B{¿Aceptado por SUNAT?}
  B -- No --> L[Anulación local<br/>revierte stock, caja y CxC]
  B -- Sí --> N{¿Tiene notas de crédito o débito?}
  N -- Sí --> X[No se puede dar de baja]
  N -- No --> P{¿Dentro de 7 días?}
  P -- No --> NC[Emitir nota de crédito]
  P -- Sí --> T{¿Tipo?}
  T -- Factura --> RA[Comunicación de baja]
  T -- Boleta --> RC[Resumen diario de anulación]
  RA & RC --> E[Al aceptarse:<br/>reversión de stock, caja y CxC]
```

- Una boleta no puede darse de baja si hay boletas de la misma fecha esperando su resumen: primero debe enviarse ese resumen.
- Una nota de crédito de factura que devolvió mercadería o dinero no puede darse de baja.

### 8.5 Notas de crédito y débito

- **Nota de crédito:** parte del comprobante original con sus ítems precargados. Según el motivo, devuelve stock, reduce la cuenta por cobrar o devuelve dinero por caja.
- **Nota de débito:** incrementa la cuenta por cobrar (mora, aumento de valor, penalidad).

### 8.6 Compras

1. Se registra el comprobante del proveedor. Opcionalmente se valida su existencia ante SUNAT (consulta CPE).
2. Entra la mercadería al kardex al costo promedio.
3. Se genera la cuenta por pagar, o el egreso de caja si es al contado.
4. **Liquidación de compra (tipo 04):** para proveedores sin RUC. Se emite por la API y también ingresa stock.
5. **Retención:** si la empresa es agente de retención, al pagar se genera el comprobante de retención (3 %).

### 8.7 Caja

- Un turno abierto es obligatorio para cobrar en efectivo en el POS.
- Cada cobro o pago genera un movimiento de caja. El efectivo cuenta para el arqueo; la tarjeta, la transferencia y las billeteras digitales van a una cuenta bancaria.
- Al cerrar el turno se compara lo declarado con lo calculado, y la diferencia queda registrada.

### 8.8 Guías de remisión

Pueden generarse desde una venta, como transferencia entre almacenes o en forma manual. Se envían a la API y su estado se consulta después (SUNAT responde con un ticket). Requieren las credenciales GRE de la empresa.

---

## 9. Estados de los documentos

### 9.1 Estado SUNAT de un comprobante (`sunat_estado`)

```mermaid
stateDiagram-v2
  [*] --> por_enviar: Registrado
  por_enviar --> pendiente: Boleta para resumen o envío diferido
  por_enviar --> enviado: API recibió
  por_enviar --> error: Validación, credenciales o cupo
  pendiente --> enviado: Resumen o envío
  enviado --> aceptado
  enviado --> rechazado
  rechazado --> por_enviar: Corrección
  error --> por_enviar: Reintento o corrección
  aceptado --> anulado: Baja o resumen de anulación aceptado
  por_enviar --> anulado: Anulación local
  aceptado --> [*]
```

| Estado | Significado |
|---|---|
| `interno` | Documento que no va a SUNAT (nota de venta) |
| `por_enviar` | Guardado, todavía sin respuesta de la API |
| `pendiente` | Registrado en la API, a la espera de envío (resumen diario o envío diferido) |
| `enviado` | SUNAT lo recibió y aún no responde |
| `aceptado` / `rechazado` | Respuesta final de SUNAT |
| `error` | La API lo rechazó antes de SUNAT (datos, credenciales o cupo) |
| `anulado` | Anulado localmente o por una vía tributaria aceptada |

Los resúmenes diarios, bajas, retenciones, percepciones, reversiones, guías y liquidaciones tienen su propio ciclo con estados equivalentes (`EN_CURSO`, `aceptado`, `rechazado`).

---

## 10. Tareas programadas y colas

### 10.1 Scheduler (`routes/console.php`)

| Comando | Frecuencia | Qué hace |
|---|---|---|
| `ventas:resumenes` | Diario, 23:30 | Genera y envía los resúmenes diarios de boletas pendientes |
| `ventas:pendientes` | Cada 10 minutos | Reencola los comprobantes, resúmenes, bajas, retenciones y percepciones sin respuesta desde hace más de 10 minutos (los resúmenes, hasta 8 días atrás) |

En producción se necesita el cron `* * * * * php artisan schedule:run` (ver [`DESPLIEGUE.md`](DESPLIEGUE.md)).

### 10.2 Trabajos en cola

| Job | Módulo |
|---|---|
| `EmitirComprobante` | Ventas (5 intentos; `WithoutOverlapping` por comprobante) |
| `ProcesarResumen`, `ProcesarBaja` | Ventas |
| `ProcesarGuia` | Guías |
| `ProcesarLiquidacion` | Compras |
| `ProcesarRetencion`, `ProcesarPercepcion`, `ProcesarReversion`, `ProcesarComprobanteTributario` | Cuentas |

Cada trabajo recibe el `empresa_id` y fija el contexto antes de operar. Con `QUEUE_CONNECTION=sync` (desarrollo), el envío se ejecuta dentro de la misma petición.

### 10.3 Otros comandos

| Comando | Uso |
|---|---|
| `sistema:verificar-produccion` | Revisa la configuración antes de publicar (debug, HTTPS, cookies, colas, correo, etc.) |
| `permisos:sincronizar` | Aplica los cambios de `config/permisos.php` |
| `superadmin:recuperar {email}` | Recupera el acceso del superadmin |

---

## 11. Seguridad

| Control | Implementación |
|---|---|
| Sesión | Cookies HttpOnly y SameSite, CSRF, sesión con expiración, 2FA opcional |
| Autorización | `can:modulo.accion` en cada ruta; aislamiento por empresa (sección 3.4) |
| Límites de peticiones | `throttleApi` general, y límites específicos para login, 2FA, importación y catálogos |
| Cabeceras | `CabecerasSeguridad` (nosniff, frame, referrer, etc.) |
| Secretos | Cast `encrypted`; nunca en respuestas ni en logs (`Sanitizador`) |
| Datos SUNAT | Usuario/clave SOL y certificado: se envían a la API y **no se guardan** |
| SSRF | `UrlGuard` y lista de hosts permitidos para la URL de la API |
| Impersonación | Solo el superadmin, con tiempo limitado (`IMPERSONACION_MINUTOS`), acciones restringidas (`LimitarImpersonacion`) y auditada |
| Instalación | `/instalacion` solo mientras no exista ningún superadmin; en producción exige `INSTALACION_TOKEN` |
| Idempotencia | `Idempotency-Key` en las operaciones críticas (ventas, cobros, pagos, altas) |
| Auditoría | spatie/activitylog: modelos maestros con `LogsActivity` (empresa, terceros, usuarios, catálogo, organización) y registros explícitos en los servicios de cada módulo (ventas, caja, compras, etc.); llamadas a la API en `integracion_logs` |

El detalle de la auditoría de seguridad (24/12/2026) está en [`PLAN_MAESTRO.md`](PLAN_MAESTRO.md#auditoría-de-seguridad-2026-12-24).

---

## 12. Frontend

### 12.1 Datos y estado

- **`lib/http.ts`:** instancia de axios con `withCredentials`. Añade `X-Empresa-Id` y genera las `Idempotency-Key`.
- **TanStack Query:** cada `features/<módulo>/api.ts` define sus consultas y mutaciones. Una mutación invalida las consultas afectadas.
- **Formularios:** React Hook Form + Zod. Los errores 422 del backend se muestran en cada campo (`lib/errors.ts`).

### 12.2 Patrones de pantalla

| Patrón | Componente |
|---|---|
| Listados | `DataTable`: búsqueda, orden y paginación en el servidor (`?search=&sort=&page=&per_page=`); oculta las columnas que no caben y permite expandir la fila |
| Formularios en diálogo | `FormDialog` (acciones fijas al pie) |
| Confirmaciones | `ConfirmDialog` y `ContrasenaConfirmDialog` (acciones sensibles) |
| Encabezado de página | `PageHeader` |
| PDF | `VisorPdf`, cargado en diferido |
| Estados vacíos y errores | Vacío con icono; búsqueda sin resultados con opción de limpiar; página 404 propia |

### 12.3 Rendimiento

- Las páginas se cargan en diferido (`lazy` + `Suspense`), incluidas las de acceso.
- Los gráficos del tablero (`features/dashboard/graficos.tsx`) se descargan aparte, con esqueletos del mismo tamaño mientras llegan.
- El visor de PDF también se carga en diferido.

### 12.4 Diseño adaptable y accesibilidad

- Se adapta a celular, tablet y escritorio. Los formularios de configuración y las donas usan *container queries* (`@container`) para ajustarse al ancho real disponible junto a la barra lateral.
- Tiene tema claro y oscuro, con contraste de texto AA (≥ 4.5:1) en ambos.
- Los botones de icono, los buscadores y los controles tienen nombre accesible en español.

---

## 13. Convenciones de desarrollo

### 13.1 Backend

- **Modelo de negocio nuevo:** usa el trait `BelongsToEmpresa` y tiene una columna `empresa_id` indexada.
- **Listados:** `ListQuery::paginate` (búsqueda, orden y paginación estándar).
- **Dinero:** `DECIMAL(14,2)` en la base de datos; cálculos con precisión decimal (`BigDecimal`), nunca `float`.
- **Llamadas a la API:** solo a través de un recurso de `Integrations/SunatApi/Resources` obtenido con `SunatApiFactory`.
- **POST crítico:** middleware `idempotente`.
- **Formato:** `vendor/bin/pint`.

### 13.2 Frontend

- Un módulo nuevo vive en `features/<módulo>/` con su `api.ts`. Su ruta se añade en `app/router.tsx` (en diferido) y su entrada de menú en `app/navigation.ts`, con su permiso.
- Se usan los componentes compartidos (`DataTable`, `FormDialog`, `PageHeader`) antes de crear otros.
- Los textos visibles van en español. No se usan emojis ni degradados. El color primario es el acento.

### 13.3 Cómo añadir un módulo (lista de comprobación)

1. **Permisos:** añadir el módulo en `config/permisos.php` y ejecutar `php artisan permisos:sincronizar`. Si es opcional por plan, agregarlo también a `modulos_opcionales`.
2. **Migración:** con `empresa_id`, índices y claves foráneas.
3. **Modelo:** con `BelongsToEmpresa` y auditoría si corresponde.
4. **Backend:** `Modules/<Módulo>/` con `Http/` (controller, requests, resources) y `Services/`.
5. **Rutas:** en `routes/api.php`, dentro del grupo `auth:sanctum, activo, vigente, empresa`, con `can:`.
6. **Pruebas:** en `tests/Feature/<Módulo>/`, incluido un caso de aislamiento entre empresas.
7. **Frontend:** `features/<módulo>/`, ruta en diferido y entrada de menú con permiso.
8. **Documentación:** una fila en la sección 7 de este documento y su flujo en la sección 8, si lo tiene.

---

## 14. Pruebas y calidad

| Verificación | Comando |
|---|---|
| Pruebas backend (PHPUnit, 35 archivos en `tests/Feature` y `tests/Unit`) | `cd backend && php artisan test --compact` |
| Estilo PHP | `vendor/bin/pint --dirty` |
| Tipos TypeScript | `cd frontend && npx tsc --noEmit -p tsconfig.app.json` |
| Lint | `npm run lint` |
| Build | `npm run build` |

Las pruebas usan un cliente falso de la API: no hacen llamadas reales ni consumen el cupo.

---

## 15. Operación y soporte

### 15.1 Variables de entorno relevantes

| Variable | Uso |
|---|---|
| `APP_URL`, `FRONTEND_URL`, `SANCTUM_STATEFUL_DOMAINS`, `SESSION_DOMAIN` | Dominios de la SPA y de la API (cookies de sesión) |
| `QUEUE_CONNECTION` | `sync` en desarrollo; `database` o `redis` en producción, con un *worker* activo |
| `INSTALACION_TOKEN` | Protege `/instalacion` en producción |
| `IMPERSONACION_MINUTOS` | Duración máxima del acceso de soporte |
| `SUNAT_API_ALLOWED_HOSTS`, `SUNAT_API_TIMEOUT` | Hosts permitidos y tiempo de espera de la API de facturación |
| `MAIL_*` | Correo (verificación, recuperación de contraseña, envío de comprobantes) |

### 15.2 Diagnóstico frecuente

| Síntoma | Dónde mirar | Causa habitual |
|---|---|---|
| El comprobante queda en `por_enviar` | Facturación ▸ Monitor; Auditoría ▸ logs de integración | API caída o *worker*/cron detenido: `ventas:pendientes` lo retoma |
| "Se alcanzó el límite del plan de la API" | Configuración ▸ Facturación ▸ Plan | Cupo mensual de la API agotado: ampliar el plan |
| Error de credenciales de la API | Configuración ▸ Facturación ▸ Conexión | Clave regenerada o empresa distinta |
| Boletas `pendiente` al día siguiente | Facturación ▸ Resúmenes diarios | El cron no corrió a las 23:30: enviar el resumen a mano |
| "Sin copia en la API de facturación" (cotización o nota de venta) | Detalle del documento | Falló la copia en la API; el documento es válido localmente |
| No se puede dar de baja | Mensaje del diálogo | Fuera de plazo (usar nota de crédito), tiene notas, o hay boletas de esa fecha sin resumir |

### 15.3 Despliegue

Siga [`DESPLIEGUE.md`](DESPLIEGUE.md) y termine con `php artisan sistema:verificar-produccion`.

---

## 16. Historial del documento

| Versión | Fecha | Cambios |
|---|---|---|
| 1.0 | 24/12/2026 | Versión inicial |

---

## 17. Glosario

| Término | Definición |
|---|---|
| **API de facturación** | Servicio externo que firma y envía los documentos electrónicos a SUNAT |
| **CDR** | Constancia de recepción que devuelve SUNAT |
| **CPE** | Comprobante de pago electrónico |
| **Cuenta** | Suscriptor del SaaS; agrupa empresas y usuarios |
| **GRE** | Guía de remisión electrónica |
| **Kardex** | Registro valorizado de entradas y salidas de inventario |
| **NV** | Nota de venta (documento interno, no tributario) |
| **RA** | Comunicación de baja de facturas y notas |
| **RC** | Resumen diario de boletas (envío o anulación) |
| **SIRE** | Sistema Integrado de Registros Electrónicos de SUNAT |
| **SOL** | Clave SUNAT Operaciones en Línea |
| **SPOT / detracción** | Sistema de pago de obligaciones tributarias |
