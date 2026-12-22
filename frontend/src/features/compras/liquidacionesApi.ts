import { http } from '@/lib/http'
import { pedirArchivo } from '@/features/ventas/api'
import type { ListParams, Paginated } from '@/types/api'

export type EstadoLiquidacion = 'por_enviar' | 'enviado' | 'aceptado' | 'rechazado' | 'error' | 'descartado' | 'anulando' | 'anulado'

export const ESTADOS_LIQUIDACION: Record<EstadoLiquidacion, { titulo: string; variante: 'default' | 'secondary' | 'outline' | 'destructive' }> = {
  por_enviar: { titulo: 'Por enviar', variante: 'outline' },
  enviado: { titulo: 'Enviada', variante: 'secondary' },
  aceptado: { titulo: 'Aceptada', variante: 'default' },
  rechazado: { titulo: 'Rechazada', variante: 'destructive' },
  error: { titulo: 'Con error', variante: 'destructive' },
  descartado: { titulo: 'Descartada', variante: 'outline' },
  anulando: { titulo: 'Revirtiendo', variante: 'secondary' },
  anulado: { titulo: 'Revertida', variante: 'outline' },
}

export const CAUSALES_REVERSION = {
  producto: 'Error en la descripción del bien',
  vendedor_nombre: 'Error en el nombre del vendedor',
  vendedor_documento: 'Error en el documento del vendedor',
} as const

export const enCursoLiquidacion = (l: Pick<Liquidacion, 'sunat_estado'>) => ['por_enviar', 'enviado', 'anulando'].includes(l.sunat_estado)

export interface Liquidacion {
  id: number
  numero: string
  fecha_emision: string
  vendedor_tipo_doc: string
  vendedor_num_doc: string
  vendedor_nombre: string
  gravadas: string
  igv: string
  total: string
  /** Los tres siguientes los calcula la API: se conocen después de enviarla. */
  porcentaje_renta: string | null
  renta: string | null
  neto: string | null
  sunat_estado: EstadoLiquidacion
  sunat_mensaje: string | null
  envio_error: string | null
  api_id: number | null
  enviado_at: string | null
  almacen: { id: number; nombre: string }
}

export interface LiquidacionDetalle extends Liquidacion {
  vendedor_direccion: string
  vendedor_ubigeo: string
  lugar_direccion: string
  lugar_ubigeo: string
  observacion: string | null
  usuario: { id: number; name: string } | null
  reversion_causal: keyof typeof CAUSALES_REVERSION | null
  reversion_motivo: string | null
  reversion_ticket: string | null
  pagos: { id: number; metodo: string; monto: string; referencia: string | null; created_at: string }[]
  items: { id: number; descripcion: string; unidad: string; cantidad: string; valor_unitario: string; valor: string; igv: string }[]
}

export interface OpcionesLiquidacion {
  puede_emitir: boolean
  series: { id: number; sucursal_id: number; serie: string }[]
  almacenes: { id: number; nombre: string; sucursal_id: number; direccion: string | null; ubigeo: string | null }[]
}

/** Totales del periodo según la API (Formulario 617) y las liquidaciones del sistema en ese mes. */
export interface RetencionesPeriodo {
  totales: {
    cantidad: number
    base_imponible_igv: number
    igv_retenido: number
    base_renta: number
    renta_retenida: number
    neto_pagado_vendedor: number
  } | null
  nota: string | null
  liquidaciones: Pick<Liquidacion, 'id' | 'numero' | 'fecha_emision' | 'vendedor_num_doc' | 'vendedor_nombre' | 'gravadas' | 'igv' | 'renta' | 'neto'>[]
}

export const liquidacionesKeys = {
  todo: ['liquidaciones'] as const,
  lista: ['liquidaciones', 'lista'] as const,
  opciones: ['liquidaciones', 'opciones'] as const,
  retenciones: (periodo: string) => ['liquidaciones', 'retenciones', periodo] as const,
  detalle: (id: number) => ['liquidaciones', 'detalle', id] as const,
}

export const liquidacionesApi = {
  listar: async (params: ListParams) => (await http.get<Paginated<Liquidacion>>('/compras/liquidaciones', { params })).data,
  opciones: async () => (await http.get<{ data: OpcionesLiquidacion }>('/compras/liquidaciones/opciones')).data.data,
  ver: async (id: number) => (await http.get<{ data: LiquidacionDetalle }>(`/compras/liquidaciones/${id}`)).data.data,
  crear: async (input: unknown, clave: string) =>
    (await http.post<{ data: LiquidacionDetalle }>('/compras/liquidaciones', input, { headers: { 'Idempotency-Key': clave } })).data.data,
  reintentar: async (id: number) => (await http.post<{ data: Liquidacion }>(`/compras/liquidaciones/${id}/reintentar`)).data.data,
  descartar: async (id: number) => (await http.post<{ data: Liquidacion }>(`/compras/liquidaciones/${id}/descartar`)).data.data,
  pagar: async (id: number, input: { metodo: string; referencia: string | null }, clave: string) =>
    (await http.post<{ data: Liquidacion }>(`/compras/liquidaciones/${id}/pagar`, input, { headers: { 'Idempotency-Key': clave } })).data.data,
  revertir: async (id: number, input: { causal: string; motivo: string }) =>
    (await http.post<{ data: Liquidacion }>(`/compras/liquidaciones/${id}/revertir`, input)).data.data,
  retenciones: async (periodo: string) =>
    (await http.get<{ data: RetencionesPeriodo }>('/compras/liquidaciones/retenciones', { params: { periodo } })).data.data,
  archivo: (id: number, archivo: 'pdf' | 'xml' | 'cdr') => pedirArchivo(`/compras/liquidaciones/${id}/${archivo}`),
}
