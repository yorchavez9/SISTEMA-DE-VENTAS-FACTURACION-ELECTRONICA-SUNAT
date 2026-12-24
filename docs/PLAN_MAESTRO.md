# PLAN MAESTRO — Sistema de Ventas y Facturación Electrónica SUNAT Perú

> Documento rector para el desarrollo por etapas. Fuente de integración: colección Postman **"API FACTURACION SUNAT PERU"** (352 requests, 26 carpetas). Fecha: 2026-12-19. **Versión 1.1** — incorpora decisiones del negocio (§17).
> Convención: **API SUNAT** = API externa (`{base_url}` = `.../api/v1`). **API interna** = backend Laravel del sistema (`/api/...`).

---

## 0. Índice

1. Análisis de la API SUNAT
2. Inconsistencias, riesgos y requisitos faltantes
3. Arquitectura general
4. Módulos del sistema
5. Modelo de base de datos
6. Estructura backend y frontend
7. Endpoints internos
8. Flujos de negocio e integración SUNAT
9. Multiempresa y aislamiento
10. Interfaces y navegación
11. Validaciones comerciales y tributarias
12. Errores, reintentos e idempotencia
13. Seguridad, rendimiento y escalabilidad
14. Matriz de pruebas
15. Fases, prioridades y dependencias
16. Despliegue en producción
17. Decisiones pendientes del negocio

---

## 1. Análisis de la API SUNAT

### 1.1 Generalidades

| Aspecto | Detalle |
|---|---|
| Base URL | `{base_url}` = `https://sunat.kodevo.es/api/v1`; `{base_api}` = `.../api` (alias `/sunat`, `health`, `debug`, `bridge`) |
| Autenticación | Cabeceras `X-Api-Key` + `X-Api-Secret` **por empresa (tenant)**. Sin auth: `POST /registro`, `GET /planes`, `POST /credenciales/recuperar[/verificar]`, `GET /health` |
| Formato respuesta | `{ estado: "exito"\|"error", mensaje, datos, meta?(paginación), errores?(validación) }` |
| Cabeceras | `Accept: application/json`, `Content-Type: application/json` (multipart en registro, logo, certificado, SIRE TXT) |
| Entornos | `entorno`: `beta` \| `production` (en empresa). GRT (tipo 31) **solo funciona en producción** |
| Estados SUNAT | `sunat_status`: `pendiente` → `enviado` → `aceptado` \| `rechazado` |
| Envío | `enviar_automatico` (default true). `false` ⇒ queda `pendiente` y se envía con `POST /{recurso}/{id}/enviar` (encola job). `reenviar` = alias, no duplica si ya aceptado |
| Corrección | `PUT /{recurso}/{id}` solo si NO aceptado; auto-reenvía. Facturas/boletas/notas: PUT parcial. Guías: **payload completo** |
| Paginación | `por_pagina` (mayoría) / `per_page` (retenciones, percepciones) |
| PDF | `?format=` (o `?formato=`) `a4` \| `a5` \| `ticket-80` \| `ticket-58` |
| Archivos | `/xml` (UBL 2.1 firmado), `/cdr` (ZIP), `/pdf` |
| Disponibilidad | `GET /sunat/estado` → circuit breaker (`disponible`, `circuit: closed\|open\|half_open`, fallas, entorno) |
| Cupo | Plan con límite mensual; `GET /suscripcion/uso`. Documentos internos (cotización/nota de venta) consumen cupo "internal" |
| Idempotencia | Mencionada en alias ("stack de idempotencia, licencia y cupo"), **sin cabecera documentada** |
| Webhook | `webhook_url` configurable en empresa, **payload no documentado** |

### 1.2 Inventario de endpoints por dominio

**Configuración / tenant**
- `POST /registro` (multipart: ruc, razon_social, direccion, ubigeo, departamento, provincia, distrito, sol_user, sol_pass, certificado .pfx, contrasena_certificado, tax_regime, plan, entorno, client_id, client_secret) → devuelve `api_key` + `api_secret` (secret no recuperable).
- `GET /planes` · `GET|PUT|DELETE /empresa` · `POST /empresa/logo` · `POST /empresa/certificado` · `GET /empresa/credenciales` · `POST /empresa/credenciales/regenerar` · `POST /credenciales/recuperar` · `POST /credenciales/recuperar/verificar`.
- `PUT /empresa` campos: ruc, razon_social, nombre_comercial, direccion, ubigeo, departamento, provincia, distrito, telefonos[], emails[], mensaje_agradecimiento, webhook_url, entorno, client_id, client_secret, `tax_regime` (general\|rer\|mype\|rus), `nrus_categoria` (1\|2), `igv_rate_override`. `GET /empresa` expone `tax_regime`, `tasa_igv_vigente`, plan, contadores, certificado.

**Sucursales**: `POST|GET /sucursales`, `GET|PUT|DELETE /sucursales/{id}` (nombre, cod_local 4 dígitos único, direccion, ubigeo, es_principal, telefono, email). Delete solo sin comprobantes.

**Series**: `POST /series` (lote: tipo ∈ factura, boleta, nota_credito, nota_debito, guia_remision, guia_transportista, retencion, percepcion; serie; sucursal_id; correlativo_inicial), `GET /series`, `GET|PUT(is_active)|DELETE /series/{id}`, `POST /series/init-defaults`.

**Clientes (API)**: CRUD `/clientes` (+`?buscar=`), `GET /buscar-documento?tipo=&numero=` (local API o SUNAT/RENIEC).

**Suscripción**: `GET|POST /suscripcion` (plan_slug, ciclo_facturacion, prueba, token), `PUT /suscripcion/cambiar-plan`, `PUT /suscripcion/cancelar`, `GET /suscripcion/pagos`, `GET /suscripcion/uso`.

**Comprobantes con ciclo SUNAT** (patrón común: `POST` crear · `GET` listar/filtrar · `GET /{id}` · `PUT /{id}` corregir · `POST /{id}/enviar|reenviar` · `GET /{id}/xml|cdr|pdf`):

| Recurso | Tipo | Extras |
|---|---|---|
| `/facturas` | 01 | `/enviar-pendientes` (lote), `/masivo` (≤100, respuesta `creadas`/`errores` por índice), `/{id}/pagos` (GET/POST/DELETE), filtros: serie, correlativo, fecha_desde, fecha_hasta, sunat_status, client_num_doc, sucursal_id, `con=items,payments` |
| `/boletas` | 03 | `solo_registro`, `DELETE /{id}` (si no aceptada), `/{id}/pagos` |
| `/notas-credito` | 07 | filtros serie |
| `/notas-debito` | 08 | — |
| `/guias-remision` | 09 y 31 | `/{id}/estado` (ticket GRE REST), filtro `tipo_documento=31` |
| `/guias-remision-transportista` | 31 | atajo (fuerza tipo 31) |
| `/retenciones` | 20 | filtro `proveedor_num_doc` |
| `/percepciones` | 40 | filtro `cliente_num_doc` |
| `/liquidaciones-compra` | 04 | `/{id}/pagos`, `/{id}/reversion`, `/reporte-retenciones?periodo=AAAA-MM` |

**Documentos de resumen / baja**
- `/resumenes` (RC): `{fecha_resumen}` toma todas las boletas pendientes de esa fecha; `{fecha_resumen, anular:[{id, motivo}]}` anula boletas aceptadas. Filtros `mes`, `tipo=anulacion`. `/{id}/estado|xml|cdr|enviar`. Plazo: emisión + 7 días.
- `/anulaciones` (RA): `{fecha_generacion, fecha_comunicacion, detalles:[{tipo_documento, serie, correlativo, motivo}]}` para 01, 07, 08 (y 20/40 vía RR). Filtro `estado`. `/{id}/estado|xml|cdr|enviar`. Plazo 7 días.
- `/reversiones` (RR): mismo formato, solo tipos 20 y 40; se envía con `/anulaciones/{id}/enviar`.

**Consultas**: `GET /sunat/estado`, `GET /consultar-cpe?ruc_emisor&tipo_doc&serie&correlativo&fecha_emision&monto_total` (propios y de proveedores), `POST /consultar-cdr`, `GET /comprobantes/exportar-zip?fecha_desde&fecha_hasta&documentos=facturas`.

**Panel** (`/panel`, `/indicadores`, `/estado-sunat`, `/cobranzas`, `/ventas-mensuales`, `/por-sucursal`, `/por-moneda`, `/clientes`, `/productos`, `/documentos-recientes`, `/alertas`).
**Reportes** (`/reportes/registro-ventas` [formato json\|excel\|pdf, `tipos[]`, `estado_sunat`], `/ventas-consolidado`, `/notas`, `/cobranzas`, `/documentos-internos`, `/por-cliente?client_num_doc`, `/por-sucursal`) — todos exigen `fecha_desde`/`fecha_hasta`.

**SIRE RCE** (credenciales propias): activar/desactivar, periodos, propuesta, resumen, constancia, aceptar-propuesta, registrar-preliminar, comprobantes locales, tickets (listar/ver/refrescar/archivo), reemplazar-propuesta (JSON o TXT), no-domiciliados, complementar-propuesta, ajustes-posteriores {actual, no-domiciliados, periodos-anteriores, periodos-anteriores-nd} × {cargar, enviar, descargar, eliminar}, reconciliar (sync/async), reconciliaciones.

**Internos API**: `/cotizaciones` (estado: borrador\|enviada\|aceptada\|rechazada\|vencida; `PUT /{id}/estado`; pdf), `/notas-venta` (+pagos, pdf).
**Catálogos**: ubigeo (regiones, provincias?region_id, distritos?provincia_id), producto SUNAT (búsqueda `q`, detalle `/{codigo}`, segmentos, familias, clases, productos).
**Alias `/api/sunat`** y **internas** (`health`, `debug`, `bridge/*`): no se usan, salvo `GET /health` para monitoreo.

### 1.3 Estructura de payload de venta (campos identificados)

- Cabecera: `tipo_documento`, `serie`, `correlativo` (opcional), `fecha_emision`, `fecha_vencimiento`, `tipo_operacion` (0101 venta interna, 0200 exportación, 0113 NRUS auto, 0501 liquidación, 1001 detracción, 2001 percepción), `tipo_moneda` (PEN/USD), `forma_pago` (Contado/Credito), `enviar_automatico`, `solo_registro` (boleta).
- `cliente{tipo_doc, num_doc, razon_social, direccion, email}` — Cat.06: 0, 1, 4, 6, 7, A.
- `items[]{codigo, cod_producto_sunat, descripcion, unidad, cantidad, precio_unitario (con IGV), mto_valor_unitario (gratuitas/ICBPER), tip_afe_igv, porcentaje_igv, porcentaje_isc, tip_sis_isc, factor_icbper, descuentos[{cod_tipo, monto}]}`.
- `cuotas[{monto, fecha_pago}]`, `descuentos_globales[{cod_tipo, monto, monto_base, factor}]`, `anticipos[{tipo_doc 02|03, serie, correlativo, monto}]`, `guias[{tipo_doc, nro_doc}]`, `detraccion{tipo_operacion, cod_bien, cod_medio_pago, cta_banco, porcentaje, monto}`, `percepcion{tipo_operacion, cod_regimen, porcentaje, base, monto}`.
- Notas: `doc_afectado_tipo|serie|correlativo`, `cod_motivo` (Cat.09 NC 01–10 / Cat.10 ND 01–03), `des_motivo`.
- Guía: `destinatario`, `remitente`(31), `doc_relacionado{tipo_codigo, numero, ruc_emisor}`, `cod_traslado` (Cat.20), `mod_traslado` 01/02, `fecha_traslado`, `fecha_de_entrega_al_transportista`, `peso_total`, `und_peso_total`, `num_bultos`, `partida_*`/`llegada_*` (ubigeo, direccion, ruc, cod_local), `transportista{..., nro_mtc}`, `vehiculo{placa, nro_circulacion, secundarios[]}`, `conductor{}`/`conductores[]`/`conductor[]`, `indicadores[]`, `datos_subcontratador`, `datos_pagador_flete{tipo: remitente|destinatario|tercero|subcontratador}`.
- Retención: `regimen` (Cat.23), `tasa`, `proveedor`, `documentos[{tipo_doc, num_doc, fecha_emision, moneda, imp_total, fecha_retencion, imp_retenido, imp_pagar, pagos[]}]`, `cod_local`.
- Percepción: `regimen` (Cat.22), `tasa`, `cliente`, `observacion`, `documentos[{..., fecha_percepcion, cobros[]}]`.
- Liquidación: `vendedor{tipo_doc, num_doc, nombre, direccion, ubigeo, tipo_domicilio}`, `lugar{direccion, ubigeo, tipo}`, `items[{descripcion, cantidad, valor_unitario (sin IGV), unidad, cod_producto_sunat, tip_afe_igv}]`.
- Pago: `{monto, fecha, metodo (efectivo|transferencia|...), referencia, observacion}`.

### 1.4 Catálogo de escenarios Postman → caso de uso del sistema

| # | Escenario Postman | Origen en el sistema | Regla clave |
|---|---|---|---|
| F1 | Factura básica | POS/Venta | 0101, afect. 10 |
| F2 | Factura con código producto SUNAT | Producto con `cod_producto_sunat` | Cat.25 |
| F3 | Factura crédito con cuotas | Venta a crédito → CxC | Σcuotas = total (neto de detracción/retención si aplica) |
| F4 | Factura exonerada | Producto afect. 20 | IGV 0 |
| F5 | Factura exportación | Venta exportación | 0200, afect. 40, cliente doc 0 |
| F6 | Factura inafecta | Producto afect. 30–37 | — |
| F7 | Factura gratuita | Ítem bonificación/retiro | precio 0 + `mto_valor_unitario` |
| F8 | Factura con detracción | Venta ≥ umbral SPOT | bloque `detraccion` |
| F9 | Factura con anticipo | Venta con anticipo previo | `anticipos` tipo 02 |
| F10 | Descuento global (afecta base) | Venta | `cod_tipo 02` |
| F11 | Descuento por línea | Ítem | `cod_tipo 00` |
| F12 | Descuento que no afecta base | Venta | `cod_tipo 03` |
| F13 | ICBPER | Producto bolsa | `factor_icbper` |
| F14 | ISC | Producto con ISC | `porcentaje_isc`, `tip_sis_isc` |
| F15 | IVAP | Producto arroz pilado | afect. 17, 4% |
| F16 | Factura + guía | Venta con despacho | `guias[]` |
| F17 | Factura mixta (grav/exo/inaf/gratuitas 13 y 32) | Venta | — |
| F18 | ICBPER + gratuito | Venta | — |
| F19 | Contingencia | Modo offline | `enviar_automatico=false` |
| F20 | Envío manual + `/enviar` + `/enviar-pendientes` | Config "envío diferido" | — |
| F21 | Masiva ≤100 | Facturación por lote (importación) | errores por índice |
| F22–24 | Factura con percepción 0.5% / 1% / 2% | Empresa agente de percepción | bloque `percepcion` |
| B1–B8 | Boleta básica, código SUNAT, consumidor final, NRUS, restaurante (override IGV), solo registro, envío manual, anticipo (tipo 03) | POS | <S/700 sin identificar; RC |
| NC1–6 | Anulación total, descuento (04), devolución (06/07), USD, anulación de boleta (serie BC01), envío manual | Devolución/ajuste | misma moneda que doc. afectado |
| ND1–5 | Mora (01), aumento (02), penalidad (03), sobre boleta (BD01), manual | CxC / ajuste | — |
| RC1–3 | Resumen boletas, anulación de boletas, manual | Scheduler / Anulación | ≤7 días |
| RA1–4 | Anular factura, lote, NC, manual | Anulación | ≤7 días |
| G1–6 | GRR público, privado, M1/L, entre establecimientos (04), multiconductor, manual | Despacho / Traslado entre almacenes | payload completo en PUT |
| T1–7 | GRT estándar, vía general, subcontratado, pagador tercero, multiconductor+secundarios, DAM (08), manual | Módulo transporte (si la empresa es transportista) | solo producción |
| R1–3 | Retención 3%, múltiples docs, manual | Pago a proveedor (CxP) | agente de retención |
| P1–3 | Percepción 2%, 1%, manual | Cobro a cliente | agente de percepción |
| RR1–4 | Reversión retención, percepción, múltiple, manual | Anulación | envío vía `/anulaciones/{id}/enviar` |
| L1 | Liquidación de compra + pagos + reversión + reporte retenciones | Compras a persona natural sin RUC | reversión ≤5.º día, sin pagos |
| C1 / NV1 | Cotización / Nota de venta | Documentos internos locales | ver decisión §8.9 |

---

## 2. Inconsistencias, riesgos y requisitos faltantes

### 2.1 Inconsistencias detectadas en la colección

| # | Hallazgo | Acción en el sistema |
|---|---|---|
| I1 | PDF usa `formato=` y `format=` indistintamente | Enviar ambos o validar cuál acepta en beta; encapsular en el cliente HTTP |
| I2 | Paginación `por_pagina` vs `per_page` | Mapear por recurso en el cliente |
| I3 | "Boleta básica (contado)" envía `solo_registro: true` | No usar como plantilla; el modo de envío lo decide la config de empresa |
| I4 | NC "devolución parcial" usa `cod_motivo 06` (Cat.09: 06 = devolución total, 07 = parcial) | Mapear motivo desde la UI con catálogo propio y validar |
| I5 | ND "Penalidad" usa `cod_motivo 02` (Cat.10: 03 = penalidad) | Igual que I4 |
| I6 | Percepción "combustible": nombre 1%, descripción "Tasa 2%", y la carpeta dice 0.5/1/2 con asignación distinta a los ejemplos en factura (03=0.5, 02=1, 01=2) | **Resuelto**: se usa la regla general Cat.22 (01=2%, 02=1%, 03=0.5%), ver §11.1 |
| I7 | Detracción: total 1000, 4% ⇒ 40.00, ejemplo envía 37.76 | **Resuelto**: el backend calcula total (con IGV) × % según Cat.54, ver §11.1 |
| I17 | Detracción de "Mantenimiento de PC" usa `cod_bien 014` (carnes, 4%); por regla general un servicio va en 022/037 (12%) | El código y el % salen del producto/servicio, nunca a mano |
| I8 | Régimen `rus` vs descripción "tax_regime=nrus" | Usar `rus` (valores válidos declarados) |
| I9 | Sucursal: "SUNAT requiere 0000 para principal" pero ejemplo principal usa `0002` | Forzar `0000` en principal |
| I10 | Descripciones copiadas erróneas (`/empresa/credenciales`, `/catalogos/producto-sunat` habla de ubigeo, `/comprobantes/exportar-zip` con body CDR, PUT sucursal/cliente "corrige comprobante") | Probar respuestas reales en beta antes de implementar |
| I11 | Series: tipo `nota_credito` sin distinción F/B; ejemplos usan BC01/BD01 | Crear series FC/FD y BC/BD por sucursal y validar en beta |
| I12 | Conductor: `conductor{}` (GRR), `conductores[]` (GRR), `conductor[]` (GRT) | DTO por tipo de guía |
| I13 | Alias "Emitir boleta" usa serie F001; alias anular usa `id_anular` | No usar alias |
| I14 | RA lista Cat.01 "03=boleta", pero boletas se anulan por RC | Bloquear RA para boletas |
| I15 | Reversión liquidación: "5.º día" vs 7 días en RA/RC | Parametrizar plazos por tipo |
| I16 | `GET /facturas/{id}` y `/guias-remision/{id}/pdf` llevan body raw | Ignorar |

### 2.1.1 Comprobado contra la API real (2026-12-20)

- **I18**: `PUT /empresa` no documenta `sol_user`/`sol_pass`. Falta confirmar con el proveedor cómo actualizar la clave SOL.
- `GET /planes` confirma el formato `{estado, mensaje, datos}`; la falta de credenciales responde 401 con el mismo formato.
- Hay límite de peticiones (`X-RateLimit-Limit: 30`; ventana sin confirmar) y cabeceras de cupo `X-Usage-Documents-Used|Limit`, `X-Usage-Percent`, `X-Usage-Warning`.
- Planes de la API: `free` (30 comprobantes/mes, 1 sucursal), `pro` (500, 3 sucursales), `business` (ilimitado, 10 sucursales).

### 2.1.2 Comprobado al emitir en beta (2026-12-21, factura F001-5)

- **Crear** responde 201 con `datos.sunat.estado = "enviado"` (la API encola el envío); segundos después, `GET /facturas/{id}` devuelve `aceptado`. Campos: `sunat{estado, codigo, descripcion, notas[], hash_cpe}`, `totales{gravadas, exoneradas, igv, icbper, total_impuestos, valor_venta, sub_total, total}` (los que valen 0 pueden faltar), `archivos{xml, cdr, pdf}` (null hasta el envío), `leyenda`. No devuelve el QR.
- El **correlativo explícito** se respeta. Falta comprobar qué responde al repetirlo.
- **Buscar** con `?serie=&correlativo=` devuelve `datos.datos[]` (vacío si no existe): sirve para reconciliar antes de reintentar.
- **Listados**: en facturas y boletas, `datos.datos[]` + `datos.paginacion`; en resúmenes, `datos[]` + `paginacion` en la raíz.
- **Redondeo**: `precio_unitario` incluye IGV; el descuento por línea (código 00) es un monto **sin IGV**. `CalculadoraComprobante` coincidió en todas las líneas y totales (gravado, descuento, exonerado e ICBPER).
- **PDF**: acepta `format` y `formato` (I1 resuelto).
- **Series**: `GET /series` trae el `correlativo` usado; antes de emitir, la numeración local debe partir de ese valor.

### 2.2 Requisitos faltantes en la API (confirmar con el proveedor)

1. Ejemplos de **respuesta** (solo hay uno): forma de `datos` al crear (id, hash, qr, totales, sunat_status, códigos/observaciones SUNAT).
2. **Códigos HTTP** y catálogo de errores (validación, cupo excedido, credenciales, duplicado serie-correlativo, circuit abierto, rate limit).
3. Cabecera de **idempotencia** (existe internamente según alias, no documentada).
4. **Payload y firma del webhook** (`webhook_url`).
5. Comportamiento de **correlativo**: si se envía `correlativo` explícito, ¿actualiza el contador de la serie? ¿error 409/422 al duplicar?
6. Endpoint de **estado de factura/boleta** individual (solo existe para RC, RA, guías; para el resto, `GET /{id}`).
7. Cómo se representan **observaciones** SUNAT (aceptado con observaciones) y estado "anulado".
8. Límites de **rate limit** por RUC y tamaño de lotes.
9. Endpoint para **cotizaciones/notas de venta** DELETE o anular (no existe).
10. Respuesta de `consultar-cpe` (estados SUNAT del CPE, estado RUC/domicilio).
11. Reglas de redondeo y si `precio_unitario` es siempre con IGV (los ejemplos lo sugieren: 2360 = 2000 + 18%).

### 2.3 Riesgos

| Riesgo | Impacto | Mitigación |
|---|---|---|
| Dependencia total de API externa | Ventas sin CPE | Cola + outbox, modo contingencia, circuit breaker propio + `/sunat/estado` |
| Duplicidad de comprobantes por reintento | Tributario | Correlativo reservado localmente + búsqueda `?serie&correlativo` antes de reintentar |
| Desfase de totales local vs API | Contable | Recalcular con mismo algoritmo; guardar totales devueltos por API como oficiales; alerta si Δ > 0.01 |
| Cupo del plan agotado | Bloqueo de emisión | Consultar `/suscripcion/uso`, alertas al 80/95% |
| Vencimiento de certificado | Rechazos masivos | Alerta 30/15/7 días; flujo de renovación (`/empresa/certificado`) |
| Plazos RC/RA (7 días) | Multas | Scheduler + alertas de boletas pendientes |
| api_secret no recuperable | Pérdida acceso | Cifrado en BD, flujo de recuperación/regeneración |
| Cambios de tasas (Ley 31556, IGV) | Cálculo erróneo | Tasas parametrizadas, nunca hardcode |
| `POST /resumenes {fecha_resumen}` toma **todas** las boletas `pendiente` de la fecha | Una boleta de envío individual que quedó pendiente (caída/manual) entraría al RC | Antes de generar el RC, el job envía individualmente (`/boletas/{id}/enviar`) las boletas con `envio_modo=individual` aún pendientes; validar el comportamiento en beta |
| URL de API ingresada por cada cliente (SaaS) | SSRF: el servidor llamaría a hosts internos | Solo `https`, resolver DNS y bloquear IPs privadas/loopback/metadata, timeout corto, sin redirecciones; lista blanca opcional de hosts administrada por la plataforma |
| Credenciales SUNAT de terceros en un SaaS | Filtración = suplantación tributaria | SOL, clave de certificado y .pfx **no se persisten** (pasan directo a la API); api_secret cifrado; auditoría de cambios de configuración |

---

## 3. Arquitectura general

```
[React SPA (Vite+TS+shadcn/ui)] ──HTTPS/JSON──> [Laravel API REST modular]
                                                   │  ├─ Módulos de dominio (Ventas, Inventario, Caja…)
                                                   │  ├─ Integración SunatApi (cliente HTTP + DTO + mapeadores)
                                                   │  ├─ Colas (Redis) → Jobs envío/consulta/reintento
                                                   │  └─ Scheduler (RC diario, polling, alertas)
                                                   ├─> MySQL 8 (datos, outbox, auditoría)
                                                   ├─> Redis (cola, caché, locks, rate limit)
                                                   ├─> Storage (S3/local: XML, CDR, PDF, logos)
                                                   └─> API SUNAT externa (por empresa: URL + X-Api-Key/Secret ingresados por el cliente)
```

**Modelo SaaS**: la plataforma (superadmin) vende planes a **cuentas** (suscriptores). Cada cuenta administra una o varias **empresas** (RUC), y cada empresa configura su propia conexión a la API de facturación y sus datos SUNAT. La plataforma no usa credenciales globales de la API.

| Capa | Tecnología | Motivo |
|---|---|---|
| Backend | Laravel (estable vigente) + PHP 8.3, Sanctum (SPA cookie), Form Requests, Policies, API Resources | Estándar, sin sobreingeniería |
| Paquetes backend | `spatie/laravel-permission` (teams = empresa), `spatie/laravel-activitylog`, `laravel/horizon`, `maatwebsite/excel`, `barryvdh/laravel-dompdf` | Solo lo necesario |
| Frontend | React 18+, Vite, TypeScript, React Router, TanStack Query, TanStack Table, React Hook Form + Zod, shadcn/ui + Tailwind, Recharts (charts shadcn) | Consistencia shadcn |
| BD | MySQL 8, InnoDB, utf8mb4, DECIMAL para dinero | Transacciones, locks de fila |
| Infra | Nginx, PHP-FPM, Redis, Supervisor, cron | — |

**Principios**: monolito modular (no microservicios); cada módulo = `Domain/` (modelos, enums), `Application/` (Actions/Services, un caso de uso por clase), `Http/` (controllers delgados, requests, resources). SOLID: integración SUNAT detrás de interfaz `SunatGateway` (permite fake en tests). Dinero con `bcmath` en un `Money`/`TaxCalculator` único.

---

## 4. Módulos del sistema

| Módulo | Alcance |
|---|---|
| M00 Plataforma SaaS | Registro público de cuentas, planes SaaS (límites: empresas, usuarios, sucursales, comprobantes/mes), suscripción y estado (trial, activa, vencida, suspendida), panel superadmin, soporte (acceso auditado a cuentas) |
| M01 Núcleo/Auth | Login, sesión, 2FA opcional, selección de empresa activa, perfil |
| M02 Empresas y configuración SUNAT/API | Datos fiscales; **asistente de configuración por cliente**: conexión API (URL, api_key, api_secret, probar conexión) o registro en la API desde el sistema; datos SUNAT (usuario/clave SOL, certificado .pfx, client_id/secret GRE, entorno beta/producción, régimen, logo); plan y uso de la API |
| M03 Sucursales y almacenes | Sucursal (cod_local SUNAT, sync API), almacenes por sucursal, cajas físicas |
| M04 Usuarios, roles, permisos | RBAC por empresa, asignación usuario↔sucursal↔almacén↔caja |
| M05 Terceros | Clientes, proveedores (una tabla `terceros` con roles), contactos, direcciones, consulta RUC/DNI, límite de crédito |
| M06 Catálogo | Productos/servicios, categorías, marcas, unidades (Cat.03), afectación IGV, ISC, ICBPER, IVAP, cód. SUNAT (Cat.25), listas de precios, combos opcional (fase posterior) |
| M07 Inventario y kardex | Stock por almacén, movimientos, kardex valorizado (costo promedio), ajustes, transferencias, inventario físico, lotes/vencimientos (opcional por producto), stock mínimo |
| M08 Compras | Órdenes de compra, recepción, registro de comprobante de proveedor (validación `consultar-cpe`), liquidación de compra (04), retenciones (20) |
| M09 Ventas | Venta (comprobante), anticipos, detracción, percepción, guías vinculadas, devoluciones (NC), cargos (ND) |
| M10 POS | Venta rápida, lector código de barras, multipago, ticket 80/58mm, apertura/cierre de turno |
| M11 Cotizaciones y notas de venta | Documentos internos, conversión a comprobante |
| M12 Facturación electrónica | Series, emisión, estados, envío/reenvío, corrección, RC, RA, RR, consultas CPE/CDR, descargas, exportación ZIP, contingencia, monitor SUNAT |
| M13 Guías de remisión | GRR (09) y GRT (31), vehículos, conductores, transportistas |
| M14 Caja y tesorería | Cajas, turnos, ingresos/egresos, métodos de pago, cuentas bancarias, arqueo |
| M15 Cuentas por cobrar/pagar | Cuotas, pagos, aging, notas de mora (ND), estados de cuenta |
| M16 Reportes | Comerciales (locales) y tributarios (API: registro de ventas Excel/PDF, consolidado, notas, por cliente/sucursal, reporte retenciones 617) |
| M17 Dashboard | KPIs locales + estado SUNAT |
| M18 SIRE RCE | Registro de compras electrónico (fase avanzada) |
| M19 Configuración y auditoría | Parámetros, catálogos SUNAT, plantillas, auditoría, logs de integración, alertas |
| **Adicionales identificados** | Tipo de cambio diario (USD), métodos de pago, notificaciones (correo de comprobante), importación masiva (productos/clientes/stock vía Excel), cola de tareas visibles (estado de jobs), gestión de vehículos/conductores |

---

## 5. Modelo de base de datos

Convenciones: PK `id` BIGINT; `empresa_id` en toda tabla de negocio (índice compuesto con columnas de filtro); `created_by`, timestamps, `deleted_at` solo en maestros. Dinero `DECIMAL(14,2)`; precios/cantidades unitarios `DECIMAL(18,6)`; tasas `DECIMAL(7,4)`.

### 5.1 Plataforma SaaS y seguridad
- `planes_saas` (nombre, slug, precio_mensual, precio_anual, max_empresas, max_usuarios, max_sucursales, max_comprobantes_mes, modulos JSON, activo)
- `cuentas` (uuid, nombre, email_facturacion, telefono, estado [trial|activa|vencida|suspendida], trial_hasta, owner_user_id)
- `suscripciones_saas` (cuenta_id, plan_id, ciclo [mensual|anual], inicio, fin, estado, monto) · `pagos_saas` (suscripcion_id, monto, fecha, metodo, referencia, comprobante_id)
- `uso_saas_mensual` (cuenta_id, periodo, comprobantes, usuarios, empresas) — control de límites
- `empresas` (cuenta_id, uuid, ruc, razon_social, nombre_comercial, direccion, ubigeo, tax_regime, nrus_categoria, igv_rate_override, entorno [beta|production], es_agente_retencion, es_agente_percepcion, cuenta_detracciones (Banco de la Nación), boleta_envio_default [individual|resumen], envio_diferido BOOL, moneda_base, logo_path, estado; UNIQUE cuenta_id+ruc)
- `empresa_integraciones` (empresa_id UNIQUE, api_base_url, api_key ENC, api_secret ENC, estado [sin_configurar|verificada|error], verificada_at, ultimo_error, sol_configurado BOOL, certificado_configurado BOOL, cert_vence_at, gre_configurado BOOL, sire_habilitado BOOL, plan_api, uso_api JSON, uso_api_at) — **ingresada por cada cliente**; SOL, clave y archivo del certificado no se guardan
- `users` (cuenta_id NULL=superadmin, nombre, email UNIQUE, password, two_factor_*, es_superadmin, estado, ultima_empresa_id)
- `empresa_user` (empresa_id, user_id, estado) — pertenencia
- `roles`, `permissions`, `model_has_roles` (con `team_id = empresa_id`), `role_has_permissions`
- `user_sucursal` (user_id, sucursal_id), `user_almacen`, `user_caja`
- `activity_log` (auditoría), `api_tokens/personal_access_tokens`, `idempotency_keys` (empresa_id, key, ruta, hash_request, respuesta, expira_at; UNIQUE empresa_id+key)
- `configuraciones` (empresa_id, clave, valor JSON)

### 5.2 Organización
- `sucursales` (empresa_id, nombre, cod_local CHAR(4), direccion, ubigeo, es_principal, api_sucursal_id, estado; UNIQUE empresa_id+cod_local)
- `almacenes` (empresa_id, sucursal_id, nombre, es_principal) — sin opción de stock negativo
- `cajas` (empresa_id, sucursal_id, nombre, estado)
- `series` (empresa_id, sucursal_id, tipo_comprobante [01,03,07,08,09,31,20,40,04, NV, COT], serie, correlativo_actual, aplica_a [F|B] para notas, api_serie_id, activo; UNIQUE empresa_id+tipo+serie)

### 5.3 Catálogos
- `cat_sunat` (catalogo [01,03,06,07,09,10,12,16,17,20,22,23,51,53,54,59,61...], codigo, descripcion, activo) — tabla genérica
- `ubigeos` (codigo, departamento, provincia, distrito) — cache API
- `productos_sunat` (codigo, descripcion, nivel) — cache bajo demanda
- `tipos_cambio` (fecha, moneda, compra, venta, fuente)
- `detraccion_bienes` (codigo Cat.54, descripcion, porcentaje, umbral, vigente_desde, activo) — **global de plataforma**, sembrada con la regla general SUNAT
- `percepcion_regimenes` (codigo Cat.22, descripcion, porcentaje, vigente_desde, activo) — global: 01=2%, 02=1%, 03=0.5%
- `retencion_regimenes` (codigo Cat.23, porcentaje) — global: 01=3%
- `metodos_pago` (empresa_id, nombre, codigo_api [efectivo|transferencia|…], requiere_referencia, afecta_caja)

### 5.4 Terceros
- `terceros` (empresa_id, tipo_doc, num_doc, razon_social, nombre_comercial, direccion, ubigeo, email, telefono, es_cliente, es_proveedor, es_transportista, nro_mtc, limite_credito, dias_credito, es_agente_retencion, es_agente_percepcion, estado_ruc, condicion_ruc; UNIQUE empresa_id+tipo_doc+num_doc)
- `tercero_direcciones` (puntos de llegada), `tercero_contactos`
- `vehiculos` (empresa_id, placa, nro_circulacion, es_m1l), `conductores` (empresa_id, tipo_doc, num_doc, nombres, apellidos, licencia)

### 5.5 Productos e inventario
- `categorias` (árbol: parent_id), `marcas`, `unidades` (codigo Cat.03)
- `productos` (empresa_id, tipo [bien|servicio], sku UNIQUE/empresa, codigo_barras, nombre, categoria_id, marca_id, unidad_id, cod_producto_sunat, tip_afe_igv, afecto_isc, tip_sis_isc, porcentaje_isc, afecto_icbper, precio_venta (con IGV), precio_compra, controla_stock (bienes: siempre true), maneja_lotes, stock_minimo, detraccion_bien_id, sujeto_percepcion BOOL, estado)
- `listas_precio`, `producto_precios` (producto_id, lista_id, unidad_id, precio, cantidad_minima)
- `stocks` (empresa_id, almacen_id, producto_id, cantidad, costo_promedio, reservado; UNIQUE almacen+producto; `CHECK (cantidad >= 0)` como última barrera)
- `lotes` (producto_id, almacen_id, codigo, vence_at, cantidad)
- `movimientos_inventario` (empresa_id, almacen_id, producto_id, lote_id, tipo [entrada|salida], motivo [venta, compra, devolucion_venta, devolucion_compra, ajuste, transferencia, inventario_inicial, consumo], cantidad, costo_unitario, costo_total, saldo_cantidad, saldo_costo_promedio, documento_type, documento_id, fecha) — **kardex**
- `transferencias` (+`transferencia_items`, guia_id)
- `inventarios_fisicos` (+items: teórico, contado, diferencia)

### 5.6 Ventas y facturación
- `comprobantes` (empresa_id, sucursal_id, serie_id, tipo_comprobante, serie, correlativo, fecha_emision, fecha_vencimiento, tipo_operacion, moneda, tipo_cambio, forma_pago, tercero_id, cliente_snapshot JSON, op_gravadas, op_exoneradas, op_inafectas, op_exportacion, op_gratuitas, descuentos, igv, isc, icbper, otros_cargos, total, detraccion JSON, percepcion JSON, retencion_monto, saldo, estado_pago [pendiente|parcial|pagado], estado [borrador|emitido|anulado], sunat_status [no_enviado|pendiente|enviado|aceptado|rechazado|anulado], sunat_codigo, sunat_mensaje, sunat_observaciones JSON, api_id, hash, qr, xml_path, cdr_path, envio_modo [individual|resumen|diferido|contingencia] (boletas: elegido por el usuario al emitir), venta_origen_type/id, doc_afectado_id, cod_motivo, des_motivo, vendedor_id, caja_turno_id, observacion; UNIQUE empresa_id+tipo+serie+correlativo)
- `comprobante_items` (comprobante_id, producto_id, codigo, cod_producto_sunat, descripcion, unidad, cantidad, precio_unitario, valor_unitario, mto_valor_unitario, tip_afe_igv, porcentaje_igv, igv, isc, porcentaje_isc, tip_sis_isc, icbper, factor_icbper, descuento, cod_descuento, subtotal, total, almacen_id, lote_id)
- `comprobante_descuentos_globales`, `comprobante_anticipos` (anticipo_comprobante_id, monto), `comprobante_guias` (tipo_doc, nro_doc, guia_id), `comprobante_cuotas` (numero, monto, fecha_pago, saldo, estado)
- `resumenes_diarios` (empresa_id, fecha_resumen, tipo [envio|anulacion], api_id, ticket, sunat_status, ...) + `resumen_items` (comprobante_id, motivo)
- `comunicaciones_baja` (empresa_id, tipo [RA|RR], fecha_generacion, fecha_comunicacion, api_id, ticket, sunat_status) + `baja_items` (documento_type/id, tipo_documento, serie, correlativo, motivo)
- `guias_remision` (empresa_id, tipo [09|31], serie, correlativo, fecha_emision, cod_traslado, mod_traslado, fecha_traslado, peso_total, und_peso, num_bultos, partida/llegada (ubigeo, direccion, ruc, cod_local), destinatario_snapshot, remitente_snapshot, transportista_id, doc_relacionado JSON, subcontratador JSON, pagador_flete JSON, indicadores JSON, api_id, ticket, sunat_status, origen_type/id) + `guia_items`, `guia_vehiculos`, `guia_conductores`
- `retenciones` / `percepciones` (cabecera + `*_documentos` + `*_pagos|cobros`)
- `liquidaciones_compra` (+items, +pagos)
- `cotizaciones` (+items; estado borrador|enviada|aceptada|rechazada|vencida; convertida_en_id) · `notas_venta` (+items; estado; facturada_en_id)

### 5.7 Caja, tesorería, cuentas
- `caja_turnos` (caja_id, user_id, apertura_at, monto_apertura, cierre_at, monto_cierre_declarado, monto_cierre_sistema, diferencia, estado)
- `caja_movimientos` (empresa_id, caja_turno_id, tipo [ingreso|egreso], concepto_id, metodo_pago_id, monto, moneda, documento_type/id, referencia)
- `conceptos_caja`, `cuentas_bancarias`, `movimientos_bancarios`
- `cuentas_por_cobrar` (empresa_id, tercero_id, documento_type/id, cuota_id, monto, saldo, vence_at, estado) · `cobros` (cxc_id, caja_movimiento_id, monto, fecha, metodo, referencia)
- `cuentas_por_pagar` / `pagos_proveedor` (análogo, con `retencion_id`)

### 5.8 Compras
- `ordenes_compra` (+items), `compras` (comprobante de proveedor: tipo, serie, numero, fecha, proveedor_id, totales, validacion_cpe JSON, validado_at, cxp) + `compra_items` (genera movimientos de inventario)
- `sire_periodos`, `sire_tickets`, `sire_reconciliaciones` (espejo de respuestas API)

### 5.9 Integración
- `integracion_outbox` (empresa_id, documento_type/id, operacion [crear|enviar|corregir|consultar|anular], payload JSON, estado [pendiente|procesando|ok|error_reintentable|error_definitivo], intentos, proximo_intento_at, ultimo_error, lock_token)
- `integracion_logs` (empresa_id, metodo, endpoint, request (sanitizado), response, http_status, duracion_ms, correlation_id) — retención 90 días
- `alertas` (empresa_id, tipo, nivel, mensaje, referencia, resuelta_at)

**Relaciones clave**: empresa 1–N sucursal 1–N (almacén, caja, serie); comprobante N–1 tercero, 1–N items, 1–N cuotas; NC/ND N–1 comprobante afectado; comprobante 1–N movimientos_inventario (polimórfico); comprobante 1–1 cxc; resumen/baja N–N comprobantes vía items.

---

## 6. Estructura backend y frontend

### 6.1 Backend (Laravel)
```
app/
  Core/            Tenancy (EmpresaScope, BelongsToEmpresa, ResolveEmpresa middleware), Money, Enums, Idempotency
  Modules/
    Auth/ Empresas/ Organizacion/ Seguridad/ Terceros/ Catalogo/ Inventario/
    Compras/ Ventas/ Pos/ Documentos/(Cotizaciones, NotasVenta) Facturacion/ Guias/
    Caja/ Cuentas/ Reportes/ Dashboard/ Sire/ Configuracion/
      ├─ Models/ Enums/ Actions/ Services/ Http/{Controllers,Requests,Resources}/ Policies/ Jobs/ Events/ Listeners/ routes.php
  Integrations/SunatApi/
      SunatGateway (interface) · HttpSunatGateway · FakeSunatGateway
      Resources/ (FacturasApi, BoletasApi, NotasApi, GuiasApi, ResumenesApi, BajasApi, RetencionesApi, PercepcionesApi, LiquidacionesApi, EmpresaApi, SeriesApi, SucursalesApi, ConsultasApi, ReportesApi, SireApi, CatalogosApi)
      Mappers/ (Comprobante → payload factura/boleta/nota; Guia → payload 09/31; …)
      DTO/ ApiResponse, ApiError (clasificación)  · Exceptions/
```
- Cliente HTTP: `Http::baseUrl()->withHeaders(X-Api-Key/Secret)->timeout(30)->connectTimeout(5)`, `correlation_id`, log sanitizado.
- Reglas: Controllers → Actions (transacción) → Events (`ComprobanteEmitido`) → Listeners (kardex, CxC, caja, outbox).

### 6.2 Frontend (React)
```
src/
  app/ (router, providers, layout, guards por permiso)
  components/ui/ (shadcn generados)  components/shared/ (DataTable, FormField, MoneyInput, DocumentStatusBadge, SunatStatusBadge, EntityCombobox, DateRangePicker, ConfirmDialog, PageHeader, EmptyState)
  features/<modulo>/ (api.ts [TanStack Query hooks], schemas.ts [Zod], pages/, components/)
  lib/ (http client axios+sanctum, money, formatters, permissions)
  hooks/ (useEmpresaActiva, usePermission, useDebounce, useHotkeys)
```
- Un `DataTable` genérico (server-side: paginación, orden, filtros) reutilizado en todos los listados.
- Un `DocumentoForm` base (cabecera + grid de ítems + totales) reutilizado en factura, boleta, NC, ND, cotización, nota de venta, compra.
- Cálculo de totales en front solo como vista previa; backend es la fuente.

---

## 7. Endpoints internos (API REST `/api`)

Todas autenticadas (Sanctum) salvo login; contexto de empresa por cabecera `X-Empresa-Id` validada contra membresía. Respuesta uniforme `{data, meta, message, errors}`. Listados: `?page, per_page, sort, filter[...]`.

| Módulo | Rutas |
|---|---|
| Auth | `POST /auth/login`, `POST /auth/logout`, `GET /auth/me`, `POST /auth/empresa-activa`, `POST /auth/2fa/*`, `POST /auth/password/*` |
| SaaS público | `GET /saas/planes`, `POST /saas/registro` (crea cuenta + usuario owner + trial), verificación de correo |
| Cuenta | `GET /cuenta`, `GET /cuenta/suscripcion`, `POST /cuenta/suscripcion/cambiar-plan`, `GET /cuenta/uso`, `CRUD /cuenta/empresas` (respeta límites del plan) |
| Superadmin | `CRUD /admin/planes`, `GET/PATCH /admin/cuentas` (suspender/reactivar), `GET /admin/metricas`, `CRUD /admin/detraccion-bienes|percepcion-regimenes`, `POST /admin/cuentas/{id}/impersonar` (auditado) |
| Empresas / configuración SUNAT-API | `GET/PUT /empresa`, `GET /empresa/integracion`, `PUT /empresa/integracion` (url, api_key, api_secret → verifica con `GET /empresa` de la API), `POST /empresa/integracion/probar`, `POST /empresa/integracion/registrar` (→ API `/registro` multipart), `PUT /empresa/integracion/sunat` (SOL, client_id/secret GRE, entorno → API `PUT /empresa`), `POST /empresa/integracion/certificado` (→ API `/empresa/certificado`), `POST /empresa/logo`, `PUT /empresa/regimen`, `POST /empresa/integracion/credenciales/regenerar`, `POST /empresa/integracion/credenciales/recuperar[/verificar]`, `GET /empresa/integracion/uso` (→ `/suscripcion/uso`) |
| Organización | `CRUD /sucursales`, `CRUD /almacenes`, `CRUD /cajas`, `CRUD /series` (+`PATCH /series/{id}/estado`) |
| Seguridad | `CRUD /usuarios`, `CRUD /roles`, `GET /permisos`, `PUT /usuarios/{id}/accesos` |
| Terceros | `CRUD /terceros` (`filter[rol]=cliente|proveedor|transportista`), `GET /terceros/consulta-documento?tipo_doc&num_doc`, `GET /terceros/{id}/estado-cuenta`, `CRUD /vehiculos`, `CRUD /conductores` |
| Catálogo | `CRUD /productos`, `GET /productos/buscar?q` (POS, barcode), `CRUD /categorias|marcas|unidades|listas-precio`, `POST /productos/importar`, `GET /catalogos/{catalogo}`, `GET /catalogos/ubigeo/*`, `GET /catalogos/producto-sunat*` (proxy+cache) |
| Inventario | `GET /stocks`, `GET /kardex?producto_id&almacen_id&desde&hasta`, `POST /ajustes-inventario`, `CRUD /transferencias` (+`/{id}/confirmar`), `CRUD /inventarios-fisicos` (+`/{id}/cerrar`) |
| Compras | `CRUD /ordenes-compra`, `CRUD /compras` (+`POST /compras/{id}/validar-cpe`), `CRUD /liquidaciones-compra` (+enviar, pagos, reversion, `GET /reporte-retenciones`) |
| Ventas/Facturación | `POST /ventas` (Idempotency-Key) · `GET /comprobantes` · `GET /comprobantes/{id}` · `PUT /comprobantes/{id}` (corregir rechazado) · `POST /comprobantes/{id}/enviar` · `POST /comprobantes/enviar-pendientes` · `GET /comprobantes/{id}/{xml|cdr|pdf}` · `POST /comprobantes/{id}/anular` (decide RA / RC / NC) · `POST /comprobantes/{id}/sincronizar` · `POST /comprobantes/{id}/enviar-correo` · `POST /notas-credito` · `POST /notas-debito` · `POST /ventas/masivo` |
| Resúmenes/Bajas | `GET/POST /resumenes`, `POST /resumenes/{id}/enviar`, `GET /resumenes/{id}/estado`; `GET/POST /bajas` (RA/RR), `POST /bajas/{id}/enviar`, `GET /bajas/{id}/estado` |
| Guías | `CRUD /guias` (`tipo=09|31`), `POST /guias/{id}/enviar`, `GET /guias/{id}/estado`, `GET /guias/{id}/{xml|cdr|pdf}` |
| Retenciones/Percepciones | `CRUD /retenciones`, `CRUD /percepciones` (+enviar, descargas, revertir) |
| Documentos internos | `CRUD /cotizaciones` (+`PATCH /{id}/estado`, `POST /{id}/convertir`, `GET /{id}/pdf`), `CRUD /notas-venta` (+pagos, `POST /{id}/facturar`, pdf) |
| POS | `GET /pos/contexto` (caja, turno, series, lista precios), `POST /pos/ventas` (Idempotency-Key), `GET /pos/ticket/{id}` |
| Caja | `POST /caja-turnos/abrir`, `POST /caja-turnos/{id}/cerrar`, `GET /caja-turnos/{id}/arqueo`, `CRUD /caja-movimientos`, `CRUD /cuentas-bancarias` |
| Cuentas | `GET /cxc`, `POST /cxc/{id}/cobros`, `DELETE /cobros/{id}`, `GET /cxp`, `POST /cxp/{id}/pagos`, `GET /cxc/aging`, `GET /cxp/aging` |
| Consultas SUNAT | `GET /sunat/estado`, `GET /sunat/consultar-cpe`, `POST /sunat/consultar-cdr`, `GET /sunat/exportar-zip` |
| Reportes | `GET /reportes/{ventas|compras|kardex|utilidad|caja|cxc|cxp|productos|vendedores}` (`formato=json|excel|pdf`); tributarios proxy: `GET /reportes/sunat/{registro-ventas|ventas-consolidado|notas|cobranzas|por-cliente|por-sucursal|documentos-internos}` |
| Dashboard | `GET /dashboard/resumen`, `/dashboard/ventas-series`, `/dashboard/top-productos`, `/dashboard/top-clientes`, `/dashboard/estado-sunat`, `/dashboard/alertas` |
| SIRE | `POST /sire/activar|desactivar`, `GET /sire/periodos`, `GET /sire/rce/{periodo}/{propuesta|resumen|comprobantes}`, acciones, tickets, ajustes, reconciliación (proxy 1:1) |
| Config/Auditoría | `GET/PUT /configuracion`, `CRUD /metodos-pago`, `CRUD /tipos-cambio`, `GET /auditoria`, `GET /integracion/logs`, `GET /integracion/outbox` (+`POST /{id}/reintentar`), `GET/PATCH /alertas` |
| Webhook | `POST /webhooks/sunat/{empresa_uuid}` (cuando se documente payload; firmado/secret en URL) |

---

## 8. Flujos de negocio e integración SUNAT

### 8.0 Alta SaaS
1. Visitante elige plan → `POST /saas/registro` → crea `cuenta` (trial), usuario owner (rol "Propietario") y verifica correo.
2. El owner crea su primera empresa (RUC, consulta de datos) dentro de los límites del plan.
3. Middleware `CuentaActiva`: cuenta vencida/suspendida ⇒ solo lectura + pantalla de pago; nunca se borran datos ni se bloquean descargas de XML/CDR/PDF (obligación tributaria del cliente).
4. Límites del plan SaaS validados en el alta de empresas, usuarios, sucursales y emisión (`uso_saas_mensual`).

### 8.1 Asistente de configuración SUNAT/API (lo hace cada cliente)
Pantalla **Configuración ▸ Facturación electrónica**, por pasos; hasta completarla, la emisión electrónica está bloqueada (se permiten cotizaciones, notas de venta e inventario).
1. **Conexión API** — dos opciones:
   - *Ya tengo credenciales*: ingresa `URL base`, `api_key`, `api_secret` → validación anti-SSRF de la URL → `GET /empresa` con esas cabeceras → si el `ruc` devuelto ≠ RUC de la empresa, se rechaza → estado `verificada`.
   - *Registrarme en la API*: formulario de `POST /registro` (RUC, razón social, dirección, ubigeo, SOL, certificado .pfx + clave, régimen, entorno, client_id/secret) → guarda `api_key`/`api_secret` cifrados y muestra el secret una sola vez.
2. **Datos SUNAT** — client_id/client_secret (GRE), entorno `beta|production` → `PUT /empresa`. **Usuario/clave SOL solo se envían en `/registro`**: la colección no documenta cómo cambiarlos después (I18). Certificado → `POST /empresa/certificado`. No se persisten en el sistema; solo se marca `*_configurado` y la fecha de vencimiento del certificado (si la API la devuelve en `GET /empresa`).
3. **Régimen tributario** — `tax_regime`, `nrus_categoria`, `igv_rate_override` → `PUT /empresa`; se muestra `tasa_igv_vigente`.
4. **Datos de impresión** — logo (`POST /empresa/logo`), teléfonos, correos, mensaje de agradecimiento.
5. **Agentes y SPOT** — ¿agente de retención? ¿agente de percepción? cuenta de detracciones del Banco de la Nación.
6. **Establecimientos y series** — sucursal principal `cod_local 0000` (`POST /sucursales`) y series (`POST /series` o `/series/init-defaults`); se guardan `api_sucursal_id`/`api_serie_id`.
7. **Preferencias de envío** — modo de boleta por defecto (individual/resumen), envío diferido sí/no.
8. **Prueba** — en beta: emitir factura y boleta de prueba y consultar su estado → luego el cliente cambia a `production`.
Mantenimiento: "Probar conexión", "Regenerar credenciales" (`/empresa/credenciales/regenerar`), "Recuperar credenciales" (`/credenciales/recuperar` + `/verificar`), estado del plan API (`/suscripcion/uso`). Todo cambio se audita.

### 8.2 Venta (POS o formulario) — transacción atómica local
```
POST /ventas (Idempotency-Key)
 └ DB::transaction
    1. Validar (§11) + lock serie (SELECT … FOR UPDATE) → correlativo+1
    2. Insertar comprobante + items + cuotas/anticipos/descuentos (sunat_status = no_enviado)
    3. Kardex: salida por ítem (lock fila stock; valida negativo)
    4. Caja: ingresos por cada pago (contado) | CxC + cuotas (crédito)
    5. Outbox: {operacion: crear}
 └ after commit → Job EmitirComprobante
```
**Job EmitirComprobante** (cola `sunat-emision`, `WithoutOverlapping` por documento, rate limit por empresa):
1. Si circuit local abierto o `/sunat/estado.disponible=false` → reprogramar.
2. Mapper → payload (con `correlativo` explícito y `enviar_automatico` según config).
3. `POST /facturas|/boletas|/notas-credito|/notas-debito`.
4. Éxito → guardar `api_id`, totales, hash/qr, `sunat_status`. Si `enviado` → programar Job `ConsultarEstado` (backoff 10s, 30s, 2m, 10m, 1h).
5. Error → clasificar (§12).
**Job ConsultarEstado**: `GET /{recurso}/{api_id}` hasta `aceptado|rechazado`; al aceptar descargar y almacenar XML/CDR (opcional, bajo demanda con caché). Webhook (cuando exista) acelera y el polling queda como respaldo.

### 8.3 Boletas
- **Ambos modos disponibles; el usuario elige antes de emitir cada boleta** (selector "Envío: Inmediato / Resumen diario" en POS y formulario, preseleccionado con `boleta_envio_default` de la empresa). Se guarda en `comprobantes.envio_modo`.
  - `individual`: `enviar_automatico=true` (o `false` si la empresa usa envío diferido) → igual que facturas.
  - `resumen`: `solo_registro=true` → queda `pendiente` → Scheduler diario 23:30 (y recuperación hasta D+6) `POST /resumenes {fecha_resumen}` por cada fecha con pendientes → polling `GET /resumenes/{id}/estado` → actualizar estado de cada boleta. También se puede generar el resumen a mano desde **Facturación ▸ Resúmenes diarios**.
  - Antes de cada RC, las boletas `individual` aún pendientes de esa fecha se envían individualmente (ver riesgo §2.3).
  - Una boleta en modo `resumen` puede pasarse a envío inmediato mientras siga pendiente (`POST /boletas/{id}/enviar`).
- Consumidor final sin documento: `tipo_doc 0`, solo si total < S/ 700.
- NRUS: solo boletas; `tipo_operacion` lo pone la API (0113).

### 8.4 Envío diferido / contingencia
- `envio_diferido=true` o caída SUNAT ⇒ crear con `enviar_automatico=false` (estado `pendiente`) y enviar luego con `POST /{id}/enviar` o `POST /facturas/enviar-pendientes` (scheduler fin de día). Pantalla "Pendientes de envío" con acción masiva.

### 8.5 Rechazo y corrección
`rechazado` → alerta + bandeja "Rechazados" → editar (cliente/ítems) → `PUT /{recurso}/{api_id}` (auto-reenvía; guías con payload completo) → polling. Las correcciones de ítems revierten y re-aplican kardex/CxC en transacción local. Si el rechazo es por error de datos no corregible → anular local (libera stock) y documentar.

### 8.6 Anulación (acción única "Anular" que decide la vía)
| Documento | Estado | Plazo | Vía |
|---|---|---|---|
| Cualquiera | no enviado/pendiente/rechazado | — | Anulación local (boleta: `DELETE /boletas/{id}`) |
| Factura, NC, ND | aceptado | ≤ 7 días | RA `POST /anulaciones` |
| Factura | aceptado | > 7 días | NC motivo 01 |
| Boleta | aceptada | ≤ 7 días | RC `POST /resumenes {anular:[{id: api_id, motivo}]}` |
| Boleta | aceptada | > 7 días | NC (serie BC01) motivo 01 |
| Retención / Percepción | aceptado | plazo | RR `POST /reversiones` |
| Liquidación compra | aceptada, sin pagos | ≤ 5.º día | `POST /liquidaciones-compra/{id}/reversion` |
Efectos: reversión de kardex (motivo `devolucion_venta`/anulación), extorno de caja o saldo a favor, cierre de CxC. Se aplican solo al confirmarse `aceptado` de RA/RC/NC (estado intermedio `anulacion_en_proceso`).

### 8.7 Notas de crédito / débito
- NC desde comprobante origen: precarga ítems; motivos Cat.09; 01/02/06 = total (ítems completos); 07 = devolución parcial (cantidades ≤ vendidas − devueltas); 04/05 = descuentos (sin stock); moneda = la del origen. Efectos: kardex (06/07/01), CxC (reduce saldo) o egreso de caja (devolución de dinero).
- ND: motivos Cat.10 (01 mora, 02 aumento, 03 penalidad) → incrementa CxC.

### 8.8 Guías de remisión
- GRR desde venta (despacho), transferencia entre almacenes (motivo 04, `partida_ruc/llegada_ruc = propio`, cod_local) o manual. Modalidad 01 → transportista; 02 → vehículo + conductor(es), o indicador M1/L.
- GRT (si empresa es transportista): remitente + `doc_relacionado` obligatorio; solo producción.
- Estado vía ticket: `GET /guias-remision/{id}/estado` (polling).
- La factura vincula guías en `guias[{tipo_doc:"09", nro_doc}]`.

### 8.9 Cotizaciones y notas de venta (decisión)
Se gestionan **localmente** (fuente de verdad propia, PDF propio con dompdf) para no consumir cupo del plan ni depender de la API en preventa. Conversión cotización → venta/comprobante y nota de venta → factura/boleta (sin doble descuento de stock: la NV ya descontó; el comprobante la referencia). Los endpoints `/cotizaciones` y `/notas-venta` de la API quedan disponibles como alternativa futura.

### 8.10 Compras, retenciones, percepciones, liquidaciones
- Compra: registrar comprobante del proveedor → `GET /consultar-cpe` (valida existencia/estado) → entrada a kardex (costo promedio) → CxP.
- Pago a proveedor (si empresa es agente de retención y proveedor no es buen contribuyente/agente): genera Retención 3% `POST /retenciones` agrupando documentos pagados.
- Cobro con percepción: en la factura (bloque `percepcion`) o comprobante de percepción `POST /percepciones` al cobrar.
- Liquidación de compra (proveedor persona natural sin RUC): `POST /liquidaciones-compra` → kardex entrada → pagos → reporte 617.

### 8.11 Caja y cobranzas
Turno obligatorio para POS. Cada cobro/pago = `caja_movimiento` (efectivo afecta arqueo; tarjeta/transferencia/Yape van a cuenta bancaria). Cierre: declarado vs sistema → diferencia auditada. Pagos de comprobantes se registran **solo localmente** (fuente de verdad); sincronizar a `/facturas/{id}/pagos` queda opcional (para usar `/panel/cobranzas` de la API).

### 8.12 Schedulers
| Tarea | Frecuencia |
|---|---|
| Procesar outbox reintentables | cada minuto |
| Polling de estados (`enviado`, tickets RC/RA/GRE) | cada 2 min |
| Resumen diario de boletas | diario 23:30 + recuperación D+1…D+6 |
| Enviar pendientes (envío diferido) | configurable (fin de día) |
| Alertas: certificado, cupo, rechazos sin atender, RC por vencer, stock mínimo, cuotas vencidas | diario 07:00 |
| Sync uso de plan `/suscripcion/uso` | cada hora |
| Tipo de cambio | diario |
| Limpieza logs / idempotency_keys | diario |

---

## 9. Multiempresa y aislamiento

- **Modelo**: BD única, esquema compartido. Jerarquía de aislamiento: `cuenta` (suscriptor SaaS) → `empresa` (RUC) → sucursal/almacén. `empresa_id` en cada tabla de negocio; `cuenta_id` en empresas, usuarios y facturación SaaS. Un usuario solo puede pertenecer a empresas de su cuenta.
- Trait `BelongsToEmpresa`: global scope + autoasignación de `empresa_id` al crear; prohibido `withoutGlobalScopes` fuera de módulo admin (regla de code review + test).
- Middleware `ResolveEmpresa`: lee `X-Empresa-Id`, verifica `empresa_user` activo, fija contexto (`app(EmpresaContext)`) y `setPermissionsTeamId()`.
- Validaciones `exists`/`unique` siempre con `where empresa_id` (helper `Rule::existsInEmpresa`).
- Route model binding respeta el scope ⇒ ID ajeno = 404.
- Credenciales y URL de la API por empresa (ingresadas por el cliente); el cliente HTTP se construye por `EmpresaContext` (nunca credencial global). Si la integración no está `verificada`, la emisión electrónica responde 409 con enlace al asistente.
- Jobs serializan `empresa_id` y restablecen contexto (middleware de job).
- Archivos: `storage/empresas/{uuid}/...`; descargas vía controlador autorizado (nunca URL pública directa).
- Caché con prefijo `empresa:{id}:`.
- Usuario multiempresa: selector de empresa en el header; roles distintos por empresa.
- Superadmin plataforma separado (guard/rol global) para alta de empresas y soporte.

---

## 10. Interfaces y navegación (shadcn/ui)

**Layout**: `Sidebar` colapsable (grupos por módulo, filtrado por permisos) + header (selector empresa/sucursal, estado SUNAT con `Badge`, notificaciones `Popover`, menú usuario `DropdownMenu`) + `Breadcrumb`. Atajos con `Command` (Ctrl+K: buscar cliente, producto, comprobante, acción).

**Navegación**
```
Dashboard
Ventas ▸ POS · Nueva venta · Comprobantes · Notas de crédito/débito · Cotizaciones · Notas de venta · Guías de remisión
Facturación SUNAT ▸ Monitor (pendientes/rechazados/enviados) · Resúmenes diarios · Comunicaciones de baja/Reversiones · Retenciones · Percepciones · Consultar CPE · Exportar ZIP
Compras ▸ Órdenes · Compras · Liquidaciones de compra · SIRE RCE
Inventario ▸ Productos · Categorías/Marcas/Unidades · Stock · Kardex · Ajustes · Transferencias · Inventario físico
Caja ▸ Turnos · Movimientos · Cuentas bancarias
Cuentas ▸ Por cobrar · Por pagar
Terceros ▸ Clientes · Proveedores · Transportistas/Vehículos/Conductores
Reportes ▸ Comerciales · Tributarios
Configuración ▸ Empresa · Facturación electrónica (asistente SUNAT/API) · Sucursales/Almacenes/Cajas · Series · Usuarios y roles · Métodos de pago · Tipo de cambio · Auditoría · Logs de integración
Mi cuenta (owner) ▸ Empresas · Plan y facturación · Uso
Plataforma (superadmin) ▸ Cuentas · Planes · Detracción/Percepción (tablas generales) · Métricas
```
- Banner persistente (`Alert`) mientras la facturación electrónica no esté configurada, con botón al asistente (`Stepper` con `Card` + `Progress`).

**Patrones de pantalla**
- Listados: `DataTable` (Table + filtros `Input/Select/DateRangePicker` + `Pagination` + acciones `DropdownMenu`) con `Badge` de estado comercial y SUNAT.
- Formularios: `Form` (RHF+Zod), `Card` por sección, `Combobox` (Command+Popover) para cliente/producto con búsqueda remota y alta rápida en `Dialog`, `Tabs` para datos adicionales (detracción, percepción, anticipos, guías, cuotas).
- Detalle de comprobante: `Sheet` lateral o página con timeline de estados SUNAT, botones XML/CDR/PDF (A4/A5/80/58), reenviar, corregir, anular (`AlertDialog`), enviar correo.
- POS: pantalla completa; grilla de productos + buscador/lector; carrito; `Dialog` de cobro multipago (efectivo con vuelto, tarjeta, transferencia, Yape/Plin), selección boleta/factura/nota de venta, impresión ticket automática; funciona con teclado (F2 buscar, F4 cobrar, F8 cliente).
- Feedback: `Sonner` (toasts), `Skeleton`, `Alert` para contingencia ("SUNAT no disponible: los comprobantes se enviarán automáticamente").
- Dashboard: `Card` KPI + charts shadcn (Recharts): ventas 12 meses, por sucursal, por método de pago, top productos/clientes, estado SUNAT, aging, alertas.
- Tema claro/oscuro, responsive (POS optimizado ≥1024px y tablet).

---

## 11. Validaciones comerciales y tributarias

### 11.1 Reglas generales de detracción y percepción (decisión: régimen general SUNAT)
Valores sembrados en tablas globales (`detraccion_bienes`, `percepcion_regimenes`), editables solo por el superadmin para seguir cambios normativos; el usuario nunca digita % ni montos.

**Detracción (SPOT)**
- Aplica a facturas cuando el producto/servicio tiene `detraccion_bien_id` y el **importe total de la operación (con IGV) > S/ 700** (montos en USD se convierten al tipo de cambio del día).
- Porcentajes de la regla general (Cat.54), entre otros: 037 demás servicios gravados 12%, 022 otros servicios empresariales 12%, 019 arrendamiento de bienes 10%, 020 mantenimiento y reparación de bienes muebles 12%, 030 contratos de construcción 4%, 027 transporte de carga 4%, 012 intermediación laboral 12%, 014 carnes y despojos 4%, 004 recursos hidrobiológicos 4%. La tabla completa se carga en el seeder y se revisa con un contador antes de producción.
- Monto = total × %; se informa a la API en `detraccion{tipo_operacion:"1001", cod_bien, cod_medio_pago:"001", cta_banco, porcentaje, monto}` y el depósito se redondea a entero según la norma general.
- La cuenta de detracciones del Banco de la Nación es obligatoria en la configuración si la empresa vende bienes/servicios sujetos.
- Venta a crédito con detracción: Σcuotas = total − detracción.
- Incompatible con percepción en el mismo comprobante.

**Percepción**
- Solo si la empresa está marcada como **agente de percepción** y el producto es `sujeto_percepcion`.
- Régimen por regla general (Cat.22): 01 venta interna 2% (cliente no agente/consumidor final), 02 adquisición de combustible 1%, 03 venta a agente de percepción 0.5%. El sistema propone el régimen según el producto (combustible ⇒ 02) y el cliente (marcado agente ⇒ 03; resto ⇒ 01).
- Base = importe total con IGV; se envía en el bloque `percepcion` de la factura o como comprobante 40 (`POST /percepciones`) al cobrar.

**Retención**
- Solo si la empresa es **agente de retención**: 3% (Cat.23 régimen 01) sobre lo pagado a proveedores que no son agentes de retención ni buenos contribuyentes, generado al registrar el pago (`POST /retenciones`).

**Comerciales**
- **Stock negativo prohibido** en todos los almacenes: toda salida (venta, nota de venta, transferencia, ajuste, devolución de compra) bloquea la fila de `stocks` (`SELECT … FOR UPDATE`), valida `cantidad ≥ solicitada` y falla con mensaje por ítem. El POS muestra stock disponible y no deja agregar más de lo disponible. Los servicios no controlan stock. Lotes FEFO si maneja lotes.
- La corrección de un comprobante rechazado y la anulación revalidan stock antes de reaplicar movimientos.
- Límite de crédito y cuotas vencidas del cliente (bloquear o requerir permiso `ventas.override_credito`).
- Precio mínimo / descuento máximo por rol.
- Caja con turno abierto para cobros en efectivo; cierre con diferencias registra auditoría.
- NC: cantidad ≤ vendida − ya acreditada; monto ≤ saldo acreditable.
- No editar/eliminar documentos emitidos; solo vías tributarias.

**Tributarias**
- Factura: cliente RUC (tipo 6, 11 dígitos, dígito verificador) salvo exportación (0200, doc 0/7/A); serie F***; boleta serie B***; NC/ND serie coincide con el tipo del afectado (F→FC/FD, B→BC/BD).
- Boleta ≥ S/ 700 exige identificación (DNI/CE/RUC/Pasaporte).
- DNI 8 dígitos; RUC 11 con módulo 11; CE ≤12 alfanumérico.
- Fecha de emisión: no futura; atraso máximo según tipo (factura: plazo de envío SUNAT; configurable).
- `tip_afe_igv` válido según régimen: NRUS solo boletas, sin NC/ND/facturas; exportación ⇒ 40; IVAP ⇒ 17 con 4%.
- Gratuitas (11–16, 21, 31–37): `precio_unitario 0` y `mto_valor_unitario > 0`; leyenda la genera la API.
- ICBPER: factor vigente parametrizado por año.
- ISC: sistema (Cat.08) y tasa requeridos si producto afecto.
- Crédito: `cuotas` obligatorias, Σcuotas = monto neto pendiente, fechas > emisión; `fecha_vencimiento` = última cuota.
- Detracción, percepción y retención: según §11.1.
- Emisión electrónica bloqueada si la integración de la empresa no está `verificada` o la cuenta SaaS no está activa.
- Anticipos: documento previo aceptado del mismo cliente con saldo de anticipo suficiente; tipo 02 (factura) / 03 (boleta).
- Moneda: NC/ND en la moneda del afectado; USD requiere tipo de cambio del día.
- Plazos: RA/RC ≤ 7 días; reversión liquidación ≤ 5.º día; guías: fecha traslado ≥ emisión.
- Guías: ubigeos válidos (6 dígitos), peso > 0, modalidad 01 ⇒ transportista con RUC (+nro_mtc); 02 ⇒ placa + conductor con licencia, salvo M1/L; motivo 04 ⇒ mismo RUC y cod_local distintos.
- Correlativo: único por empresa+tipo+serie; nunca reutilizar salvo corrección PUT del mismo documento.

---

## 12. Errores, reintentos e idempotencia

### 12.1 Clasificación de errores de la API
| Clase | Señal | Acción |
|---|---|---|
| Validación | `estado=error` + `errores{}` (4xx de validación) | `error_definitivo`; mostrar campos al usuario; no reintentar |
| Credenciales | 401/403 | `error_definitivo` + alerta crítica empresa; pausar outbox de la empresa |
| Cupo / plan | (código por confirmar) | Pausar emisión, alerta, permitir registro local |
| Duplicado serie-correlativo | (código por confirmar) | Reconciliar: `GET /{recurso}?serie=&correlativo=` → adoptar `api_id` si coincide cliente/total; si no coincide, alerta de conflicto |
| Rechazo SUNAT | `sunat_status=rechazado` | Bandeja de rechazados, corrección §8.5 |
| Transitorio | timeout, 5xx, 429, conexión, `circuit=open` | `error_reintentable` con backoff exponencial + jitter (30s, 1m, 5m, 15m, 1h, 3h; máx 10) |

### 12.2 Idempotencia
- **Frontend → backend**: `Idempotency-Key` (UUID por intento de venta) en `POST /ventas`, `/pos/ventas`, cobros y pagos; tabla `idempotency_keys` devuelve la misma respuesta ante doble clic o reintento de red.
- **Backend → API**: correlativo asignado localmente y enviado explícito ⇒ el par serie-correlativo es la clave natural. Antes de cada reintento de `crear` tras timeout: consultar `GET /{recurso}?serie=&correlativo=`; si existe, no se recrea. Si la API publica cabecera de idempotencia, añadir `Idempotency-Key = {empresa}-{tipo}-{serie}-{correlativo}`.
- Outbox con `lock_token` y `WithoutOverlapping` ⇒ un documento nunca se procesa en paralelo.
- `enviar`/`reenviar` son seguros (API no duplica aceptados).

### 12.3 Resiliencia
- Circuit breaker local por empresa (fallos consecutivos → abierto 60s → half-open) + consulta `/sunat/estado` antes de lotes.
- Rate limit de salida por empresa (Redis) para respetar límites por RUC.
- Ventas nunca se bloquean por la API: el documento queda local y la cola lo procesa (salvo validación definitiva).
- Dead-letter: tras máximo de intentos → `error_definitivo` + alerta + reintento manual desde UI.
- Logs de integración con `correlation_id` visibles en Configuración ▸ Logs.

---

## 13. Seguridad, rendimiento y escalabilidad

**Seguridad**
- Sanctum SPA (cookies HttpOnly, SameSite, CSRF), sesiones con expiración, 2FA para administradores.
- Autorización: Policies + permisos granulares (`modulo.accion`, ej. `comprobantes.anular`, `caja.cerrar`, `ventas.descuento_extra`).
- Secretos (`api_secret`, `sol_pass`, `client_secret` SIRE) con cast `encrypted`; nunca en logs (sanitizador) ni en respuestas.
- Rate limiting en login y endpoints sensibles; bloqueo por intentos.
- Validación estricta (Form Requests), mass-assignment protegido, consultas parametrizadas.
- Subidas: validar MIME/tamaño (.pfx, imágenes, Excel); antivirus opcional.
- Cabeceras HTTP de seguridad (HSTS, CSP, X-Frame-Options), HTTPS obligatorio.
- Auditoría: quién/cuándo/qué (antes/después) en maestros, documentos, caja, permisos, configuración.
- Backups cifrados; principio de mínimo privilegio en BD.

**Rendimiento**
- Índices compuestos: `(empresa_id, fecha_emision)`, `(empresa_id, sunat_status)`, `(empresa_id, tercero_id)`, `(empresa_id, tipo, serie, correlativo)`, `(almacen_id, producto_id)`, `(empresa_id, producto_id, fecha)` en kardex.
- Paginación servidor en todo listado; eager loading; API Resources sin N+1.
- Caché: catálogos, ubigeo, configuración, permisos.
- Reportes pesados en cola con descarga posterior (notificación).
- Saldos de stock materializados en `stocks` (kardex como historial).
- Frontend: code-splitting por ruta, TanStack Query con staleTime, virtualización en grids grandes del POS.

**Escalabilidad**
- App stateless (sesión/caché/cola en Redis) ⇒ escalado horizontal tras balanceador.
- Colas separadas: `sunat-emision`, `sunat-consulta`, `reportes`, `default`; workers escalables vía Horizon.
- Archivos en S3 compatible.
- MySQL con réplica de lectura para reportes cuando el volumen lo exija.

---

### Auditoría de seguridad (2026-12-24)

Revisión contra OWASP Top 10 / API Top 10. Aislamiento entre empresas: sin fugas (contexto validado, scopes, reglas `exists` filtradas, jobs con contexto, archivos por empresa). Corregido y con pruebas (`tests/Feature/Seguridad/EndurecimientoTest.php`, `UrlGuardTest`):

- **Alta.** Escalada de privilegios: con `usuarios.crear/editar` o `roles.crear/editar` se podía crear un Administrador, cambiar la clave de un Administrador o sumarse permisos. Ahora nadie otorga ni gestiona permisos que no tiene (`Seguridad/Support/Delegacion`); el Administrador sigue pudiendo todo.
- **Alta.** El panel de plataforma exige verificación en dos pasos al superadmin (`auth.superadmin_dos_pasos`, `SUPERADMIN_DOS_PASOS`); sin ella, solo puede entrar a activarla.
- **Media.** SSRF por DNS rebinding e IPv6 en la URL de la API: se validan registros A y AAAA y la IP validada se fija en la conexión (CURLOPT_RESOLVE).
- **Media.** Fuerza bruta contra un correo desde muchas IP: tope de 20 fallos por correo en 15 minutos; fallos, bloqueos, códigos de dos pasos erróneos y cierres de sesión quedan en la auditoría (sin contraseñas).
- **Media.** Tope general de 240 peticiones por minuto por usuario (o IP) en toda la API.
- **Media.** Cabeceras de seguridad en todas las respuestas (nosniff, X-Frame-Options, Referrer-Policy, Permissions-Policy, CSP de la API, HSTS en https).
- **Media.** Cambiar el propio correo o contraseña pide la contraseña actual.
- **Media.** Inyección de fórmulas en los Excel exportados: el texto se escribe siempre como texto.
- **Media.** El RUC es único en toda la plataforma también al agregar empresas a una cuenta.
- **Media.** La cookie de sesión es solo https cuando `APP_URL` usa https.

Segunda tanda: pagos SaaS idempotentes (doble clic no duplica; candado también sin empresa), límite de empresas activas validado con la cuenta bloqueada, al eliminar una empresa se borra su carpeta de archivos (logo, icono, fotos), códigos de recuperación guardados como hash y consumidos con bloqueo.

Primer arranque: ya no hay superadmin con clave fija en el seeder. Mientras no exista ninguno, el login lleva a `/instalacion`, donde se crea (contraseña de 12+ con mayúsculas, minúsculas y números; en producción, además, el `INSTALACION_TOKEN` del `.env`); con un candado, solo una vez. Después pide activar los dos pasos.

Tercera tanda: desactivar los dos pasos o renovar los códigos de recuperación pide la contraseña y además el código de la aplicación (o uno de recuperación). La sesión de soporte del superadmin dentro de una cuenta dura `IMPERSONACION_MINUTOS` (60 por defecto): al vencer se cierra toda la sesión y queda en la auditoría. No se exige el correo confirmado hasta tener correo de producción (bloquearía a los clientes).

Recuperación de cuenta: «¿La olvidó?» responde igual exista o no el correo (y envía después de responder, sin diferencia de tiempo); el enlace vence en 60 min y es de un solo uso; el token se quita de la barra de direcciones. Al restablecer se cierran las sesiones, llega un aviso al correo y los dos pasos se siguen pidiendo; el superadmin, con la regla de 12+. Cambiarle la contraseña a otro cierra sus sesiones y le avisa. Perdió el teléfono y los códigos: al usuario se los quita el propietario o el administrador de su única empresa; al propietario, soporte (ficha de la cuenta); ambos con su contraseña, auditado y con aviso. Superadmin sin acceso: `php artisan superadmin:recuperar {email}` en el servidor.

Producción: guía `docs/DESPLIEGUE.md` (Nginx en un solo dominio, cabeceras y CSP del frontend, cola, cron, actualización), `php artisan sistema:verificar-produccion` (falla si falta algo obligatorio) y `backend/scripts/respaldo.sh` (base + archivos, atómico, 30 días). El script de `index.html` pasó a `public/icono-inicial.js` para que la CSP no necesite excepciones.

Pendiente: `openspout` tiene un aviso de agotamiento de memoria con archivos manipulados (la versión corregida exige PHP 8.4; mitigado por el tope de 2 MB de las importaciones); aplicar la CSP (empieza en modo informe) tras revisarla en el servidor.

## 14. Matriz de pruebas

### 14.1 Técnicas
| Tipo | Herramienta | Alcance |
|---|---|---|
| Unitarias | Pest/PHPUnit | TaxCalculator (todas las afectaciones), mappers payload (snapshot JSON por escenario §1.4), validadores RUC/DNI, reglas de anulación, kardex costo promedio |
| Feature | Pest + `FakeSunatGateway` / `Http::fake` | Endpoints internos, transacciones, permisos, aislamiento multiempresa |
| Contrato | Colección Postman en **beta** (Newman/Postman CLI en CI nocturno) | Escenarios §1.4 contra API real beta |
| Integración E2E | Playwright | POS, venta crédito, NC, anulación, cierre de caja |
| Frontend | Vitest + Testing Library | Componentes compartidos, schemas Zod |
| Carga | k6 | POS 50 ventas/min por empresa; outbox 1.000 docs |
| Seguridad | Tests de acceso cruzado, OWASP ZAP | IDOR entre empresas, permisos |

### 14.2 Funcionales (extracto obligatorio)
| ID | Caso | Resultado esperado |
|---|---|---|
| T01–T24 | Cada escenario F1–F24 | Payload correcto, aceptado en beta, totales = API |
| T25–T32 | B1–B8 | Idem; B6 queda pendiente y entra en RC |
| T33–T38 | NC1–NC6 | Kardex/CxC ajustados según motivo |
| T39–T43 | ND1–ND5 | CxC incrementada |
| T44–T46 | RC envío / anulación / manual | Estados de boletas actualizados |
| T47–T50 | RA factura / lote / NC / manual | Documentos `anulado`; kardex revertido |
| T51–T56 | GRR G1–G6 | Ticket consultado hasta aceptado |
| T57–T63 | GRT T1–T7 | Validado en producción controlada |
| T64–T70 | Retenciones, percepciones, reversiones | — |
| T71 | Liquidación de compra + pagos + reversión | Bloqueo si tiene pagos o fuera de plazo |
| T72 | Timeout al crear factura | Sin duplicado; reconciliado por serie-correlativo |
| T73 | API caída (circuit open) | Venta registrada, envío posterior automático |
| T74 | Rechazo → corrección PUT → aceptado | — |
| T75 | Doble clic en cobrar POS | Una sola venta (Idempotency-Key) |
| T76 | Usuario empresa A pide recurso de B | 404 |
| T77 | Venta concurrente misma serie (2 cajas) | Correlativos únicos y consecutivos |
| T78 | Stock concurrente último ítem | Una venta pasa, otra falla con mensaje |
| T79 | Boleta ≥ S/700 sin DNI | Rechazo de validación local |
| T80 | NRUS intenta factura/NC | Bloqueado |
| T81 | Anulación factura > 7 días | Sistema propone NC |
| T82 | Cierre de caja con diferencia | Registrado y auditado |
| T83 | Cupo plan al 95% | Alerta visible |
| T84 | Certificado por vencer | Alerta 30/15/7 días |
| T85 | Boleta con envío "Inmediato" vs "Resumen diario" elegido al emitir | Inmediato: enviada sola; Resumen: entra al RC del día |
| T86 | RC del día con una boleta individual aún pendiente | Se envía individualmente antes del RC |
| T87 | Cliente ingresa credenciales API de otro RUC | Rechazado al verificar |
| T88 | URL de API apuntando a IP privada/localhost | Rechazada (anti-SSRF) |
| T89 | Emitir sin integración verificada | Bloqueado con enlace al asistente |
| T90 | Factura de servicio sujeto > S/ 700 | Detracción calculada con % de Cat.54; cuotas netas |
| T91 | Factura de servicio sujeto ≤ S/ 700 | Sin detracción |
| T92 | Venta con percepción a cliente agente / no agente / combustible | Régimen 03 / 01 / 02 automáticos |
| T93 | Cuenta SaaS vencida | Solo lectura; descargas permitidas |
| T94 | Límite de usuarios/empresas del plan alcanzado | Alta bloqueada con mensaje de mejora de plan |

---

## 15. Fases, prioridades y dependencias

| Fase | Entregables | Depende de | Prioridad |
|---|---|---|---|
| **F0 Fundaciones** (1–2 sem) | Repo, CI, Laravel+React+shadcn base, Sanctum, tenancy (scope, middleware), RBAC, auditoría, layout/navegación, DataTable/Form base, cliente `SunatGateway` + logs + fake | — | Crítica |
| **F1 SaaS, empresa e integración** (2–3 sem) | Cuentas, planes SaaS, registro público/trial, límites, superadmin; empresas; asistente SUNAT/API por cliente (conexión, registro, SOL, certificado, régimen, logo, agentes); sucursales/almacenes/cajas/series con sync API; catálogos (ubigeo, Cat. SUNAT, producto SUNAT, detracción, percepción); validación de inconsistencias en beta (§2) | F0 | Crítica |
| **F2 Maestros** (1–2 sem) | Terceros (+consulta RUC/DNI), productos/categorías/unidades/precios, importación Excel | F1 | Alta |
| **F3 Inventario** (2 sem) | Stocks, kardex costo promedio, ajustes, transferencias, inventario inicial | F2 | Alta |
| **F4 Ventas y facturación núcleo** (3 sem) | Venta factura/boleta (F1–F7, F10–F18, B1–B8), selector de envío de boleta (individual/resumen), outbox, jobs, polling, descargas, rechazados/corrección, envío diferido/contingencia, RC automático y manual | F3 | Crítica |
| **F5 Caja y POS** (2 sem) | Turnos, movimientos, multipago, POS completo, tickets | F4 | Crítica |
| **F6 Notas y anulaciones** (2 sem) | NC/ND, RA, RC anulación, acción "Anular" unificada, efectos en kardex/caja/CxC | F4 | Alta |
| **F7 CxC/CxP y crédito** (1–2 sem) | Cuotas, cobros, aging, estado de cuenta, ND mora | F5, F6 | Alta |
| **F8 Compras** (2 sem) | OC, compras con consultar-cpe, CxP, pagos a proveedores | F3, F7 | Alta |
| **F9 Cotizaciones y notas de venta** (1 sem) | Documentos internos, conversión | F4 | Media |
| **F10 Facturación avanzada** (2 sem) | Detracción, percepción (en factura y CPE 40), retención (20), RR, anticipos, exportación, masiva (F8, F9, F21–F24, R/P/RR) | F6, F8 | Media |
| **F11 Guías** (2 sem) | GRR (todas), GRT, vehículos/conductores, enlace con ventas y transferencias | F3, F4 | Media |
| **F12 Reportes y dashboard** (2 sem) | Reportes comerciales, tributarios (proxy API Excel/PDF), dashboard, alertas, exportar ZIP | F4–F8 | Alta |
| **F13 Liquidaciones y SIRE** (2 sem) | Liquidación de compra (04), SIRE RCE completo | F8 | Baja |
| **F14 Endurecimiento** (1–2 sem) | Pruebas de carga/seguridad, contrato beta completo, documentación, capacitación, salida a producción | Todas | Crítica |

**Estado:** F1a completada (2026-12-20): empresa, asistente SUNAT/API, sucursales, almacenes, cajas y series. F1b completada (2026-12-20): planes SaaS, registro con prueba de 14 días, límites, suscripción manual, solo lectura al vencer, plataforma (superadmin), verificación de correo, recuperación de contraseña y tasas de detracción/percepción/retención (tabla única `tasas_tributarias` en lugar de `detraccion_bienes` y `percepcion_regimenes`).

Producto SUNAT (2026-12-20): buscador en el formulario de producto. Respuesta real verificada: `GET /catalogos/producto-sunat?q=` → `{estado, total, pagina, por_pagina: 20, datos: [{codigo, descripcion, clase}]}` (mínimo 2 caracteres, 422 si no); `/{codigo}` → `{estado, valido, datos: {codigo, descripcion, jerarquia}}` o 404. No se usa paginación: el parámetro no está documentado. Caché de 7 días compartida entre empresas.

Selector de ubigeo (2026-12-22): departamento, provincia y distrito desde la carpeta 23 de la API (`GET /catalogos/ubigeo/regiones`, `regiones/{id}/provincias`, `provincias/{id}/distritos`; respuesta real `datos[{id, nombre}]`, el id del distrito es el ubigeo). Caché compartida de 30 días; si el catálogo no responde, el código se escribe a mano. Se usa en Empresa, SUNAT y certificado, Sucursales, Clientes y proveedores y la llegada de la guía; donde se guardan los nombres, se rellenan al elegir. Guía transportista (31) aplazada por decisión del usuario: solo funciona en producción y solo sirve a empresas de transporte. Correo del comprobante (2026-12-22): «Enviar por correo» en el detalle de una factura, boleta o nota emitida y enviada a la API (`POST /ventas/comprobantes/{id}/correo`, `ventas.ver`, límite `correo`). La colección no tiene endpoint de correo: lo envía el servidor de correo de la plataforma (`MAIL_*`), con el PDF A4 y el XML y CDR si la API los tiene; responde a la empresa (`reply-to`). Se sugiere el correo de la ficha del cliente. Con `MAIL_MAILER=log` se rechaza en lugar de simular el envío. Verificación en dos pasos (2026-12-22): opcional por usuario, desde el menú del usuario (`/seguridad`). TOTP de 6 dígitos (pragmarx/google2fa; QR con bacon/bacon-qr-code), secreto y 8 códigos de recuperación cifrados en `users.two_factor_*`. Activar, renovar códigos y desactivar piden la contraseña; se activa solo al confirmar un código. Con ella activa, `POST /auth/login` responde `requiere_dos_pasos` sin abrir sesión, y `POST /auth/dos-pasos` (código o recuperación, 5 minutos, 5 intentos) la abre; cada código sirve una sola vez. Liquidación de compra, primera parte (2026-12-22): `/compras/liquidaciones` (permisos de compras) emite el tipo 04 por `POST /liquidaciones-compra` como el ejemplo de la colección, a un vendedor con DNI o CE (dirección y ubigeo de su ficha) y solo con productos gravados (10). Serie L de tipo `liquidacion_compra` (valor que la API indica al validar `POST /series`; no figura en la colección); el Nuevo RUS no las emite. Comprobado en beta (L001-1 aceptada): la API calcula IGV 18 %, retención de renta (1.5 % en el ejemplo) y `neto_a_pagar`, y esos montos se guardan. El stock entra al registrarla, al costo sin IGV (el IGV retenido es crédito fiscal); si la API la rechaza o SUNAT no la acepta, se descarta y sale. Respuesta perdida: se busca en `GET /liquidaciones-compra?serie&vendedor_num_doc` antes de crearla de nuevo. Kardex y Formato 13.1 la muestran como tipo 04. `tipo_operacion` 0501, `tipo_domicilio` y `lugar.tipo` 01 van como en el ejemplo. Segunda parte (2026-12-22): «Pagar al vendedor» registra un egreso de caja por el neto de la API (`caja_movimientos.liquidacion_compra_id`, permiso `cuentas.pagar`, un solo pago, solo aceptadas); el pago queda local (§17.2 #3), no se envía a `/pagos`. «Revertir» (`POST /{id}/reversion` con causal y motivo, permiso `compras.anular`) solo sin pagos: el stock sale antes de pedirla y la liquidación queda «anulando»; comprobado en beta (L001-1 revertida): la API responde `voided_id`, `identifier` (RR-…) y el detalle pasa por `anulacion_en_proceso` a `anulado`. Si la API la rechaza (p. ej. fuera de plazo) o el detalle vuelve a «aceptado», la mercadería regresa. «Retenciones (617)» muestra los totales de `GET /liquidaciones-compra/reporte-retenciones?periodo` (permiso `reportes.tributarios`) con las liquidaciones aceptadas del mes. Pendiente: incluirlas en el registro de compras cuando se haga el SIRE RCE (F13).

Icono de la empresa (2026-12-22): en Empresa → Identidad, aparte del logo de los PDF (que va a la API), cada empresa sube un icono cuadrado (PNG/JPG/WEBP, mín. 32×32, máx. 1 MB) para el menú lateral y la pestaña del navegador. Se guarda en `empresas.icono_path`, no se envía a la API; `GET/POST/DELETE /empresa/icono` (subir y quitar con `empresa.editar`). La sesión trae `icono_version` para refrescarlo sin recargar. Al eliminar la empresa se borran logo e icono.

Visor de comprobantes (2026-12-22): apenas se emite una factura, boleta, nota de crédito o débito (POS, Nueva venta, notas), guía o liquidación, se abre el visor: solo la hoja del PDF (dibujada con pdf.js, cargado aparte), con el estado SUNAT, el tamaño, imprimir y descargar PDF/XML/CDR como botones flotantes. Tamaños según la colección: comprobantes, retenciones y percepciones en 80 mm, 58 mm, A5 y A4 (80 mm por defecto; la elección queda en el equipo); guías y liquidaciones solo A4. Los botones PDF de los detalles y listados abren el mismo visor. Retenciones y percepciones suman `GET …/{id}/{pdf|xml|cdr}?formato=` (mismos permisos que su PDF). La nota de venta abre el visor cuando está registrada en la API (ver abajo).

Cotizaciones y notas de venta en la API (2026-12-22): se guardan primero en el sistema (número, stock, caja) y después se registran en `POST /cotizaciones` y `POST /notas-venta` (carpetas 21 y 22 de la colección); el id que devuelve la API (`datos.id`) queda en `cotizaciones.api_id` y `comprobantes.nota_venta_api_id`. Si la API falla, el documento sigue válido y el motivo se ve en su detalle con «Reintentar» (`POST cotizaciones/{id}/registrar`, `POST ventas/notas-venta/{id}/registrar`). Las cotizaciones usan los 5 estados de la API (borrador, enviada, aceptada, rechazada, vencida; los antiguos pendiente/descartada se migraron a borrador/rechazada); cambiar el estado o editarla (vuelve a borrador) se refleja con `PUT /cotizaciones/{id}/estado` y `PUT /cotizaciones/{id}`; facturarla la deja aceptada. Los pagos de la nota de venta siguen entrando a la caja y además se llevan a `POST/DELETE /notas-venta/{id}/pagos`: tras cada cobro, anulación o devolución se reemplazan por lo cobrado neto por medio de pago. Convertida en boleta o factura (la conversión sigue en el sistema), la API anota en `observacion` el comprobante resultante. PDF de ambos desde la API en 80 mm, 58 mm, A5 y A4 (`GET cotizaciones/{id}/pdf?formato=`, `GET ventas/notas-venta/{id}/pdf?formato=`); sin registrar se ofrece la impresión del sistema. La colección no documenta descuentos en estos documentos: con descuento se envía el precio efectivamente cobrado. En beta, el 2026-12-22 la API respondió 500 al crear ambos documentos (sin crearlos): quedan «sin registrar» hasta que el proveedor lo corrija.

Gestión de planes y clientes (2026-12-22), en Plataforma (superadmin): (1) **Módulos por plan**: `planes_saas.modulos` (null = todos) elige entre los opcionales de `config/permisos.php` → `modulos_opcionales` (POS, cotizaciones y notas de venta, compras, guías, cuentas por cobrar y pagar, reportes, SIRE); ventas, caja, inventario y configuración van en todos. Lo que el plan no incluye se niega en `Gate::before` a todos (también al Administrador) y sale de los permisos de la sesión, así el menú lo oculta; se calcula una vez por petición (`ModulosPlan`). (2) **Ficha del cliente** `GET admin/cuentas/{id}`: datos, estado, saldo, uso del plan (empresas, usuarios activos, comprobantes del mes contra sus límites), módulos fuera del plan, empresas (con sucursales), usuarios (último ingreso), historial de suscripciones y pagos; sin datos comerciales. (3) **Editar cliente y vigencia**: `PUT admin/cuentas/{id}` (nombre, correo, teléfono de la cuenta) y `PATCH admin/cuentas/{id}/vigencia` (mueve el fin de la suscripción vigente; en prueba también `trial_hasta`; una suspendida sigue suspendida). (4) **Pagos de suscripción** (`pagos_saas`): `POST/DELETE admin/cuentas/{id}/pagos`; saldo = suscripciones facturadas − pagos (columna Saldo en Cuentas y métrica «Por cobrar»). Asignar plan registra el pago (como antes) salvo que se desmarque «Pago recibido», y entonces queda como deuda; las suscripciones pagadas anteriores se registraron como pagos en la migración. Todo queda en la auditoría de la plataforma.

Configuración completa de la empresa en la API (2026-12-22), revisada contra el código de la API (`TenantController@update` y `TenantResource` en API-PRO) y la colección: todo lo que acepta `PUT /empresa` se edita en el sistema. Perfil: hasta 5 teléfonos y 5 correos (`empresas.telefonos`/`emails`; el primero sigue en `telefono`/`email`). Comprobantes: mensaje promocional y **Datos de pago** (`PUT empresa/datos-pago`: hasta 5 cuentas bancarias —banco, tipo, moneda, número, CCI, titular— y 5 billeteras —yape, plin, tunki, otra—), que la API imprime en los comprobantes. Cada guardado envía a `PUT /empresa` el registro completo, con las listas siempre (vacías = quitar). SUNAT y certificado: **Usuario secundario SOL** (`PUT empresa/integracion/sol`; sin clave, la API conserva la anterior; la API antepone el RUC al usuario al conectarse a SUNAT). Conexión: **Webhook** (`PUT empresa/integracion/webhook`; la API recibe el campo `url_webhook`, aunque la colección lo muestra como `webhook_url`). El usuario SOL y el webhook actuales se leen de `GET /empresa` (`GET empresa/integracion/perfil-api`, que solo dice si las claves están cargadas); ni el usuario ni la clave SOL se guardan en el sistema. Ya estaban: perfil, logo, régimen/IGV/NRUS, entorno, certificado, credenciales GRE y credenciales de la API (regenerar y recuperar). `DELETE /empresa` no se ofrece: borra la empresa en la API de forma definitiva.

SIRE RCE, activación (2026-12-22): `/compras/sire` (permisos `sire.ver`, `sire.gestionar`). El estado sale de `GET /sire/periodos` (sin activar responde `codigo_error: sire_no_activado`, comprobado). «Activar» envía `sol_user`, `sol_pass`, `client_id` y `client_secret` a `POST /sire/activar` tal como los ingresa el usuario: no se guardan y el registro de integración los oculta; «Desactivar» llama a `POST /sire/desactivar`. SIRE trabaja contra SUNAT real (sin beta) y la colección no trae respuestas de ejemplo: propuesta, resumen, aceptar propuesta, registrar preliminar, tickets y conciliación se construyen cuando la empresa lo active y se vean las respuestas reales. Aceptar propuesta y registrar preliminar son presentaciones reales ante SUNAT.

Impersonación (2026-12-22): el superadmin entra como propietario de una cuenta activa desde Plataforma → Cuentas → «Entrar» (`POST /admin/cuentas/{id}/impersonar`). La sesión guarda al superadmin; mientras dura, la sesión devuelve `impersonador`, se ve una barra de «Modo soporte» y no hay acceso a `/admin`. Inicio y fin quedan en la auditoría de la empresa del cliente, y todo registro de auditoría hecho en ese tiempo lleva `impersonado_por` (se muestra «Vía soporte»). `POST /auth/impersonacion/terminar` vuelve a la plataforma. No salta la contraseña del cliente: la verificación en dos pasos de su perfil sigue pidiéndola. Pendiente de F1: configurar el SMTP de producción (credenciales del operador), y revisión por un contador de las tasas de detracción (las no acordadas en §11.1 están inactivas).

F2a (2026-12-20): clientes y proveedores, y consulta DNI/RUC con **apisperu.com** (decisión del usuario; reemplaza a la API de facturación para esta función). Token por empresa, cifrado, en `empresa_integraciones.consulta_token`; el proveedor lo exige en la URL, por lo que la URL nunca se registra. F2b (2026-12-20): productos y servicios, categorías (sin árbol), marcas y listas de precio por cantidad. Las unidades son una lista fija del Cat.03 en código (`CatalogosSunat`), sin tabla. F2c (2026-12-20): importación desde Excel de productos y terceros con `openspout` (`POST /importaciones/{productos|terceros}`, reemplaza a `/productos/importar`): todo o nada, con revisión previa, máx. 1000 filas. **F2 completada.**

F3 (2026-12-21): stock por almacén, kardex a costo promedio, entradas, salidas, transferencias, conteo físico y stock inicial (formulario y Excel). Decisiones: `Kardex` es la única clase que cambia stock (bloquea filas, impide negativos; ventas y compras deben usarla); una sola tabla `operaciones_inventario` para ajustes, conteos y transferencias; el kardex es inmutable y no admite fechas pasadas; la transferencia es inmediata (sin estado "en tránsito"); costo `null` = aún no conocido y el primer costo registrado valoriza el saldo; el costo se ingresa sin IGV si da crédito fiscal; sin lotes ni vencimientos. Almacenes por usuario (2026-12-22): tabla `almacen_user`, asignada en Configuración > Usuarios. Sin almacenes marcados, o siendo el propietario, trabaja con todos. Con almacenes, solo vende, compra, emite órdenes de compra y guías, registra operaciones de inventario e importa stock desde ellos (`AlmacenesPermitidos`, en los servicios). El destino de una transferencia y la llegada de una guía son libres. Ver stock y kardex no se limita. Formato 13.1 (2026-12-22): Reportes tributarios > Inventario valorizado (`GET /reportes/kardex-sunat` y `/excel`, con `reportes.tributarios` y `productos.ver_costos`), por almacén y mes, desde el kardex: saldo anterior, documento (Tabla 10; 00 para notas de venta y operaciones internas), tipo de operación (Tabla 12), entradas, salidas y saldo al promedio ponderado. Solo se usan los códigos 01 venta, 02 compra, 05 devolución recibida (nota de crédito), 11 transferencia y 16 saldo inicial; anulaciones, correcciones, conteos y entradas o salidas manuales van como 99 «Otros». Tipo de existencia (Tabla 5) no se registra. **Revisar con un contador** el mapeo a la Tabla 12 y si hace falta el TXT del PLE. Aplazados hasta tener un caso de uso: lotes/vencimientos (§19, pregunta 1), precios por presentación y categorías anidadas.

F4, primera parte (2026-12-21): venta con factura o boleta, contado o crédito con cuotas, descuento por línea y detracción; vista previa calculada por el servidor; lista, detalle y descargas. Decisiones: número local consecutivo con bloqueo de la serie, que al sincronizar sube hasta el de la API y nunca baja; la venta se guarda en una transacción y el envío va en cola (`EmitirComprobante`); antes de crear en la API se busca por serie y número, y solo se adopta si coinciden cliente y total; `ventas:pendientes` retoma cada 10 minutos lo inconcluso; anular aquí solo se permite si la API nunca aceptó el comprobante. Sin tabla outbox aparte: el estado está en `comprobantes`. (Antes requería `queue:work` y `schedule:work`; ver «Cola y tareas programadas».) Resumen diario (2026-12-21): el usuario elige individual o resumen al emitir la boleta; `ventas:resumenes` envía a las 23:30 un resumen por fecha dentro del plazo de 7 días, y también se puede generar a mano. La API toma todas las boletas pendientes de la fecha, así que las diferidas también entran y las individuales pendientes se envían antes por separado. Si no llega la respuesta no se repite el envío durante una hora; Comprobado en beta el 2026-12-21 con RC-20261221-001 (2 boletas): `POST /resumenes` → `datos{id_resumen, identifier, estado_sunat, total_documentos, restantes, documentos[{id, estado_sunat}]}`; `/{id}/estado` agrega `ticket, codigo_sunat, descripcion_sunat, notas_sunat`. La boleta pasa de `pendiente` a `enviado` y a `aceptado`, permite PDF estando pendiente, y no tiene XML ni CDR propios (son los del resumen). El significado de `restantes` se supone: las boletas que no figuren en `documentos` van en otro resumen. Corrección y anulación (2026-12-21): un comprobante con error o rechazado se corrige conservando número, fecha, serie y almacén (`PUT /{facturas|boletas}/{id}`, o se crea de nuevo si nunca llegó); el kardex registra solo la diferencia. Se anula aquí lo no aceptado, tras consultar su estado en la API; las boletas además se eliminan allí (`DELETE`). **Sin comprobar en beta:** `PUT`, `DELETE`, el estado que devuelven, y si SUNAT admite reutilizar el número de una factura rechazada con CDR (consultar al proveedor y al contador). Monitor (2026-12-21): `/facturacion/monitor` con lo no aceptado por estado, cola detenida, resúmenes con problemas, cupo y disponibilidad de SUNAT. Consulta de CPE: la API pide `monto` (no `monto_total`), fecha `dd/mm/aaaa` y `client_id/client_secret` configurados; falta conocer su respuesta correcta para hacer la pantalla. `GET /sunat/estado` responde en `sunat`, no en `datos`. Descuento al total (2026-12-21): en % o en soles con IGV, repartido entre las líneas con el código 00 (`RepartidorDescuento`), en lugar del código 02, que solo sirve para lo gravado y no está comprobado en beta. Pendiente de F4: consulta de CPE, contingencia, percepción, anticipos, monitor y consulta de CPE.

F0 completada (2026-12-19). Pendiente de F0 para producción: Horizon/Redis y CI (se configuran con la infraestructura, §16).

F5 (2026-12-21): turnos de caja (uno abierto por caja y por usuario, garantizado por índices únicos), ingresos y egresos, cobro con varios medios, arqueo y punto de venta en `/pos`. Decisiones: medios de pago fijos (`CajaMovimiento::METODOS`) en lugar de la tabla `metodos_pago`; el POS usa `POST /ventas/comprobantes` con `pagos`, sin un endpoint propio; con turno abierto toda venta al contado debe indicar sus pagos, sin contar el vuelto; corregir o anular mueve en caja solo la diferencia y exige efectivo suficiente; el arqueo cuenta solo efectivo y una diferencia exige motivo; cerrar el turno de otro usuario requiere `caja.cerrar_ajeno`. Cuentas bancarias (2026-12-22): Caja > Cuentas bancarias (`/caja/cuentas-bancarias`, ver con `caja.ver`, gestionar con el nuevo permiso `caja.cuentas_bancarias`). Cada cuenta (banco, número, CCI, moneda) recibe uno o más medios de pago (tarjeta, Yape, Plin, transferencia), cada medio en una sola cuenta activa en soles; el movimiento de caja que no es efectivo toma la cuenta de su medio al crearse (`caja_movimientos.cuenta_bancaria_id`). Sin tabla `movimientos_bancarios`: el estado de cuenta son esos movimientos y el saldo es lo registrado, no el del banco (sin conciliación). Con movimientos no se elimina, se desactiva. Redondeo del efectivo a S/ 0.10: descartado por ahora (decisión del usuario, 2026-12-22); se cobra el monto exacto. Impresión (2026-12-22): al terminar una venta en el POS, «Imprimir» manda el PDF de la API (`ticket-80`, `ticket-58` o `a4`, los formatos de la colección) directo al diálogo de impresión, sin abrir otra pestaña; el papel y «Imprimir al terminar» se guardan en cada equipo (navegador), porque cada caja tiene su impresora. Imprimir sin diálogo exigiría instalar un programa en cada equipo: no se hace. La nota de venta sigue con su página de ticket.

F6, primera parte (2026-12-21): baja de comprobantes aceptados (`bajas`, una por comprobante): facturas por `/anulaciones` y boletas por `/resumenes` con `anular`, hasta 7 días. El stock vuelve al aceptar SUNAT; el dinero lo devuelve después un cajero desde su turno. Una boleta no se da de baja mientras haya otras de su fecha esperando resumen, porque no se sabe si la API las incluiría. Comprobado en beta (B001-3 por `RC-20261221-002` y F001-7 por `RA-20261221-001`): `/anulaciones` responde `id_anulacion, identifier, estado_sunat, codigo_sunat, descripcion_sunat`; la API marca el comprobante como `anulado` antes de que SUNAT responda, así que solo cuenta el estado del trámite. Notas de crédito (2026-12-21): en `comprobantes` con `afectado_id`; motivos 01, 04, 06 y 07; usan el precio realmente cobrado por unidad; el stock vuelve al aceptar SUNAT y el dinero lo devuelve un cajero, sin pasar de lo cobrado por caja. Sin comprobar en beta: emisión de una nota y el filtro por correlativo de `/notas-credito`. Pendiente de F6: notas de débito y baja de notas de crédito.

F7, cuentas por cobrar (2026-12-21): `/cuentas/cobrar` con antigüedad de la deuda, cuotas y cobros. Decisiones: sin tablas `cuentas_por_cobrar` ni `cobros`; el saldo se calcula de las cuotas, los movimientos de caja y las notas aceptadas; lo abonado cubre la cuota más antigua; todo cobro entra en un turno de caja; una nota sobre venta al crédito reduce primero la deuda; el límite de crédito del cliente se exige al vender salvo `ventas.override_credito`. Las cuentas por pagar pasan a F8, porque nacen de las compras. Pendiente: nota de débito por mora y estado de cuenta imprimible.

F8, compras y cuentas por pagar (2026-12-21): `/compras` registra el comprobante del proveedor, ingresa el stock y deja la deuda en `/cuentas/pagar`. Decisiones: el total impreso es obligatorio y admite hasta S/ 1.00 de redondeo; con crédito fiscal (solo factura y fuera del NRUS) el costo va sin IGV, si no, con IGV; no se edita, se anula y se registra otra vez; al anular sale del kardex al costo con que entró y lo pagado vuelve a la caja; un solo vencimiento por compra; el saldo se calcula, sin tablas de cuentas ni pagos; todo pago sale de un turno de caja; la última compra actualiza `productos.precio_compra`. Pendiente: órdenes de compra, validar el comprobante con `consultar-cpe` (requiere client_id y client_secret de SUNAT), notas de crédito de proveedores, moneda extranjera, detracción, percepción y retención en compras.

F9, primera parte: cotizaciones (2026-12-21). Decisiones: usan el mismo cálculo que la venta (`PreparadorVenta::cotizar`); no reservan stock; se facturan completas o editadas desde Nueva venta (`comprobantes.cotizacion_id`), una sola vez salvo que la venta se anule; quien no puede dar descuentos sí puede facturar el precio cotizado, para esa cantidad o más y mientras esté vigente; vencida y facturada se calculan, no se guardan. La impresión es una página A4 que el navegador imprime o guarda como PDF, en lugar de dompdf, para no agregar una dependencia. Segunda parte: notas de venta (2026-12-21). Son filas de `comprobantes` con tipo `NV` y `sunat_estado` `interno`: usan el mismo stock y caja que una venta y nada las lleva a la API. Al convertirlas, la misma fila toma la serie y el número de la boleta o factura, con fecha de ese día, y conserva `nota_venta`; así no se repite el stock ni el cobro. Solo al contado; no cuentan para el cupo del plan; funcionan sin la API conectada. No se convierten en factura con detracción ni si cambió la tasa de IGV. Un contador debe confirmar cuándo se pueden usar. Pendiente de F9: enviar la cotización por correo, juntar varias notas de venta en un comprobante y notas de venta al crédito.

F12, primera parte (2026-12-21): panel (`GET /dashboard`, un solo endpoint en lugar de los seis de §7: ventas de hoy y del mes frente al mismo periodo del mes anterior, 30 días, más vendidos, mejores clientes, por cobrar/pagar, stock bajo y alertas SUNAT; cada bloque según el permiso de su módulo, y sin `reportes.comerciales` solo las ventas propias) y reporte de ventas (`GET /reportes/ventas` y `/excel`, por día, mes, producto, cliente, vendedor, sucursal o comprobante; máx. un año; 1000 filas en pantalla y 50 000 en Excel). Cuentan facturas, boletas y notas de venta vigentes (incluidas las rechazadas sin corregir, porque su stock ya salió) menos las notas de crédito aceptadas, en la fecha de la nota. Costo y utilidad desde el kardex de cada documento, solo con `productos.ver_costos`. Gráfico sin librería. Después: reporte de compras (`GET /reportes/compras` y `/excel`, por día, mes, proveedor, producto o comprobante; compras no anuladas por fecha del comprobante; exige `compras.ver`) e inventario valorizado al cierre de un día (`GET /reportes/inventario` y `/excel`, por producto, almacén o categoría; último saldo del kardex a esa fecha × costo promedio; exige `productos.ver_costos`). Los tres reportes están en pestañas de Reportes > Comerciales. Reportes tributarios (2026-12-21): proxy de la carpeta 16 de la API (`GET /reportes/sunat/{registro-ventas|ventas-consolidado|notas|por-sucursal|por-cliente}` y `/reportes/sunat/registro-ventas/excel`, con `reportes.tributarios` y el límite `integracion`). Respuestas reales verificadas en beta: `datos` con `documentos[]`, `totales_por_tipo`, `gran_total`, `venta_neta` (registro); `kpis` y `desglose_*` (consolidado); `kpis`, `notas_credito`, `notas_debito`, `resumen_por_motivo` (notas); `comparativo[]` (sucursal); `cliente`, `resumen`, `detalle_documentos`, `historial_pagos`, `aging` (cliente). `tipos[]` y `estado_sunat` solo se envían al registro. El PDF del registro responde 500 en beta: no se ofrece. No se usa `/reportes/cobranzas` ni `/documentos-internos` (los cobros y documentos internos viven en este sistema). Los reportes muestran todo lo que tiene la cuenta de la API, aunque no se haya emitido desde este sistema. Reporte de caja (`GET /reportes/caja` y `/excel`, por turno, método o día; turnos abiertos en el rango; cuadre solo del efectivo; exige `caja.ver`) y exportación de XML (`GET /reportes/sunat/exportar-zip?documentos=facturas|boletas|notas-credito|notas-debito`). Verificado en beta: un tipo por llamada, el ZIP trae solo XML (`boletas/2026-12/B001-000001.xml`), 404 si no hay archivos y 422 con otro valor; con `facturas` la API corta la descarga (cURL 18, faltan ~24 KB) siempre: error de la API, se informa al usuario y no se acepta el archivo incompleto. Las cuentas por cobrar y pagar ya tienen su antigüedad en sus pantallas (F7/F8). Estado de cuenta del cliente para imprimir (`GET /cuentas/cobrar/estado/{terceroId}`, hoja A4 que el navegador imprime o guarda en PDF; cuotas con saldo, atraso y tramos de antigüedad). **F12 completada**, salvo alertas persistentes (`/alertas`), que se dejan para cuando haya notificaciones: las del panel cubren lo básico.

F10, primera parte (2026-12-22): percepción en facturas (bloque `percepcion{tipo_operacion:"2001", cod_regimen, porcentaje, base, monto}` de `/facturas`, como el ejemplo del 2 % de la colección; cabecera sigue en 0101). Solo si la empresa es agente y hay productos `sujeto_percepcion`; base = total con IGV de esos productos; régimen 03 (0.5 %) si el cliente es agente, si no 01 (2 %), con las tasas de `tasas_tributarias`. El cliente paga total + percepción (caja y saldo la incluyen). Restricciones por ahora: solo al contado (falta confirmar cómo van las cuotas), no junto con detracción, no al convertir una nota de venta, y los productos sujetos no se venden con boleta ni nota de venta (la API no documenta percepción en boletas). El régimen 02 (combustible) no se propone: el producto no indica si es combustible. **Probada en beta (2026-12-21):** F001-11 aceptada (código 0); el XML lleva `InvoiceTypeCode listID="2001"`, cargo 51 de 0.02 × 22.50 = 0.45 y `PaymentTerms Percepcion` 22.95, aunque la cabecera se envió en 0101 como en la colección. Antes, F001-8 quedó en error porque ese número ya existía en la API, emitido fuera del sistema (S/ 75, otro cliente); el control de duplicados lo detectó, se sincronizaron las series (la API iba en 10), se anuló localmente y se reemitió.

F10, segunda parte (2026-12-22): retención a proveedores (comprobante 20, `POST /retenciones` como el ejemplo «régimen general 3%»). Se aplica al pagar (Cuentas por pagar o compra al contado) si la empresa es agente de retención, la compra es factura de un proveedor con RUC que no es agente de retención ni buen contribuyente (nueva marca en terceros) y su total supera el umbral de `tasas_tributarias` (S/ 700). El usuario indica el importe que cancela: se entrega el 97 % y se retiene el 3 %; un comprobante por pago. Puede indicar que la operación está sujeta a detracción o percepción para no retener (queda en el registro de actividad). Necesita una serie R sincronizada; la API asigna el número (no se envía correlativo porque no está documentado). Si se pierde la respuesta, antes de reenviar se busca en `GET /retenciones?proveedor_num_doc` y se adopta si hay un único candidato de la misma serie. Una compra con retención en la API se anula solo después de revertir la retención (RR). Pendiente: probar en beta para confirmar la forma de la respuesta (se asumió la de facturas: `datos.id`, `datos.correlativo`, `datos.sunat.estado`), listado general de retenciones.

F10, tercera parte (2026-12-22): factura de exportación (`tipo_operacion: "0200"`, como el ejemplo de la colección). Es la factura cuyas líneas son todas `tip_afe_igv` 40; no se mezcla con productos internos, no se emite con boleta ni nota de venta y exige un cliente del exterior (no RUC ni DNI). Sin IGV, detracción ni percepción. Nueva columna `comprobantes.exportacion`. Por ahora solo en soles: la venta en dólares (tipo de cambio en caja, cuentas y reportes) queda pendiente, igual que cotizar exportaciones. **Aceptada en beta** (F001-12, S/ 50, cliente tipo 0).

Gestión de empresas, sucursales y series (2026-12-22). Mi cuenta: cada empresa muestra su conexión con la API y su estado; se puede configurar (cambia a esa empresa), desactivar/activar (`PATCH /cuenta/empresas/{id}/estado`; debe quedar otra activa y reactivar respeta el cupo del plan) y eliminar (`DELETE /cuenta/empresas/{id}` escribiendo el RUC) solo si no tiene movimientos (comprobantes, compras, cotizaciones, retenciones, resúmenes, bajas, inventario ni turnos de caja); si los tiene, se desactiva. Eliminar no toca la empresa en la API: `DELETE /empresa` borra la cuenta de la API de forma irreversible y no se ofrece. Sincronizar con la API ahora también importa lo que solo existe allí (sucursales por `cod_local`, respetando el límite del plan, y series con su correlativo). Series: filtros por tipo y sucursal; se elimina una serie sin comprobantes aquí y en la API (`DELETE /series/{id}`, solo si la API la tiene en 0); una serie usada solo se desactiva (`PUT /series/{id}` acepta solo `is_active`, así que el código y el correlativo no se editan). Facturación electrónica > Plan de la API: `GET /suscripcion` y `/suscripcion/pagos`, solo lectura; cambiar de plan, pagar o cancelar (`POST/PUT /suscripcion…`) se hace con el proveedor de la API. Facturación SUNAT > Retenciones (`GET /cuentas/pagar/retenciones`, permiso `facturacion.retenciones`): listado con estado, fechas y búsqueda por proveedor o factura; PDF y reintento. Retención **aceptada en beta** (R001-1: pago S/ 826, retenido S/ 24.78). La respuesta real de `POST/GET /retenciones` trae `sunat_status` y `sunat_code` (sin descripción). La sincronización vuelve a vincular por `cod_local` una sucursal cuyo id ya no existe en la API.

F10, cuarta parte (2026-12-22): comprobante de percepción (tipo 40, `POST /percepciones`, carpeta 19). Al contado la percepción sigue en la factura (2001). Al crédito ya no se bloquea: la factura sale sin percepción (0101) y al cobrarla el cliente paga además el % de lo cobrado; entra a caja como movimiento `percepcion` (no abona la factura) y se emite un comprobante 40 por ese cobro (payload como el ejemplo «Crear percepción venta interna (2%)»: la API calcula lo percibido sobre `cobros[].importe`). Por eso, al crédito, la factura solo lleva productos sujetos a percepción. Exige una serie P sincronizada. Una factura con comprobantes de percepción ya no se da de baja. Facturación SUNAT > Percepciones (`GET /cuentas/cobrar/percepciones`, permiso `facturacion.percepciones`), PDF y reintento; también en el detalle de la cuenta por cobrar. Retención y percepción comparten modelo base, emisor y job. Probado en beta (F001-13 al crédito por S/ 67.50, cobro de S/ 30, P001-1 aceptado): **la API calcula lo percibido sobre `imp_total` del documento (1.35), no sobre lo cobrado (0.60)**; responde `imp_percibido` e `imp_cobrado`. Por eso los cobros parciales no se pueden representar con la API: si la API informa un monto distinto al de caja, el comprobante lo muestra como error para revisar. Decisión del negocio (2026-12-22): la factura al crédito con percepción tiene una sola cuota y se cobra completa en un solo pago; así lo percibido es lo que calcula la API.

F4, Consultar CPE (2026-12-22): Facturación SUNAT > Consultar CPE (`GET /facturacion/consultas/cpe` y `POST /facturacion/consultas/cdr`, permiso `facturacion.consultas`), también desde el detalle de una compra («Verificar en SUNAT»). La API real valida otros nombres que los ejemplos de la carpeta 14: `monto` (no `monto_total`), fecha `dd/mm/aaaa` y, en el CDR, `tipo_documento` (no `tipo_doc`). Ambas exigen client_id/client_secret de SUNAT en la cuenta de la API (sin ellos responde 422 «El tenant no tiene configurado client_id/client_secret…»). En beta el CDR responde `{success: false, error_code: "NETWORK_ERROR", error_message: "Not Found"}`. Como no se ha visto una respuesta correcta, el resultado se muestra campo por campo, sin suponer su formato. **Falta verificar con credenciales SUNAT.**

F6, notas de débito (2026-12-22): desde el detalle de una factura o boleta aceptada con cliente registrado (`GET|POST /ventas/comprobantes/{id}/nota-debito`, permiso `ventas.crear`). Motivos Cat. 10 (01 intereses, 02 aumento de valor, 03 penalidades); un solo cargo con importe con impuestos, afectación de IGV tomada de los productos del comprobante (10/20/30) y serie F…/B… de tipo 08. Se envía a `/notas-debito` como la nota de crédito, sin forma de pago ni cuotas. Decisión: la nota de débito es una deuda aparte del cliente, con una cuota local y su vencimiento, que se cobra en Cuentas por cobrar; no cambia el saldo de la factura ni lo que se puede acreditar, no mueve stock y bloquea la baja de la factura. Su propia baja aún no está disponible. Beta: FD01-1 (S/ 1.18, intereses sobre F001-13) aceptada por SUNAT.

F6, baja de notas (2026-12-22): las notas de facturas (series F) se dan de baja por `/anulaciones` igual que la factura, en 7 días. Una nota de débito anulada sale de Cuentas por cobrar y, si se cobró, el dinero se devuelve desde caja. Una nota de crédito solo se anula si no devolvió mercadería ni dinero: revertir el stock después de que SUNAT acepta la baja podría dejarlo negativo. Las notas de boletas (BC/BD) irían por resumen diario, pero la API no documenta cómo incluirlas (pide el `id` de la boleta): no se permite. Beta: baja de FD01-1 aceptada (RA-20261221-002).

F10, reversión RR (2026-12-22): Facturación SUNAT > Retenciones y Percepciones tienen «Revertir» para un comprobante aceptado (`POST /cuentas/pagar/retenciones/{id}/revertir` y `POST /cuentas/cobrar/percepciones/{id}/revertir`, permisos `facturacion.retenciones` y `facturacion.percepciones`). Se envía a `POST /reversiones` (carpeta 20); como la API la guarda junto con las comunicaciones de baja, el estado se consulta en `/anulaciones/{id}/estado` y, si se pierde la respuesta, se busca en `GET /anulaciones` por tipo, serie y número. La colección no trae respuestas de ejemplo: el id se lee de `id_reversion`, `id_anulacion` o `id`. Nada cambia hasta que SUNAT acepta; entonces el comprobante queda «anulado»: la retención deja de contar como pagada (se vuelve a deber al proveedor) y lo percibido queda por devolver al cliente desde caja (`POST /cuentas/cobrar/percepciones/{id}/devolver`), una sola vez. No hay plazo local: si se pasó, SUNAT lo rechaza y se muestra su mensaje. Tabla `reversiones` con `retencion_id` o `percepcion_id`. Probada en beta (2026-12-21) con P001-1: la RR-20261221-001 volvió «rechazado» con código 0100 sin descripción (falla del sistema de SUNAT), pero la API marcó la percepción como «anulado» y rechaza un nuevo intento. Estado real sin confirmar (requiere Consultar CPE con credenciales SUNAT); localmente sigue aceptada. Los códigos 0100–0199 se muestran como «vuelva a pedirla».

F10, anticipos (2026-12-22): «Comprobante de anticipo» en Nueva venta (`es_anticipo`): factura o boleta al contado, a un cliente registrado, solo con servicios gravados (no mueve stock); para la API es un comprobante normal. La venta final descuenta anticipos aceptados del mismo cliente y tipo (`anticipos[{comprobante_id, monto}]`, `GET /ventas/anticipos?tercero_id&tipo`) y se envía con `anticipos[{tipo_doc 02|03, serie, correlativo, monto}]`. Cálculo local según la regla SUNAT 3287 (la colección dice que la API «resta la base del anticipo y agrega el descuento global 04»): el monto con IGV se resta del total y su base (monto / (1 + IGV)) de lo gravado. Si la API calcula distinto, la diferencia de totales queda a la vista como en cualquier comprobante. Saldo del anticipo = total − notas de crédito − lo aplicado en ventas vigentes; se vuelve a comprobar con bloqueo al guardar. Un anticipo ya descontado no admite nota de crédito ni baja; si la venta final se anula, el saldo vuelve. Por ahora no se combinan con detracción, percepción, exportación, ISC ni ventas no gravadas, y el anticipo debe ser menor que la venta. Probado en beta (2026-12-21): anticipo F001-14 (S/ 11.80) y final F001-15 (S/ 11.80 − 5.90) aceptados con código 0; el XML lleva PrepaidPayment 5.90, descuento global 04 de 5.00 y base 5.00 / IGV 0.90, igual que el cálculo local (el `totales` de la API muestra la línea, 10.00 / 1.80).

F8, órdenes de compra (2026-12-22): `/compras/ordenes` (permiso `compras.ordenes`, solo Administrador por defecto). Documento interno OC-000001 correlativo por empresa: no va a SUNAT, no mueve stock ni genera deuda. Se modifica o anula mientras está pendiente. «Registrar la compra» abre `/compras/nueva?orden=ID` con proveedor, almacén y productos precargados; la compra (`orden_compra_id`) la marca recibida si es del mismo proveedor, y al anular la compra vuelve a pendiente. Una orden la atiende una sola compra (sin recepciones parciales). Se imprime en A4 (`/compras/ordenes/{id}/imprimir`, o PDF desde el navegador) para enviarla al proveedor; el envío por correo queda pendiente con el de cotizaciones (F9). Además: una compra cuya retención ya fue revertida (anulada) ahora sí se puede anular.

F7, nota de débito por mora (2026-12-22): en Cuentas por cobrar, una factura o boleta con cuotas vencidas muestra «Nota de débito por mora» (permiso `ventas.crear`). Abre la nota de débito con motivo 01 y el concepto «Interés por N días de atraso sobre S/ X vencidos»; el importe lo escribe el usuario (no se fija una tasa de interés). No es automática: emitir una ND va a SUNAT y debe decidirlo una persona.

F10, retención con varias facturas (2026-12-22): «Pagar con otras facturas» en el detalle de una compra (`POST /cuentas/pagar/pagos` con `compras[{id, importe}]`, permiso `cuentas.pagar`, idempotente) paga a la vez facturas del mismo proveedor: un movimiento de caja por factura y un solo comprobante de retención con un documento por cada factura sujeta, como el ejemplo «Crear retención múltiples documentos». Nueva tabla `retencion_documentos` (lo cancelado y lo retenido de cada factura); `retenciones.compra_id` queda como la primera factura e `importe`/`monto` son los totales; las retenciones anteriores se copiaron como un documento. El saldo de cada compra resta lo retenido por documento. Cada factura se evalúa por separado (umbral de S/ 700 por comprobante); la regla de varios comprobantes cancelados el mismo día que juntos superan el umbral queda por confirmar con el contador. Probado en beta (2026-12-21): R001-2 con F001-9101 (S/ 826) y F001-9102 (S/ 944) de Alimentos Demo Seis, aceptado con código 0; la API registró retenido 53.10 y pagado 1716.90, por documento 24.78 / 801.22 y 28.32 / 915.68, igual que el cálculo local. Una compra cuya retención pendiente de envío cubre otras facturas no se anula hasta emitirla y revertirla.

F10, ventas en dólares (2026-12-21): facturas y boletas con `moneda` USD (`tipo_moneda` de la colección; la API no envía ni ofrece tipo de cambio). Cada empresa registra el tipo de cambio venta del día en Configuración > Tipo de cambio (`GET/POST /empresa/tipos-cambio`, tabla `tipos_cambio`, uno por fecha); sin el de hoy no se vende en dólares. El comprobante guarda `tipo_cambio`; los precios se escriben en dólares y el precio mínimo del catálogo (en soles) se compara convertido. La deuda queda en dólares; cada cobro entra a caja en soles al tipo de cambio de la venta y `caja_movimientos.importe_documento` guarda lo abonado en dólares (al contado el último movimiento absorbe el céntimo de redondeo). Saldos, cuotas, notas de crédito/débito y devoluciones van en la moneda del comprobante; el resumen de cuentas por cobrar, el límite de crédito, el reporte de ventas y el dashboard suman en soles. Al corregir una venta rechazada se conservan su moneda y tipo de cambio. Por ahora solo en soles: notas de venta, detracción, percepción (y productos sujetos si la empresa es agente), anticipos, bolsas (ICBPER), ventas desde cotización y boletas en resumen diario (no se comprobó que el resumen acepte otra moneda). Probado en beta (2026-12-21): F001-16 a Comercial Demo Uno, 1 × Consultoría en sistemas a US$ 48.00 al contado con tipo de cambio 3.75, aceptada con código 0; en caja entraron S/ 180.00 en efectivo (`importe_documento` 48.00).

Cola y tareas programadas (2026-12-22, decisión del usuario): `QUEUE_CONNECTION=sync`. La emisión corre en la misma petición, después de guardar la venta, y solo se levanta `php artisan serve`, sin `queue:work` ni `schedule:work`. Por eso el sistema ya no reintenta solo ni envía el resumen de las 23:30: según el usuario, el resumen diario lo envía la propia API; los reenvíos se hacen desde el Monitor, y un resumen también se puede generar a mano. Esto reemplaza lo dicho sobre la cola en F4 y en §8.12. Como nadie consulta después del envío, `GET /ventas/comprobantes/{id}` consulta el estado en la API cuando el comprobante espera respuesta (como mucho cada 5 segundos por comprobante), y el resultado del POS lo sigue hasta que SUNAT responde. Probado en beta el 2026-12-22: B001-1 (1 POLO, S/ 60, efectivo, envío individual) se emitió desde el nuevo POS y quedó aceptada con código 0.

Interfaz (2026-12-22): Configuración agrupada en secciones con navegación propia (Perfil, Comprobantes, Tributos, Tipo de cambio, Conexión, SUNAT y certificado, Régimen, Plan de la API, Consulta DNI y RUC, Sucursales, Usuarios, Roles, Auditoría), con las mismas rutas de API y permisos. Punto de venta rediseñado: catálogo en tarjetas o lista, categorías, filtro con stock, carga por páginas de 48, carrito con precio y descuento por línea según permisos, moneda y envío, atajos F2/F4/F6/F8; usa los mismos endpoints de venta y nota de venta. Fotos de producto: columna `productos.imagen_path`; `POST/DELETE /productos/{id}/imagen` (`productos.editar`) guarda un WebP de hasta 640 px en `empresas/{uuid}/productos/`; se sirve en `/api/media/productos/{empresa}/{archivo}` con URL firmada relativa (sin sesión, caché inmutable; el nombre cambia con cada foto). El buscador de ventas acepta `categoria_id` y `disponibles`, y `GET /ventas/categorias` lista las categorías con productos activos. Pendiente: probar en beta una venta completa desde el nuevo POS.

F11, guía de remisión remitente (2026-12-22): `/ventas/guias` (permisos `guias.ver`, `guias.crear`, `guias.anular`), tipo 09 por `POST /guias-remision` como los ejemplos de la colección. Motivos 01 (venta, desde el detalle de una factura o boleta con cliente, o sin venta) y 04 (entre establecimientos propios: destinatario la misma empresa, con `partida_ruc/llegada_ruc` y los `cod_local` de las sucursales). Transporte público (transportista con RUC distinto al propio) o privado (placa y hasta 3 conductores, o vehículo menor M1/L con su indicador). Decisiones: la guía no mueve stock (lo mueven la venta o la transferencia); de una venta solo se despacha lo vendido, en una o varias guías; partida y llegada propias salen de la dirección y el ubigeo de la sucursal; exige las credenciales GRE (`gre_configurado`). La API asigna el número; si se pierde la respuesta se busca en `GET /guias-remision?por_pagina=50` antes de reenviar. El estado se consulta con `GET /guias-remision/{id}/estado` al abrir la guía (cada 5 s como mucho). Una guía que no llegó a la API o que SUNAT rechazó se descarta aquí (la colección no tiene baja de guías). **Sin comprobar en beta:** la forma de las respuestas de creación, listado y estado (se asumió la de facturas: `datos.id`, `datos.correlativo`, `datos.sunat.estado`). Pendiente: probar en beta (requiere serie T sincronizada y credenciales GRE), guía transportista (31). Corregir (2026-12-22): una guía que la API no recibió o que SUNAT rechazó se corrige desde su detalle con el mismo formulario; conserva serie, número, motivo, venta o transferencia y fecha de emisión. Si ya está en la API va por `PUT /guias-remision/{id}`, si no se envía de nuevo. Guías en la factura (2026-12-22): Nueva venta, en una factura nueva, ofrece las guías del cliente por venta, sin venta y ya enviadas a SUNAT; las elegidas van en `guias[{tipo_doc:"09", nro_doc}]` como el ejemplo «Factura + Guía de Remisión» y quedan con `comprobante_id` y `en_factura`. Si la factura se anula, quedan libres. Solo facturas: el ejemplo no muestra guías en boletas. Guía desde una transferencia (2026-12-22): el detalle de una transferencia entre sucursales distintas tiene «Guía de remisión»; la guía guarda `operacion_id`, usa sus almacenes y solo lleva lo transferido, en una o varias guías.

Camino crítico: F0 → F1 → F2 → F3 → F4 → F5 (MVP vendible: SaaS + POS + factura/boleta + caja + inventario). MVP estimado: 12–15 semanas con 2 devs. El cobro automático de suscripciones SaaS (pasarela de pago) queda para después del MVP; al inicio, el superadmin activa planes manualmente.

---

## 16. Despliegue en producción

- **Entornos**: local (Laragon), staging (API SUNAT `beta`), producción (API `production` por empresa al aprobar checklist).
- **Infra mínima**: VPS Ubuntu LTS (4 vCPU/8 GB), Nginx + PHP-FPM 8.3 (OPcache), MySQL 8 (gestionado o en VPS separado), Redis, Supervisor (Horizon), cron `schedule:run`, Certbot SSL.
- **Frontend**: build Vite servido por Nginx como estático (mismo dominio para cookies Sanctum), fallback SPA.
- **CI/CD (GitHub Actions)**: lint (Pint, ESLint), tests (Pest, Vitest), build, despliegue atómico (releases + symlink, p. ej. Deployer), `migrate --force`, `config:cache route:cache view:cache`, `horizon:terminate`.
- **Datos**: migraciones versionadas y reversibles; seeders de catálogos SUNAT, roles y permisos base.
- **Backups**: MySQL diario + binlogs (PITR), storage diario, retención 30 días, prueba de restauración mensual. XML/CDR: conservar ≥ 5 años (obligación tributaria) además de lo que guarde la API.
- **Monitoreo**: health interno (`/up`) + `GET {base_api}/health` + `/sunat/estado`; métricas Horizon (colas atascadas), logs centralizados, alertas (uptime, errores 5xx, outbox con errores, disco).
- **Seguridad operativa**: `.env` fuera del repo, `APP_DEBUG=false`, firewall (solo 80/443/22 con llave), actualizaciones automáticas de seguridad.
- **Go-live por empresa**: checklist beta aprobado → cambio a `production` → series de producción → primera emisión monitoreada.

---

## 17. Decisiones del negocio

### 17.1 Confirmadas (2026-12-19)
| # | Decisión | Impacto en el plan |
|---|---|---|
| D1 | El sistema es **SaaS** | Módulo M00, tablas §5.1, alta §8.0, aislamiento cuenta→empresa §9, fase F1 |
| D2 | Boletas: **envío individual y resumen diario**; el usuario elige antes de emitir | `comprobantes.envio_modo`, §8.3, selector en POS/formulario, T85–T86 |
| D3 | **Stock negativo prohibido** | §11 Comerciales, `CHECK` en `stocks`, T78 |
| D4 | Percepción y detracción según **regla general SUNAT** | Tablas globales §5.3, reglas §11.1, I6/I7 resueltos, T90–T92 |
| D5 | **Cada cliente ingresa su configuración SUNAT/API** | `empresa_integraciones`, asistente §8.1, endpoints §7, anti-SSRF, T87–T89 |

### 17.2 Pendientes (no bloquean F0)
1. ¿Lotes/vencimientos y series de producto en el MVP?
2. Método de costeo: promedio ponderado (propuesto) vs FIFO.
3. ¿Se sincronizan pagos a la API (`/facturas/{id}/pagos`) o solo locales (propuesto)?
4. Tasa IGV reducida para restaurantes/hoteles vigente (Ley 31556 y modificatorias) a configurar con `igv_rate_override`.
5. Proveedor de correo para envío de comprobantes; ¿envío por WhatsApp?
6. Impresión POS: navegador (PDF ticket API) o agente local de impresión directa (ESC/POS).
7. Pasarela de pago para el cobro de suscripciones SaaS (post-MVP).
8. Obtener del proveedor de la API la documentación faltante de §2.2 antes de F4.
