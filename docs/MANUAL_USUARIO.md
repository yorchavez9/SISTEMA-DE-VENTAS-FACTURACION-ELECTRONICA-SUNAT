# Manual de usuario

**Sistema de Ventas y Facturación Electrónica**

| | |
|---|---|
| Versión del manual | 1.0 · 24/12/2026 |
| Dirigido a | Dueños de negocio, administradores, vendedores, cajeros, almaceneros y contadores |
| Documentación técnica | [`SISTEMA.md`](SISTEMA.md) |

> Este manual explica **cómo usar** el sistema, pantalla por pantalla. Según su rol puede que no vea todas las opciones: si le falta una, pídala al administrador de su empresa.

---

## Índice

1. [Primeros pasos](#1-primeros-pasos)
2. [Conozca la pantalla](#2-conozca-la-pantalla)
3. [Configuración inicial (administrador)](#3-configuración-inicial-administrador)
4. [Productos e inventario](#4-productos-e-inventario)
5. [Clientes y proveedores](#5-clientes-y-proveedores)
6. [Caja](#6-caja)
7. [Vender en el punto de venta (POS)](#7-vender-en-el-punto-de-venta-pos)
8. [Ventas desde el formulario](#8-ventas-desde-el-formulario)
9. [Cotizaciones y notas de venta](#9-cotizaciones-y-notas-de-venta)
10. [Comprobantes: consultar, enviar, corregir y anular](#10-comprobantes-consultar-enviar-corregir-y-anular)
11. [Facturación SUNAT](#11-facturación-sunat)
12. [Compras](#12-compras)
13. [Cuentas por cobrar y por pagar](#13-cuentas-por-cobrar-y-por-pagar)
14. [Reportes y dashboard](#14-reportes-y-dashboard)
15. [Usuarios, roles y seguridad](#15-usuarios-roles-y-seguridad)
16. [Preguntas frecuentes](#16-preguntas-frecuentes)
17. [Historial del manual](#17-historial-del-manual)

---

## 1. Primeros pasos

### 1.1 Crear su cuenta

1. Entre a la página de registro (**Crear cuenta**).
2. Ingrese sus datos y los de su empresa (RUC, razón social, dirección).
3. Revise su correo y pulse el enlace de verificación.
4. Su cuenta comienza con un **periodo de prueba**; la fecha en que termina se muestra en la parte superior.

Al crear la empresa, el sistema prepara automáticamente una sucursal principal, un almacén, una caja y los roles base (Administrador, Vendedor, Cajero, Almacenero y Contador).

### 1.2 Iniciar sesión

- Ingrese su correo y contraseña.
- Si activó la **verificación en dos pasos**, escriba también el código de 6 dígitos de su aplicación de autenticación.

### 1.3 Olvidé mi contraseña

1. En el inicio de sesión, junto a la contraseña, pulse **¿La olvidó?**
2. Escriba su correo; le llegará un enlace.
3. Abra el enlace y defina una nueva contraseña.

---

## 2. Conozca la pantalla

| Zona | Qué contiene |
|---|---|
| **Menú lateral** | General (Dashboard, Punto de venta) · Operaciones (Ventas, Compras, Inventario, Clientes y proveedores) · Finanzas (Caja, Cuentas, Reportes) · SUNAT (Facturación) · Sistema (Configuración) |
| **Barra superior** | Selector de empresa (si administra varias), entorno SUNAT (Beta o Producción), notificaciones, tema claro u oscuro, pantalla completa y su usuario |
| **Listados** | Buscador, orden por columna y paginación. En pantallas pequeñas, las columnas que no caben se ven al pulsar **+** en la fila |

**Consejos**

- Pulse la **X** del buscador (**Limpiar búsqueda**) para volver a ver todos los registros.
- En el celular, el menú se abre con el botón de la esquina superior izquierda.

---

## 3. Configuración inicial (administrador)

Todo está en **Sistema ▸ Configuración**. Siga este orden la primera vez.

### 3.1 Empresa

| Sección | Qué configurar |
|---|---|
| **Perfil** | Nombre comercial, logo, teléfonos, correo y dirección fiscal (aparecen en los comprobantes) |
| **Comprobantes** | Cómo se envían a SUNAT (por ejemplo, boletas de una en una o en resumen diario) y qué dicen al imprimirse |
| **Tributos** | Si su empresa es agente de retención o percepción, y la cuenta de detracciones del Banco de la Nación |
| **Tipo de cambio** | Tipo de cambio del día, necesario para vender o comprar en dólares |

### 3.2 Facturación electrónica

Sin este paso podrá usar el sistema, pero **no emitir comprobantes electrónicos**.

1. **Conexión:** dos opciones.
   - *Ya tengo credenciales:* ingrese la URL, la *API key* y el *API secret* que le dio su proveedor de la API y pulse **Probar conexión**. El sistema verifica que el RUC corresponda a su empresa.
   - *Registrarme en la API:* complete usuario y clave SOL, certificado digital (.pfx o .p12) y su contraseña; el sistema obtiene sus credenciales. **La clave SOL y el certificado no se guardan en este sistema.**
2. **SUNAT y certificado:** entorno de emisión (**Pruebas (beta)** o **Producción**), renovación del certificado digital y credenciales para guías de remisión (*client_id* y *client_secret*).
3. **Régimen tributario:** define el IGV y los comprobantes que puede emitir: Régimen General, Régimen MYPE Tributario, Régimen Especial (RER) o Nuevo RUS.
4. **Plan de la API:** cuántos comprobantes ha usado en el mes y cuántos le quedan.
5. **Consulta DNI y RUC:** token para completar automáticamente los datos de clientes y proveedores.

> **Recomendación:** emita primero en **Beta** una factura y una boleta de prueba. Cuando salgan aceptadas, cambie a **Producción**.

### 3.3 Organización

En **Organización ▸ Sucursales y series** se crean sucursales (cada una es un establecimiento ante SUNAT), sus almacenes, sus cajas y las series de comprobantes (por ejemplo F001 para facturas y B001 para boletas).

### 3.4 Usuarios

Vea la [sección 15](#15-usuarios-roles-y-seguridad).

---

## 4. Productos e inventario

### 4.1 Productos (Inventario ▸ Productos)

- **Nuevo:** nombre, código, código de barras, unidad, precio (con IGV), tipo de afectación al IGV, categoría, marca, foto y stock mínimo.
- **Servicios:** marque el producto como servicio; no controla stock.
- **Importar:** carga productos desde un archivo Excel con la plantilla que ofrece el mismo diálogo.

### 4.2 Stock y kardex (Inventario ▸ Stock y kardex)

- Stock actual por almacén, con aviso de stock bajo.
- **Kardex:** el historial de entradas y salidas de cada producto, con su costo promedio.
- **Importar:** carga el stock inicial desde Excel.

### 4.3 Ajustes y transferencias (Inventario ▸ Ajustes y transferencias)

Pulse **Nueva operación** y elija:

| Operación | Para qué sirve |
|---|---|
| **Ajuste** | Corregir el stock por merma, rotura, regalo, etc. Indique el motivo |
| **Transferencia** | Pasar mercadería de un almacén a otro |
| **Inventario físico** | Registrar el conteo real; el sistema calcula las diferencias |

> El sistema **no permite stock negativo**. Si una venta o salida pide más de lo disponible, le indicará qué producto falta.

---

## 5. Clientes y proveedores

En **Operaciones ▸ Clientes y proveedores**:

- **Nuevo:** escriba el DNI o RUC y el sistema completa el nombre y la dirección (si la consulta DNI/RUC está configurada).
- Una misma ficha puede ser cliente y proveedor a la vez.
- Registre el **correo** del cliente para poder enviarle sus comprobantes.
- **Importar:** carga clientes y proveedores desde Excel.

---

## 6. Caja

### 6.1 Abrir turno (Finanzas ▸ Caja ▸ Turnos)

1. Pulse **Abrir turno**.
2. Elija la caja e ingrese el **efectivo inicial** (el sencillo con el que empieza).

Necesita un turno abierto para cobrar en efectivo.

### 6.2 Durante el día

- Cada venta al contado se registra sola en la caja.
- **Ingreso** o **Egreso:** registra movimientos que no son ventas (por ejemplo, pago de un servicio o un aporte de sencillo). Indique monto, medio y motivo.
- Los cobros con tarjeta, transferencia o billetera digital van a la **cuenta bancaria** correspondiente (Finanzas ▸ Caja ▸ Cuentas bancarias).

### 6.3 Cerrar turno

1. Pulse **Cerrar turno**.
2. Cuente el efectivo y escríbalo en **Efectivo contado**.
3. El sistema lo compara con el **efectivo que debe haber** y registra la diferencia, si la hay.

---

## 7. Vender en el punto de venta (POS)

Abra **General ▸ Punto de venta**.

### 7.1 Pasos

1. **Busque o escanee** el producto (o tóquelo en la grilla) para agregarlo al carrito.
2. Ajuste la **cantidad** o el **precio** en el carrito si hace falta.
3. Elija el **comprobante**: boleta, factura o nota de venta.
   - La **factura** exige un cliente con RUC.
   - La **boleta** de S/ 700 o más exige identificar al cliente (DNI, CE o RUC).
4. Elija o cree el **cliente**.
5. Pulse **Cobrar**, indique el medio de pago (puede combinar varios) y, en efectivo, el monto recibido: el sistema calcula el **vuelto**.
6. Confirme. Puede imprimir el comprobante (A4 o ticket de 80 mm o 58 mm) o empezar la siguiente venta con **Nueva venta** (tecla **Enter**).

### 7.2 Atajos de teclado

| Tecla | Acción |
|---|---|
| **F2** | Buscar o escanear |
| **F4** | Cobrar |
| **F6** | Elegir cliente |
| **F8** | Vaciar carrito |
| **Esc** | Limpiar búsqueda |

> Cambiar el **almacén** o la **lista de precios** vacía el carrito, porque cambian el stock y los precios disponibles.

---

## 8. Ventas desde el formulario

**Operaciones ▸ Ventas ▸ Comprobantes ▸ Nueva venta** sirve para ventas con más detalle que el POS:

| Opción | Uso |
|---|---|
| **Forma de pago: crédito** | Reparta el total en cuotas con sus fechas de vencimiento; se crea la cuenta por cobrar |
| **Moneda** | Soles o dólares (con el tipo de cambio del día) |
| **Envío a SUNAT** | Para boletas: inmediato o en el resumen diario |
| **Descuento al total** | Descuento global de la venta |
| **Descontar anticipos del cliente** | Aplica pagos adelantados ya facturados |
| **Guías de remisión ya emitidas** | Las guías elegidas se declaran en la factura |
| **Observación interna** | Nota que no se imprime |

Los precios **incluyen IGV**. Si deja el precio vacío, se usa el sugerido del producto.

---

## 9. Cotizaciones y notas de venta

### 9.1 Cotizaciones (Ventas ▸ Cotizaciones)

1. **Nueva cotización:** cliente, productos, precios y fecha **Válida hasta**.
2. **Imprimir** o compartir el PDF con el cliente.
3. Cuando el cliente acepte, pulse **Convertir en boleta o factura**: se crea la venta con los mismos datos.

Una cotización no descuenta stock ni se envía a SUNAT.

### 9.2 Notas de venta (Ventas ▸ Notas de venta)

- Es un comprobante **interno**: descuenta stock y registra el cobro, pero **no se envía a SUNAT**.
- Más adelante puede **convertirse en boleta o factura** sin descontar el stock otra vez.
- **Anular venta** revierte el stock y el cobro. Si ya hubo cobro, use **Registrar devolución** para sacar el dinero de la caja.

> Si ve el aviso **"Sin copia en la API de facturación"**, el documento igual es válido y puede imprimirlo y usarlo con normalidad.

---

## 10. Comprobantes: consultar, enviar, corregir y anular

En **Ventas ▸ Comprobantes**, pulse un comprobante para abrir su detalle.

### 10.1 Estados SUNAT

| Estado | Qué significa | Qué hacer |
|---|---|---|
| **Por enviar** | Guardado, todavía sin respuesta de la API | Nada: se reintenta solo. También puede pulsar **Enviar ahora** |
| **Pendiente** | Boleta esperando su resumen diario | Se envía sola a las 23:30, o a mano en Resúmenes diarios |
| **Enviado** | SUNAT lo recibió y aún no responde | **Actualizar estado** |
| **Aceptado** | Válido ante SUNAT | — |
| **Rechazado** | SUNAT encontró un error | **Corregir** |
| **Error** | La API lo rechazó (datos, conexión o límite del plan) | Lea el mensaje; corrija o revise Configuración |
| **Anulado** | Dado de baja o anulado | — |

### 10.2 Acciones del detalle

| Acción | Para qué |
|---|---|
| **Imprimir** | PDF en A4 o ticket |
| **Enviar por correo** | Envía al cliente el PDF y, si la API los tiene, el XML y el CDR. El cliente debe tener correo en su ficha |
| **Corregir** | Solo en rechazados: edite el cliente o los productos y se reenvía |
| **Nota de crédito** | Devolución total o parcial, descuento o anulación de un comprobante aceptado |
| **Nota de débito** | Cobrar un adicional (mora, aumento de valor, penalidad) |
| **Guía de remisión** | Genera la guía de traslado de esa venta |
| **Dar de baja** | Anula ante SUNAT un comprobante aceptado |

### 10.3 ¿Cómo anulo un comprobante?

```mermaid
flowchart TD
  A[¿Está aceptado por SUNAT?] -- No --> B[Anular venta:<br/>se anula en el sistema]
  A -- Sí --> C{¿Pasaron más de 7 días?}
  C -- No --> D[Dar de baja<br/>escriba el motivo]
  C -- Sí --> E[Emita una nota de crédito]
```

- **Dar de baja** no está disponible si el comprobante ya tiene notas de crédito o débito.
- Para dar de baja una **boleta**, primero deben haberse enviado las boletas pendientes de ese mismo día (Facturación ▸ Resúmenes diarios).
- Al confirmarse la baja, el sistema devuelve el stock y revierte el cobro o la deuda.

---

## 11. Facturación SUNAT

Menú **SUNAT ▸ Facturación**:

| Pantalla | Para qué |
|---|---|
| **Monitor** | Comprobantes que requieren atención: por enviar, rechazados, con error |
| **Resúmenes diarios** | Resúmenes de boletas enviados, su estado y **Enviar** a mano los pendientes |
| **Bajas** | Comunicaciones de baja y su estado |
| **Retenciones** / **Percepciones** | Comprobantes de retención o percepción (si su empresa es agente) |
| **Consultar CPE** | Verifica ante SUNAT si un comprobante (suyo o de un proveedor) existe y su estado |

---

## 12. Compras

### 12.1 Registrar una compra (Compras ▸ Compras)

1. **Registrar compra:** proveedor, tipo y número del comprobante, fecha y productos con su costo.
2. Elija el almacén de ingreso: el stock aumenta y se actualiza el costo promedio.
3. Elija contado (sale de caja o banco) o crédito (se crea la cuenta por pagar).

### 12.2 Órdenes de compra

**Nueva orden:** pedido al proveedor que puede imprimirse. Al recibir la mercadería, abra la orden y pulse **Registrar la compra**: se precargan sus datos.

### 12.3 Liquidaciones de compra

**Nueva liquidación:** para comprar a personas sin RUC (por ejemplo, productores). Se emite ante SUNAT e ingresa stock.

### 12.4 SIRE RCE

Consulta y gestión del Registro de Compras Electrónico de SUNAT (requiere las credenciales SIRE configuradas).

---

## 13. Cuentas por cobrar y por pagar

### 13.1 Por cobrar (Finanzas ▸ Cuentas ▸ Por cobrar)

- Ventas a crédito con sus cuotas, vencimientos y saldo.
- **Registrar cobro:** elija las cuotas, el monto y el medio de pago.
- **Ver cuenta:** estado de cuenta del cliente, listo para imprimir.

### 13.2 Por pagar (Finanzas ▸ Cuentas ▸ Por pagar)

- Compras a crédito pendientes.
- **Registrar pago:** si su empresa es agente de retención y corresponde, el sistema genera el comprobante de retención.

---

## 14. Reportes y dashboard

### 14.1 Dashboard

Resumen del periodo elegido (hoy, ayer, semana, mes, año o rango): ventas y su comparación con el periodo anterior, ritmo de ventas, estado ante SUNAT, ventas por tipo de comprobante y método de pago, productos y clientes principales, stock bajo y actividad reciente. Los avisos de **Requiere atención** llevan a la pantalla donde se resuelven.

### 14.2 Reportes (Finanzas ▸ Reportes)

| Reporte | Contenido |
|---|---|
| **Comerciales** | Ventas, compras, caja e inventario, exportables a Excel |
| **Tributarios** | Registro de ventas, kardex en formato SUNAT y reportes de la API de facturación |

---

## 15. Usuarios, roles y seguridad

### 15.1 Usuarios (Configuración ▸ Usuarios)

1. **Nuevo:** nombre, correo, **rol en esta empresa** y, si corresponde, los almacenes con los que puede trabajar.
2. Para quitar el acceso, edite al usuario y cambie su estado a **Inactivo**: su historial se conserva.

### 15.2 Roles (Configuración ▸ Roles y permisos)

| Rol | Pensado para |
|---|---|
| **Administrador** | Acceso total (no se puede modificar) |
| **Vendedor** | Ventas, POS, cotizaciones y clientes |
| **Cajero** | POS, caja y cobranzas |
| **Almacenero** | Productos, inventario, guías |
| **Contador** | Consulta general, reportes, SIRE y auditoría |

Puede crear roles propios marcando los permisos que necesite.

### 15.3 Su seguridad (menú de usuario ▸ Seguridad)

- Cambie su contraseña.
- **Active la verificación en dos pasos**: escanee el código QR con Google Authenticator o Microsoft Authenticator y **guarde los códigos de recuperación** en un lugar seguro.

### 15.4 Auditoría (Configuración ▸ Auditoría)

Historial de quién hizo qué y cuándo, y registro de las llamadas a la API de facturación.

---

## 16. Preguntas frecuentes

**¿Qué pasa si se cae internet o la API de facturación mientras vendo?**
La venta se guarda igual. El comprobante queda **Por enviar** y el sistema lo reintenta solo cada pocos minutos.

**Me sale "Se alcanzó el límite del plan de la API de facturación".**
Se agotaron los comprobantes del mes en su plan de la API. Revise **Configuración ▸ Plan de la API**. Sus ventas siguen guardadas en el sistema.

**No me deja vender un producto.**
No hay stock suficiente en el almacén elegido. Registre una compra o un ajuste, o venda desde otro almacén.

**No puedo emitir facturas ni boletas.**
Falta conectar la API de facturación (**Configuración ▸ Conexión**), o la serie no está configurada.

**Una boleta sigue "Pendiente" al día siguiente.**
Envíe el resumen a mano en **Facturación ▸ Resúmenes diarios**. Tiene hasta 7 días.

**El cliente no recibió el correo del comprobante.**
Revise que su ficha tenga el correo correcto y vuelva a usar **Enviar por correo**.

**Mi cuenta dice que la prueba venció.**
Puede seguir consultando y descargando todo, pero no registrar operaciones nuevas hasta renovar el plan (**Ver mi plan**).

---

## 17. Historial del manual

| Versión | Fecha | Cambios |
|---|---|---|
| 1.0 | 24/12/2026 | Versión inicial |
