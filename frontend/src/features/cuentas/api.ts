import { http } from '@/lib/http'
import type { Movimiento } from '@/features/caja/api'
import type { EstadoSunat, Totales } from '@/features/ventas/api'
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
  saldo: string
  vencido: string
}

export interface CuentaDetalle extends Omit<PorCobrar, 'fecha_vencimiento' | 'vencido'> {
  estado: 'emitido' | 'anulado'
  detraccion: Totales['detraccion']
  cuotas: { numero: number; monto: string; fecha_pago: string; saldo: string; dias_atraso: number }[]
  cobros: Movimiento[]
  notas: { id: number; numero: string; total: string; estado: 'emitido' | 'anulado'; sunat_estado: EstadoSunat }[]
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
}

export const cobrarApi = {
  listar: async (params: ListParams) => (await http.get<Paginated<PorCobrar>>('/cuentas/cobrar', { params })).data,
  resumen: async () => (await http.get<{ data: ResumenCuentas }>('/cuentas/cobrar/resumen')).data.data,
  ver: async (id: number) => (await http.get<{ data: CuentaDetalle }>(`/cuentas/cobrar/${id}`)).data.data,
  cobrar: async (id: number, input: unknown, clave: string) => {
    await http.post(`/cuentas/cobrar/${id}/cobros`, input, { headers: { 'Idempotency-Key': clave } })
  },
}
