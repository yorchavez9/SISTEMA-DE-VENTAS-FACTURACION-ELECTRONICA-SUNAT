import { http } from '@/lib/http'
import { pedirArchivo } from '@/features/ventas/api'
import type { ListParams, Paginated } from '@/types/api'

export type EstadoLiquidacion = 'por_enviar' | 'enviado' | 'aceptado' | 'rechazado' | 'error' | 'descartado'

export const ESTADOS_LIQUIDACION: Record<EstadoLiquidacion, { titulo: string; variante: 'default' | 'secondary' | 'outline' | 'destructive' }> = {
  por_enviar: { titulo: 'Por enviar', variante: 'outline' },
  enviado: { titulo: 'Enviada', variante: 'secondary' },
  aceptado: { titulo: 'Aceptada', variante: 'default' },
  rechazado: { titulo: 'Rechazada', variante: 'destructive' },
  error: { titulo: 'Con error', variante: 'destructive' },
  descartado: { titulo: 'Descartada', variante: 'outline' },
}

export const enCursoLiquidacion = (l: Pick<Liquidacion, 'sunat_estado'>) => l.sunat_estado === 'por_enviar' || l.sunat_estado === 'enviado'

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
  items: { id: number; descripcion: string; unidad: string; cantidad: string; valor_unitario: string; valor: string; igv: string }[]
}

export interface OpcionesLiquidacion {
  puede_emitir: boolean
  series: { id: number; sucursal_id: number; serie: string }[]
  almacenes: { id: number; nombre: string; sucursal_id: number; direccion: string | null; ubigeo: string | null }[]
}

export const liquidacionesKeys = {
  todo: ['liquidaciones'] as const,
  lista: ['liquidaciones', 'lista'] as const,
  opciones: ['liquidaciones', 'opciones'] as const,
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
  archivo: (id: number, archivo: 'pdf' | 'xml' | 'cdr') => pedirArchivo(`/compras/liquidaciones/${id}/${archivo}`),
}
