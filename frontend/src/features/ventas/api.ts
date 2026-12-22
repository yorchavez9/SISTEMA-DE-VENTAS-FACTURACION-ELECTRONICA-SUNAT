import { isAxiosError } from 'axios'
import { hoyLima } from '@/lib/format'
import { http } from '@/lib/http'
import type { Metodo } from '@/features/caja/api'
import type { ListParams, Paginated } from '@/types/api'

export const FACTURA = '01'
export const BOLETA = '03'
export const NOTA_CREDITO = '07'
export const NOTA_DEBITO = '08'
/** Venta interna: no es comprobante de pago ni va a SUNAT. */
export const NOTA_VENTA = 'NV'
export const TIPOS_COMPROBANTE: Record<string, string> = { '01': 'Factura', '03': 'Boleta', '07': 'Nota de crédito', '08': 'Nota de débito', NV: 'Nota de venta' }

export type EstadoSunat = 'interno' | 'por_enviar' | 'error' | 'pendiente' | 'enviado' | 'aceptado' | 'rechazado' | 'anulado'

export const ESTADOS_SUNAT: Record<EstadoSunat, { titulo: string; variante: 'default' | 'secondary' | 'outline' | 'destructive' }> = {
  interno: { titulo: 'Interna', variante: 'outline' },
  por_enviar: { titulo: 'Por enviar', variante: 'outline' },
  error: { titulo: 'Con error', variante: 'destructive' },
  pendiente: { titulo: 'Pendiente', variante: 'outline' },
  enviado: { titulo: 'Enviado', variante: 'secondary' },
  aceptado: { titulo: 'Aceptado', variante: 'default' },
  rechazado: { titulo: 'Rechazado', variante: 'destructive' },
  anulado: { titulo: 'Anulado', variante: 'secondary' },
}

export type EstadoResumen = 'por_enviar' | 'sin_respuesta' | 'error' | 'enviado' | 'aceptado' | 'rechazado'

export interface Resumen {
  id: number
  fecha_resumen: string
  cantidad: number
  total: string
  estado: EstadoResumen
  api_id: number | null
  identificador: string | null
  sunat_codigo: string | null
  sunat_mensaje: string | null
  envio_error: string | null
  created_at: string
  /** null = lo generó la tarea nocturna. */
  usuario: { id: number; name: string } | null
  boletas?: { id: number; numero: string; cliente_nombre: string; total: string; sunat_estado: EstadoSunat; sunat_mensaje: string | null }[]
}

export interface Baja {
  id: number
  via: 'RA' | 'RC'
  motivo: string
  estado: EstadoResumen
  api_id: number | null
  identificador: string | null
  sunat_mensaje: string | null
  envio_error: string | null
  created_at: string
}

export interface BajaFila extends Baja {
  usuario: { id: number; name: string } | null
  comprobante: { id: number; numero: string; tipo_comprobante: string; fecha_emision: string; cliente_nombre: string; total: string }
}

export interface OpcionesNota {
  serie: string | null
  motivos: Record<string, string>
  /** Lo que aún se puede acreditar. */
  saldo: string
  items: { id: number; codigo: string; descripcion: string; unidad: string; precio_unitario: string; icbper: string; disponible: string }[]
}

/** Afectaciones de IGV (10, 20, 30) que puede llevar el cargo: las de los productos del comprobante. */
export interface OpcionesNotaDebito {
  serie: string | null
  motivos: Record<string, string>
  afectaciones: string[]
}

export interface Totales {
  gravadas: string
  exoneradas: string
  inafectas: string
  /** Solo en ventas: valor de las líneas de exportación. */
  exportacion?: string
  descuentos: string
  isc: string
  igv: string
  icbper: string
  /** Anticipos aplicados (con IGV), ya descontados del total. */
  anticipos?: string
  total: string
  tasa_igv: string
  detraccion: { cod_bien: string; descripcion: string; porcentaje: string; monto: string; cta_banco: string | null } | null
  /** El cliente la paga además del total. */
  /** en_cobro: factura al crédito; no va en la factura, se percibe con un comprobante 40 en cada cobro. */
  percepcion?: { cod_regimen: string; descripcion: string; porcentaje: string; base: string; monto: string; en_cobro?: boolean } | null
}

export interface AnticipoDisponible {
  id: number
  numero: string
  fecha_emision: string
  total: string
  disponible: string
}

export interface Comprobante extends Totales {
  id: number
  moneda: 'PEN' | 'USD'
  /** Soles por dólar con que se emitió; null en soles. */
  tipo_cambio: string | null
  /** Factura o boleta por un pago adelantado. */
  es_anticipo?: boolean
  anticipos_aplicados?: { id: number; monto: string; anticipo: { id: number; numero: string } }[]
  /** Guías de remisión: las que declara la factura (en_factura) y las que despachan la venta. */
  guias?: { id: number; numero: string; en_factura: boolean; sunat_estado: string }[]
  /** Correo de la ficha del cliente, para sugerirlo al enviar el comprobante. */
  cliente_email?: string | null
  /** En un anticipo: las ventas vigentes donde se descontó. */
  aplicaciones?: { id: number; monto: string; comprobante: { id: number; numero: string } }[]
  serie_id: number | null
  almacen_id: number
  /** Número que tenía como nota de venta. */
  nota_venta: number | null
  /** La nota de venta en la API; null si aún no se registró (nota_venta_api_error dice por qué). */
  nota_venta_api_id?: number | null
  nota_venta_api_error?: string | null
  /** Solo en notas de venta. */
  empresa?: { ruc: string; razon_social: string; nombre_comercial: string | null; direccion: string | null; telefono: string | null }
  tercero_id: number | null
  tipo_comprobante: string
  numero: string
  fecha_emision: string
  fecha_vencimiento: string | null
  forma_pago: 'contado' | 'credito'
  cliente_tipo_doc: string
  cliente_num_doc: string
  cliente_nombre: string
  cliente_direccion: string | null
  observacion: string | null
  estado: 'emitido' | 'anulado'
  envio_modo: 'individual' | 'diferido' | 'resumen'
  resumen?: { id: number; fecha_resumen: string; estado: EstadoResumen } | null
  sunat_estado: EstadoSunat
  sunat_codigo: string | null
  sunat_mensaje: string | null
  sunat_notas: string[] | null
  api_id: number | null
  api_total: string | null
  envio_error: string | null
  created_at: string
  usuario?: { id: number; name: string } | null
  sucursal_id: number
  sucursal?: { id: number; nombre: string }
  almacen?: { id: number; nombre: string }
  items?: {
    id: number
    /** Vacío solo en notas de crédito por descuento. */
    producto_id: number
    codigo: string
    descripcion: string
    unidad: string
    cantidad: string
    precio_unitario: string
    descuento: string
    total: string
  }[]
  baja?: Baja | null
  cotizacion?: { id: number; numero: number } | null
  /** En una nota: el comprobante que modifica. */
  afectado?: { id: number; numero: string; tipo_comprobante: string } | null
  des_motivo: string | null
  por_devolver?: string
  notas?: { id: number; tipo_comprobante: string; numero: string; total: string; estado: 'emitido' | 'anulado'; sunat_estado: EstadoSunat }[]
  cobros?: { id: number; tipo: 'ingreso' | 'egreso'; metodo: Metodo; monto: string; referencia: string | null }[]
  cuotas?: { id: number; numero: number; monto: string; fecha_pago: string }[]
}

export interface OpcionesVenta {
  puede_emitir: boolean
  tasa_igv: string
  /** Turno de caja abierto por el usuario. */
  turno: { id: number; caja: { id: number; nombre: string; sucursal_id: number } } | null
  boleta_envio: 'individual' | 'resumen'
  /** Tipo de cambio venta de hoy; null si no se registró (no se puede vender en dólares). */
  tipo_cambio: string | null
  series: { id: number; sucursal_id: number; tipo_comprobante: string; serie: string; sucursal: { id: number; nombre: string } }[]
  almacenes: { id: number; sucursal_id: number; nombre: string }[]
  listas_precio: { id: number; nombre: string }[]
}

export interface ProductoVenta {
  id: number
  sku: string
  codigo_barras: string | null
  nombre: string
  categoria_id: number | null
  /** URL firmada de la foto, o null. */
  imagen_url: string | null
  unidad: string
  precio_venta: string
  precios: { lista_precio_id: number; cantidad_minima: string; precio: string }[]
  /** null = servicio, no lleva stock. */
  stock: string | null
}

export const ventasKeys = {
  todo: ['ventas'] as const,
  lista: ['ventas', 'lista'] as const,
  detalle: (id: number) => ['ventas', 'detalle', id] as const,
  opciones: ['ventas', 'opciones'] as const,
  productos: ['ventas', 'productos'] as const,
  resumenes: ['ventas', 'resumenes'] as const,
  monitor: ['ventas', 'monitor'] as const,
  bajas: ['ventas', 'bajas'] as const,
  cotizaciones: ['ventas', 'cotizaciones'] as const,
  cotizacion: (id: number) => ['ventas', 'cotizacion', id] as const,
}

export async function pedirArchivo(url: string, formato?: string): Promise<Blob> {
  try {
    return (await http.get<Blob>(url, { params: { formato }, responseType: 'blob' })).data
  } catch (e) {
    // El error también llega como Blob: se convierte para poder mostrar su mensaje.
    if (isAxiosError(e) && e.response?.data instanceof Blob) {
      e.response.data = await e.response.data.text().then(JSON.parse).catch(() => ({}))
    }
    throw e
  }
}

export function guardarArchivo(archivo: Blob, nombre: string) {
  const url = URL.createObjectURL(archivo)
  const a = document.createElement('a')
  a.href = url
  a.download = nombre
  a.click()
  setTimeout(() => URL.revokeObjectURL(url), 1000)
}

export const ventasApi = {
  opciones: async () => (await http.get<{ data: OpcionesVenta }>('/ventas/opciones')).data.data,
  productos: async (params: ListParams & { almacen_id?: number; categoria_id?: number; disponibles?: 1 }) =>
    (await http.get<Paginated<ProductoVenta>>('/ventas/productos', { params })).data,
  categorias: async () => (await http.get<{ data: { id: number; nombre: string }[] }>('/ventas/categorias')).data.data,
  calcular: async (input: unknown, signal?: AbortSignal, tipo: 'venta' | 'cotizacion' = 'venta') =>
    (await http.post<{ data: Totales & { lineas: string[] } }>(tipo === 'venta' ? '/ventas/calcular' : '/cotizaciones/calcular', input, { signal })).data.data,
  emitir: async (input: unknown, clave: string) =>
    (await http.post<{ data: Comprobante }>('/ventas/comprobantes', input, { headers: { 'Idempotency-Key': clave } })).data.data,
  notaVenta: async (input: unknown, clave: string) =>
    (await http.post<{ data: Comprobante }>('/ventas/notas-venta', input, { headers: { 'Idempotency-Key': clave } })).data.data,
  registrarNotaVenta: async (id: number) => (await http.post<{ data: Comprobante }>(`/ventas/notas-venta/${id}/registrar`)).data.data,
  pdfNotaVenta: (id: number, formato?: string) => pedirArchivo(`/ventas/notas-venta/${id}/pdf`, formato),
  convertir: async (id: number, input: unknown) => (await http.post<{ data: Comprobante }>(`/ventas/notas-venta/${id}/convertir`, input)).data.data,
  listar: async (params: ListParams) => (await http.get<Paginated<Comprobante>>('/ventas/comprobantes', { params })).data,
  ver: async (id: number) => (await http.get<{ data: Comprobante }>(`/ventas/comprobantes/${id}`)).data.data,
  corregir: async (id: number, input: unknown) => (await http.put<{ data: Comprobante }>(`/ventas/comprobantes/${id}`, input)).data.data,
  enviar: async (id: number) => (await http.post<{ data: Comprobante }>(`/ventas/comprobantes/${id}/enviar`)).data.data,
  anular: async (id: number) => (await http.post<{ data: Comprobante }>(`/ventas/comprobantes/${id}/anular`)).data.data,
  baja: async (id: number, motivo: string) => (await http.post<{ data: Baja }>(`/ventas/comprobantes/${id}/baja`, { motivo })).data.data,
  devolver: async (id: number, input?: { metodo: string; referencia: string | null }) =>
    (await http.post<{ data: Comprobante }>(`/ventas/comprobantes/${id}/devolver`, input)).data.data,
  opcionesNota: async (id: number) => (await http.get<{ data: OpcionesNota }>(`/ventas/comprobantes/${id}/nota-credito`)).data.data,
  emitirNota: async (id: number, input: unknown, clave: string) =>
    (await http.post<{ data: Comprobante }>(`/ventas/comprobantes/${id}/nota-credito`, input, { headers: { 'Idempotency-Key': clave } })).data.data,
  /** Guías del cliente que una factura nueva puede declarar. */
  guiasDisponibles: async (terceroId: number) =>
    (await http.get<{ data: { id: number; numero: string; fecha_traslado: string; sunat_estado: string }[] }>('/ventas/guias', { params: { tercero_id: terceroId } })).data.data,
  anticipos: async (terceroId: number, tipo: string) =>
    (await http.get<{ data: AnticipoDisponible[] }>('/ventas/anticipos', { params: { tercero_id: terceroId, tipo } })).data.data,
  opcionesNotaDebito: async (id: number) => (await http.get<{ data: OpcionesNotaDebito }>(`/ventas/comprobantes/${id}/nota-debito`)).data.data,
  emitirNotaDebito: async (id: number, input: unknown, clave: string) =>
    (await http.post<{ data: Comprobante }>(`/ventas/comprobantes/${id}/nota-debito`, input, { headers: { 'Idempotency-Key': clave } })).data.data,
  enviarCorreo: async (id: number, email: string) => (await http.post<{ message: string }>(`/ventas/comprobantes/${id}/correo`, { email })).data.message,
  archivo: (id: number, archivo: 'pdf' | 'xml' | 'cdr', formato?: string) => pedirArchivo(`/ventas/comprobantes/${id}/${archivo}`, formato),
}

/** Abre el PDF en otra pestaña. Debe llamarse desde un clic: la pestaña se abre antes de esperar para que no la bloquee el navegador. */
export function abrirPdf(id: number, formato: string) {
  return abrirEnPestana(() => ventasApi.archivo(id, 'pdf', formato))
}

/** Igual que abrirPdf, para cualquier archivo que devuelva el servidor. */
export async function abrirEnPestana(obtener: () => Promise<Blob>) {
  const pestana = window.open('', '_blank')
  try {
    const url = URL.createObjectURL(await obtener())
    if (pestana) pestana.location.href = url
    setTimeout(() => URL.revokeObjectURL(url), 60_000)
  } catch (e) {
    pestana?.close()
    throw e
  }
}

/** Lo cobrado por medio de pago, descontando devoluciones. */
export function cobradoPorMetodo(c: Pick<Comprobante, 'cobros'>) {
  const neto = new Map<Metodo, { centimos: number; referencia: string | null }>()
  for (const m of c.cobros ?? []) {
    const previo = neto.get(m.metodo)
    neto.set(m.metodo, {
      centimos: (previo?.centimos ?? 0) + Math.round(Number(m.monto) * 100) * (m.tipo === 'ingreso' ? 1 : -1),
      referencia: m.referencia ?? previo?.referencia ?? null,
    })
  }
  return [...neto].filter(([, x]) => x.centimos !== 0).map(([metodo, x]) => ({ metodo, monto: (x.centimos / 100).toFixed(2), referencia: x.referencia }))
}

/** Los 5 estados de la API; facturada la agrega el sistema. */
export type EstadoCotizacion = 'borrador' | 'enviada' | 'aceptada' | 'rechazada' | 'vencida'
export type Situacion = EstadoCotizacion | 'facturada'

export const SITUACIONES: Record<Situacion, { titulo: string; variante: 'default' | 'secondary' | 'outline' | 'destructive' }> = {
  borrador: { titulo: 'Borrador', variante: 'outline' },
  enviada: { titulo: 'Enviada', variante: 'outline' },
  aceptada: { titulo: 'Aceptada', variante: 'default' },
  rechazada: { titulo: 'Rechazada', variante: 'secondary' },
  vencida: { titulo: 'Vencida', variante: 'destructive' },
  facturada: { titulo: 'Facturada', variante: 'secondary' },
}

export interface Cotizacion extends Omit<Totales, 'detraccion'> {
  id: number
  numero: number
  fecha: string
  valida_hasta: string
  situacion: Situacion
  estado: EstadoCotizacion
  /** Id en la API; null si aún no se registró (api_error dice por qué). */
  api_id: number | null
  api_error: string | null
  tercero_id: number | null
  cliente_tipo_doc: string
  cliente_num_doc: string
  cliente_nombre: string
  cliente_direccion: string | null
  condiciones: string | null
  usuario: { id: number; name: string } | null
  comprobante: { id: number; numero: string } | null
}

export interface CotizacionDetalle extends Cotizacion {
  items: NonNullable<Comprobante['items']>
  empresa: { ruc: string; razon_social: string; nombre_comercial: string | null; direccion: string | null; telefono: string | null; email: string | null }
}

export const cotizacionesApi = {
  listar: async (params: ListParams) => (await http.get<Paginated<Cotizacion>>('/cotizaciones', { params })).data,
  opciones: async () => (await http.get<{ data: Pick<OpcionesVenta, 'listas_precio'> }>('/cotizaciones/opciones')).data.data,
  productos: async (params: ListParams) => (await http.get<Paginated<ProductoVenta>>('/cotizaciones/productos', { params })).data,
  ver: async (id: number) => (await http.get<{ data: CotizacionDetalle }>(`/cotizaciones/${id}`)).data.data,
  guardar: async (id: number | null, input: unknown, clave: string) =>
    (
      await (id
        ? http.put<{ data: CotizacionDetalle }>(`/cotizaciones/${id}`, input)
        : http.post<{ data: CotizacionDetalle }>('/cotizaciones', input, { headers: { 'Idempotency-Key': clave } }))
    ).data.data,
  estado: async (id: number, estado: EstadoCotizacion) => (await http.patch<{ data: CotizacionDetalle }>(`/cotizaciones/${id}/estado`, { estado })).data.data,
  registrar: async (id: number) => (await http.post<{ data: CotizacionDetalle }>(`/cotizaciones/${id}/registrar`)).data.data,
  pdf: (id: number, formato?: string) => pedirArchivo(`/cotizaciones/${id}/pdf`, formato),
}

export const resumenesApi = {
  listar: async (params: ListParams) => (await http.get<Paginated<Resumen>>('/facturacion/resumenes', { params })).data,
  pendientes: async () =>
    (await http.get<{ data: { fecha: string; cantidad: number; total: string; vencido: boolean }[] }>('/facturacion/resumenes/pendientes')).data.data,
  ver: async (id: number) => (await http.get<{ data: Resumen }>(`/facturacion/resumenes/${id}`)).data.data,
  generar: async (fecha: string) => (await http.post<{ data: Resumen }>('/facturacion/resumenes', { fecha })).data.data,
  consultar: async (id: number) => (await http.post<{ data: Resumen }>(`/facturacion/resumenes/${id}/consultar`)).data.data,
  archivo: (id: number, archivo: 'xml' | 'cdr') => pedirArchivo(`/facturacion/resumenes/${id}/${archivo}`),
}

/** Respuesta de /consultar-cpe o /consultar-cdr: su formato no está documentado. */
export type ConsultaCpe = Record<string, unknown> | null

export const consultasApi = {
  estado: async (params: Record<string, string>) => (await http.get<{ data: ConsultaCpe }>('/facturacion/consultas/cpe', { params })).data.data,
  cdr: async (input: Record<string, string>) => (await http.post<{ data: ConsultaCpe }>('/facturacion/consultas/cdr', input)).data.data,
}

export const bajasApi = {
  listar: async (params: ListParams) => (await http.get<Paginated<BajaFila>>('/facturacion/bajas', { params })).data,
  consultar: async (id: number) => {
    await http.post(`/facturacion/bajas/${id}/consultar`)
  },
  archivo: (id: number, archivo: 'xml' | 'cdr') => pedirArchivo(`/facturacion/bajas/${id}/${archivo}`),
}

/** SUNAT permite dar de baja hasta 7 días después de emitir. */
export const enPlazoDeBaja = (c: Pick<Comprobante, 'fecha_emision'>) =>
  (Date.parse(hoyLima()) - Date.parse(c.fecha_emision.slice(0, 10))) / 86_400_000 <= 7

export interface Monitor {
  conteos: Partial<Record<EstadoSunat, number>>
  mas_antiguo: string | null
  por_reenviar: number
  boletas_fuera_de_plazo: number
  resumenes_con_problemas: number
  cola_detenida: boolean
}

export interface MonitorApi {
  sunat: { disponible?: boolean } | null
  documentos_mes: { current: number; limit: number | null; unlimited?: boolean } | null
}

export const monitorApi = {
  resumen: async () => (await http.get<{ data: Monitor }>('/facturacion/monitor')).data.data,
  api: async () => (await http.get<{ data: MonitorApi | null }>('/facturacion/monitor/api')).data.data,
  reenviar: async () => (await http.post<{ data: { cantidad: number } }>('/facturacion/monitor/reenviar')).data.data.cantidad,
}

/** Vale para resúmenes y bajas. */
export const resumenEnCurso = (r: Pick<Resumen, 'estado'>) => r.estado === 'por_enviar' || r.estado === 'enviado' || r.estado === 'sin_respuesta'

/** Todavía puede cambiar solo: conviene seguir consultando. */
export const enCurso = (c: Pick<Comprobante, 'sunat_estado' | 'envio_modo'>) =>
  c.sunat_estado === 'por_enviar' || c.sunat_estado === 'enviado' || (c.sunat_estado === 'pendiente' && c.envio_modo === 'individual')

/** SUNAT no lo aceptó: se puede anular aquí. */
export const noAceptado = (c: Pick<Comprobante, 'estado' | 'sunat_estado'>) =>
  c.estado === 'emitido' && (c.sunat_estado === 'error' || c.sunat_estado === 'rechazado')

/** Una nota de crédito no se corrige: se anula y se emite otra. */
export const corregible = (c: Pick<Comprobante, 'estado' | 'sunat_estado' | 'tipo_comprobante'>) => noAceptado(c) && c.tipo_comprobante !== NOTA_CREDITO

/** Precio de la lista para esa cantidad; si no tiene, el precio normal. */
/** Precio del catálogo (en soles) en la moneda de la venta: en dólares, al tipo de cambio y redondeado hacia arriba. */
export function enMoneda(soles: string, tc: string | null): string {
  return tc ? (Math.ceil((Number(soles) / Number(tc)) * 10000) / 10000).toFixed(4) : soles
}

/** Lo que entra a caja: en dólares se cobra en soles al tipo de cambio de la venta (en céntimos enteros, como el servidor). */
export function enSoles(monto: number, tc: string | null): number {
  return tc ? Math.round((Math.round(monto * 100) * Math.round(Number(tc) * 10000)) / 10000) / 100 : monto
}

export function precioDe(p: Pick<ProductoVenta, 'precio_venta' | 'precios'>, listaId: number | null, cantidad: string): string {
  const tramo = p.precios
    .filter((x) => x.lista_precio_id === listaId && Number(cantidad) >= Number(x.cantidad_minima))
    .sort((a, b) => Number(b.cantidad_minima) - Number(a.cantidad_minima))[0]
  return tramo?.precio ?? p.precio_venta
}
