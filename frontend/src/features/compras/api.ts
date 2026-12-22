import { http } from '@/lib/http'
import type { Metodo, Movimiento } from '@/features/caja/api'
import type { Nombrado } from '@/features/catalogo/api'
import type { ResumenCuentas } from '@/features/cuentas/api'
import type { ListParams, Paginated } from '@/types/api'
import { pedirArchivo } from '@/features/ventas/api'

export const FACTURA_COMPRA = '01'
export const TIPOS_COMPRA: Record<string, string> = { '01': 'Factura', '03': 'Boleta', '12': 'Ticket', '00': 'Otro documento' }

/** Los importes no llegan si el usuario no puede ver costos. */
export interface Compra {
  id: number
  numero: string
  tipo_comprobante: string
  proveedor_nombre: string
  proveedor_num_doc: string
  fecha_emision: string
  fecha_vencimiento: string
  forma_pago: 'contado' | 'credito'
  estado: 'registrada' | 'anulada'
  total?: string
  almacen: Nombrado
}

export interface CompraDetalle extends Compra {
  tercero_id: number
  credito_fiscal: boolean
  gravadas?: string
  no_gravadas?: string
  igv?: string
  redondeo?: string
  saldo?: string
  observacion: string | null
  motivo_anulacion: string | null
  usuario: { id: number; name: string } | null
  items: { id: number; codigo: string; descripcion: string; unidad: string; cantidad: string; total?: string; costo_unitario?: string }[]
  pagos?: Movimiento[]
  /** Porcentaje que se retendrá en el próximo pago, si corresponde. */
  retencion?: string | null
  retenciones?: Retencion[]
  /** Orden de compra que atendió. */
  orden?: { id: number; codigo: string } | null
}

/** Comprobante de retención (tipo 20) emitido al pagar. */
export interface Retencion {
  id: number
  numero: string
  fecha_emision: string
  importe: string
  porcentaje: string
  monto: string
  sunat_estado: 'por_enviar' | 'enviado' | 'aceptado' | 'rechazado' | 'error' | 'anulado'
  sunat_mensaje: string | null
  envio_error: string | null
  api_id: number | null
  /** La última reversión (RR) pedida, si la hay. */
  reversion?: Reversion | null
}

export interface Reversion {
  id: number
  estado: 'por_enviar' | 'sin_respuesta' | 'enviado' | 'aceptado' | 'rechazado' | 'error'
  motivo: string
  identificador: string | null
  sunat_mensaje: string | null
  envio_error: string | null
}

/** Fila de Facturación SUNAT > Retenciones. */
export interface RetencionFila extends Retencion {
  compra: { id: number; numero: string; tipo_comprobante: string; proveedor_nombre: string; proveedor_num_doc: string; total: string } | null
  /** Facturas que cubre: un comprobante puede agrupar varias del mismo proveedor. */
  documentos: { compra_id: number; numero: string; importe: string; monto: string }[]
  usuario: string | null
}

export const ESTADOS_RETENCION: Record<Retencion['sunat_estado'], string> = {
  por_enviar: 'Por enviar',
  enviado: 'Enviada, sin respuesta de SUNAT',
  aceptado: 'Aceptada por SUNAT',
  rechazado: 'Rechazada por SUNAT',
  error: 'Con error',
  anulado: 'Anulada',
}

export const EXCLUSIONES_RETENCION: Record<string, string> = {
  detraccion: 'La operación está sujeta a detracción',
  percepcion: 'La operación está sujeta a percepción',
}

export interface OpcionesCompra {
  almacenes: (Nombrado & { sucursal: Nombrado })[]
  /** false en el NRUS. */
  credito_fiscal: boolean
  /** Tiene permiso y turno de caja abierto. */
  puede_pagar: boolean
}

export interface ProductoCompra {
  id: number
  sku: string
  nombre: string
  unidad: string
  tipo: 'bien' | 'servicio'
  gravado: boolean
}

export interface PorPagar {
  id: number
  tercero_id: number
  numero: string
  tipo_comprobante: string
  proveedor_nombre: string
  proveedor_num_doc: string
  fecha_emision: string
  fecha_vencimiento: string
  total: string
  saldo: string
  dias_atraso: number
}

export const comprasKeys = {
  todo: ['compras'] as const,
  lista: ['compras', 'lista'] as const,
  opciones: ['compras', 'opciones'] as const,
  productos: ['compras', 'productos'] as const,
  detalle: (id: number) => ['compras', 'detalle', id] as const,
  porPagar: ['compras', 'por-pagar'] as const,
  resumen: ['compras', 'resumen'] as const,
  retenciones: ['compras', 'retenciones'] as const,
}

const conClave = (clave: string) => ({ headers: { 'Idempotency-Key': clave } })

export const comprasApi = {
  listar: async (params: ListParams) => (await http.get<Paginated<Compra>>('/compras', { params })).data,
  opciones: async () => (await http.get<{ data: OpcionesCompra }>('/compras/opciones')).data.data,
  productos: async (params: ListParams) => (await http.get<Paginated<ProductoCompra>>('/compras/productos', { params })).data,
  ver: async (id: number) => (await http.get<{ data: CompraDetalle }>(`/compras/${id}`)).data.data,
  registrar: async (input: unknown, clave: string) => (await http.post<{ data: CompraDetalle }>('/compras', input, conClave(clave))).data.data,
  anular: async (id: number, motivo: string) => (await http.post<{ data: CompraDetalle }>(`/compras/${id}/anular`, { motivo })).data.data,
  porPagar: async (params: ListParams) => (await http.get<Paginated<PorPagar>>('/cuentas/pagar', { params })).data,
  resumen: async () => (await http.get<{ data: Omit<ResumenCuentas, 'clientes'> & { proveedores: number } }>('/cuentas/pagar/resumen')).data.data,
  pagar: async (id: number, input: { metodo: Metodo; monto: string; referencia: string | null; sin_retencion: string | null }, clave: string) => {
    await http.post(`/cuentas/pagar/${id}/pagos`, input, conClave(clave))
  },
  pagarVarias: async (
    input: { compras: { id: number; importe: string }[]; metodo: Metodo; referencia: string | null; sin_retencion: string | null },
    clave: string,
  ) => {
    await http.post('/cuentas/pagar/pagos', input, conClave(clave))
  },
  retenciones: async (params: ListParams) => (await http.get<Paginated<RetencionFila>>('/cuentas/pagar/retenciones', { params })).data,
  reintentarRetencion: async (id: number) => {
    await http.post(`/cuentas/pagar/retenciones/${id}/reintentar`)
  },
  revertirRetencion: async (id: number, motivo: string) => {
    await http.post(`/cuentas/pagar/retenciones/${id}/revertir`, { motivo })
  },
  /** PDF (en el tamaño pedido), XML o CDR del comprobante de retención. */
  archivoRetencion: (id: number, archivo: 'pdf' | 'xml' | 'cdr', formato?: string) => pedirArchivo(`/cuentas/pagar/retenciones/${id}/${archivo}`, formato),
}

/** Pedido a un proveedor: interno, no va a SUNAT ni mueve stock. La cierra la compra que la atiende. */
export interface OrdenCompra {
  id: number
  numero: number
  codigo: string
  tercero_id: number
  proveedor_num_doc: string
  proveedor_nombre: string
  almacen_id: number
  almacen: Nombrado
  fecha_emision: string
  fecha_entrega: string | null
  total: string
  condiciones: string | null
  observacion: string | null
  estado: 'emitida' | 'recibida' | 'anulada'
  compra: { id: number; numero: string } | null
  motivo_anulacion: string | null
}

export interface OrdenCompraDetalle extends OrdenCompra {
  items: {
    id: number
    producto_id: number
    codigo: string
    descripcion: string
    unidad: string
    cantidad: string
    precio: string
    total: string
    gravado: boolean
  }[]
  usuario: { id: number; name: string } | null
  empresa: { ruc: string; razon_social: string; nombre_comercial: string | null; direccion: string | null; telefono: string | null; email: string | null }
  proveedor_direccion: string | null
}

export interface OrdenCompraInput {
  tercero_id: number
  almacen_id: number
  fecha_entrega: string | null
  condiciones: string | null
  observacion: string | null
  items: { producto_id: number; cantidad: string; precio: string }[]
}

export const ordenesKeys = {
  todo: ['compras', 'ordenes'] as const,
  detalle: (id: number) => ['compras', 'ordenes', 'detalle', id] as const,
}

export const ordenesApi = {
  listar: async (params: ListParams) => (await http.get<Paginated<OrdenCompra>>('/compras/ordenes', { params })).data,
  ver: async (id: number) => (await http.get<{ data: OrdenCompraDetalle }>(`/compras/ordenes/${id}`)).data.data,
  crear: async (input: OrdenCompraInput, clave: string) =>
    (await http.post<{ data: OrdenCompraDetalle }>('/compras/ordenes', input, conClave(clave))).data.data,
  actualizar: async (id: number, input: OrdenCompraInput) => (await http.put<{ data: OrdenCompraDetalle }>(`/compras/ordenes/${id}`, input)).data.data,
  anular: async (id: number, motivo: string) => {
    await http.post(`/compras/ordenes/${id}/anular`, { motivo })
  },
}
