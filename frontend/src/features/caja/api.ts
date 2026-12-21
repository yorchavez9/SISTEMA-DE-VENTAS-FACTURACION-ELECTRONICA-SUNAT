import { http } from '@/lib/http'
import type { ListParams, Paginated } from '@/types/api'

export const METODOS = { efectivo: 'Efectivo', tarjeta: 'Tarjeta', yape: 'Yape', plin: 'Plin', transferencia: 'Transferencia' } as const
export type Metodo = keyof typeof METODOS

export interface Pago {
  metodo: Metodo
  /** Sin contar el vuelto. */
  monto: string
  referencia: string | null
}

export interface Turno {
  id: number
  caja: { id: number; nombre: string }
  usuario: { id: number; name: string } | null
  abierto_at: string
  monto_apertura: string
  cerrado_at: string | null
  monto_esperado: string | null
  monto_declarado: string | null
  diferencia: string | null
  observacion: string | null
}

export interface TurnoDetalle extends Turno {
  cerrado_por: { id: number; name: string } | null
  /** efectivo = lo que debería haber en el cajón. */
  resumen: { metodos: Partial<Record<Metodo, { ingresos: string; egresos: string }>>; efectivo: string }
}

export interface Movimiento {
  id: number
  tipo: 'ingreso' | 'egreso'
  origen: 'manual' | 'venta' | 'correccion' | 'anulacion' | 'nota' | 'cobranza' | 'pago'
  metodo: Metodo
  monto: string
  concepto: string
  referencia: string | null
  comprobante_id: number | null
  created_at: string
  usuario: { id: number; name: string } | null
}

export interface CajaActual {
  turno: TurnoDetalle | null
  cajas: { id: number; nombre: string; sucursal: { id: number; nombre: string }; ocupada_por: string | null }[]
}

export const cajaKeys = {
  todo: ['caja'] as const,
  actual: ['caja', 'actual'] as const,
  turnos: ['caja', 'turnos'] as const,
  turno: (id: number) => ['caja', 'turno', id] as const,
}

export const cajaApi = {
  actual: async () => (await http.get<{ data: CajaActual }>('/caja/actual')).data.data,
  turnos: async (params: ListParams) => (await http.get<Paginated<Turno>>('/caja/turnos', { params })).data,
  turno: async (id: number) => (await http.get<{ data: TurnoDetalle }>(`/caja/turnos/${id}`)).data.data,
  movimientos: async (id: number, params: ListParams) => (await http.get<Paginated<Movimiento>>(`/caja/turnos/${id}/movimientos`, { params })).data,
  abrir: async (input: { caja_id: number; monto_apertura: string }) => (await http.post<{ data: TurnoDetalle }>('/caja/turnos', input)).data.data,
  cerrar: async (id: number, input: { monto_declarado: string; observacion: string | null }) =>
    (await http.post<{ data: TurnoDetalle }>(`/caja/turnos/${id}/cerrar`, input)).data.data,
  mover: async (input: unknown, clave: string) => {
    await http.post('/caja/movimientos', input, { headers: { 'Idempotency-Key': clave } })
  },
}
