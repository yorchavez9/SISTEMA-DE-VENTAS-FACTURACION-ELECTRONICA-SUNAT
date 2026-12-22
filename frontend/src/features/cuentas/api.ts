import { http } from '@/lib/http'
import type { Movimiento } from '@/features/caja/api'
import type { Retencion } from '@/features/compras/api'
import { pedirArchivo, type EstadoSunat, type Totales } from '@/features/ventas/api'
import type { ListParams, Paginated } from '@/types/api'

export interface PorCobrar {
  id: number
  numero: string
  tipo_comprobante: string
  cliente_nombre: string
  cliente_num_doc: string
  fecha_emision: string
  fecha_vencimiento: string | null
  total: string
  /** Montos, saldo y cobros en la moneda del comprobante; el cobro entra a caja en soles al tipo de cambio. */
  moneda: 'PEN' | 'USD'
  tipo_cambio: string | null
  saldo: string
  vencido: string
}

export interface CuentaDetalle extends Omit<PorCobrar, 'fecha_vencimiento' | 'vencido'> {
  tercero_id: number | null
  estado: 'emitido' | 'anulado'
  detraccion: Totales['detraccion']
  percepcion: Totales['percepcion']
  /** Comprobantes de percepción (40) emitidos con cada cobro. */
  percepciones: Percepcion[]
  cuotas: { numero: number; monto: string; fecha_pago: string; saldo: string; dias_atraso: number }[]
  cobros: (Movimiento & { importe_documento: string | null })[]
  /** En una nota de débito: el comprobante que modifica y el motivo. */
  afectado: string | null
  des_motivo: string | null
  notas: { id: number; numero: string; total: string; estado: 'emitido' | 'anulado'; sunat_estado: EstadoSunat }[]
}

/** Comprobante de percepción (tipo 40): mismos datos que el de retención. */
export type Percepcion = Retencion

export interface PercepcionFila extends Percepcion {
  comprobante: { id: number; numero: string; tipo_comprobante: string; cliente_nombre: string; cliente_num_doc: string; total: string } | null
  usuario: string | null
  /** Lo percibido que falta devolver al cliente tras revertir la percepción. */
  por_devolver: string | null
}

/** Lo que se percibe además de un cobro, como lo calcula el sistema. */
export function percepcionDelCobro(c: Pick<CuentaDetalle, 'percepcion'>, monto: number): number {
  return c.percepcion?.en_cobro ? Math.round(monto * Number(c.percepcion.porcentaje)) / 100 : 0
}

export const TRAMOS = { por_vencer: 'Por vencer', '1_30': 'Vencido 1 a 30 días', '31_60': 'Vencido 31 a 60 días', mas_60: 'Vencido más de 60 días' } as const

export interface ResumenCuentas {
  total: string
  vencido: string
  documentos: number
  clientes: number
  tramos: Record<keyof typeof TRAMOS, string>
}

export const cuentasKeys = {
  todo: ['cuentas'] as const,
  cobrar: ['cuentas', 'cobrar'] as const,
  resumen: ['cuentas', 'resumen'] as const,
  detalle: (id: number) => ['cuentas', 'detalle', id] as const,
  estado: (terceroId: number) => ['cuentas', 'estado', terceroId] as const,
  percepciones: ['cuentas', 'percepciones'] as const,
}

export interface EstadoCuenta {
  fecha: string
  empresa: { ruc: string; razon_social: string; nombre_comercial: string | null; direccion: string | null; telefono: string | null; email: string | null }
  cliente: { id: number; tipo_doc: string; num_doc: string; razon_social: string; direccion: string | null; limite_credito: string | null }
  resumen: ResumenCuentas
  documentos: (Pick<PorCobrar, 'id' | 'numero' | 'tipo_comprobante' | 'fecha_emision' | 'total' | 'saldo' | 'moneda'> & {
    abonado: string
    cuotas: CuentaDetalle['cuotas']
  })[]
}

export const cobrarApi = {
  listar: async (params: ListParams) => (await http.get<Paginated<PorCobrar>>('/cuentas/cobrar', { params })).data,
  resumen: async () => (await http.get<{ data: ResumenCuentas }>('/cuentas/cobrar/resumen')).data.data,
  ver: async (id: number) => (await http.get<{ data: CuentaDetalle }>(`/cuentas/cobrar/${id}`)).data.data,
  estado: async (terceroId: number) => (await http.get<{ data: EstadoCuenta }>(`/cuentas/cobrar/estado/${terceroId}`)).data.data,
  cobrar: async (id: number, input: unknown, clave: string) => {
    await http.post(`/cuentas/cobrar/${id}/cobros`, input, { headers: { 'Idempotency-Key': clave } })
  },
  percepciones: async (params: ListParams) => (await http.get<Paginated<PercepcionFila>>('/cuentas/cobrar/percepciones', { params })).data,
  reintentarPercepcion: async (id: number) => {
    await http.post(`/cuentas/cobrar/percepciones/${id}/reintentar`)
  },
  revertirPercepcion: async (id: number, motivo: string) => {
    await http.post(`/cuentas/cobrar/percepciones/${id}/revertir`, { motivo })
  },
  devolverPercepcion: async (id: number, input: { metodo: string; referencia: string | null }, clave: string) => {
    await http.post(`/cuentas/cobrar/percepciones/${id}/devolver`, input, { headers: { 'Idempotency-Key': clave } })
  },
  /** PDF (en el tamaño pedido), XML o CDR del comprobante de percepción. */
  archivoPercepcion: (id: number, archivo: 'pdf' | 'xml' | 'cdr', formato?: string) => pedirArchivo(`/cuentas/cobrar/percepciones/${id}/${archivo}`, formato),
}
