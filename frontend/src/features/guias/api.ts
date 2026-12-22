import { http } from '@/lib/http'
import { pedirArchivo } from '@/features/ventas/api'
import type { ListParams, Paginated } from '@/types/api'

const conClave = (clave: string) => ({ headers: { 'Idempotency-Key': clave } })

export const VENTA = '01'
export const ENTRE_ESTABLECIMIENTOS = '04'
export const MOTIVOS: Record<string, string> = {
  [VENTA]: 'Venta',
  [ENTRE_ESTABLECIMIENTOS]: 'Entre establecimientos propios',
}
export const PUBLICO = '01'
export const PRIVADO = '02'

export type EstadoGuia = 'por_enviar' | 'enviado' | 'aceptado' | 'rechazado' | 'error' | 'descartado'

export const ESTADOS_GUIA: Record<
  EstadoGuia,
  {
    titulo: string
    variante: 'default' | 'secondary' | 'outline' | 'destructive'
  }
> = {
  por_enviar: { titulo: 'Por enviar', variante: 'outline' },
  enviado: { titulo: 'Enviada', variante: 'secondary' },
  aceptado: { titulo: 'Aceptada', variante: 'default' },
  rechazado: { titulo: 'Rechazada', variante: 'destructive' },
  error: { titulo: 'Con error', variante: 'destructive' },
  descartado: { titulo: 'Descartada', variante: 'outline' },
}

export const enCursoGuia = (g: Pick<Guia, 'sunat_estado'>) => g.sunat_estado === 'por_enviar' || g.sunat_estado === 'enviado'

export interface Conductor {
  tipo_doc: string
  num_doc: string
  nombres: string
  apellidos: string
  licencia: string
}

export interface Guia {
  id: number
  numero: string
  serie: string
  correlativo: number | null
  fecha_emision: string
  fecha_traslado: string
  cod_traslado: string
  mod_traslado: string
  vehiculo_m1l: boolean
  destinatario_tipo_doc: string
  destinatario_num_doc: string
  destinatario_nombre: string
  partida_direccion: string
  partida_ubigeo: string
  llegada_direccion: string
  llegada_ubigeo: string
  peso_total: string
  und_peso_total: string
  num_bultos: number | null
  transportista: {
    num_doc: string
    razon_social: string
    nro_mtc?: string
  } | null
  vehiculo: { placa: string; secundarias?: string[] } | null
  conductores: Conductor[] | null
  sunat_estado: EstadoGuia
  sunat_codigo: string | null
  sunat_mensaje: string | null
  envio_error: string | null
  api_id: number | null
  enviado_at: string | null
  comprobante: { id: number; numero: string } | null
  operacion?: { id: number; numero: number } | null
  almacen: { id: number; nombre: string }
}

export interface GuiaDetalle extends Guia {
  serie_id: number
  tercero_id: number | null
  comprobante_id: number | null
  en_factura: boolean
  operacion_id: number | null
  almacen_id: number
  llegada_almacen_id: number | null
  items: {
    id: number
    producto_id: number
    codigo: string
    descripcion: string
    unidad: string
    cantidad: string
  }[]
  llegada_almacen: { id: number; nombre: string } | null
  usuario: { id: number; name: string } | null
}

export interface SucursalGuia {
  id: number
  nombre: string
  direccion: string | null
  ubigeo: string | null
  cod_local: string | null
}

export interface OpcionesGuia {
  puede_emitir: boolean
  gre_configurado: boolean
  empresa: { ruc: string; razon_social: string }
  series: { id: number; sucursal_id: number; serie: string }[]
  almacenes: {
    id: number
    sucursal_id: number
    nombre: string
    sucursal: SucursalGuia
    /** La guía puede salir de él; la llegada puede ser cualquiera. */
    permitido: boolean
  }[]
}

export interface VentaParaGuia {
  id: number
  numero: string
  almacen_id: number
  tercero: {
    id: number
    tipo_doc: string
    num_doc: string
    razon_social: string
    direccion: string | null
    ubigeo: string | null
  } | null
  items: {
    producto_id: number
    codigo: string
    descripcion: string
    unidad: string
    pendiente: string
  }[]
}

export interface TransferenciaParaGuia {
  id: number
  numero: number
  almacen_id: number
  almacen_destino_id: number
  items: VentaParaGuia['items']
}

export interface GuiaInput {
  serie_id: number
  cod_traslado: string
  mod_traslado: string
  fecha_traslado: string
  comprobante_id?: number | null
  operacion_id?: number | null
  tercero_id?: number | null
  almacen_id: number
  llegada_almacen_id?: number | null
  llegada_ubigeo?: string | null
  llegada_direccion?: string | null
  peso_total: string
  und_peso_total: string
  num_bultos?: number | null
  transportista?: {
    num_doc: string
    razon_social: string
    nro_mtc?: string
  } | null
  vehiculo_m1l: boolean
  vehiculo?: { placa: string; secundarias: string[] } | null
  conductores?: Conductor[]
  items: { producto_id: number; cantidad: string }[]
}

export const guiasKeys = {
  todo: ['guias'] as const,
  lista: ['guias', 'lista'] as const,
  opciones: ['guias', 'opciones'] as const,
  detalle: (id: number) => ['guias', 'detalle', id] as const,
  venta: (id: number) => ['guias', 'venta', id] as const,
  transferencia: (id: number) => ['guias', 'transferencia', id] as const,
}

export const guiasApi = {
  listar: async (params: ListParams) => (await http.get<Paginated<Guia>>('/guias', { params })).data,
  opciones: async () => (await http.get<{ data: OpcionesGuia }>('/guias/opciones')).data.data,
  venta: async (id: number) => (await http.get<{ data: VentaParaGuia }>(`/guias/venta/${id}`)).data.data,
  transferencia: async (id: number) => (await http.get<{ data: TransferenciaParaGuia }>(`/guias/transferencia/${id}`)).data.data,
  ver: async (id: number) => (await http.get<{ data: GuiaDetalle }>(`/guias/${id}`)).data.data,
  crear: async (input: GuiaInput, clave: string) => (await http.post<{ data: GuiaDetalle }>('/guias', input, conClave(clave))).data.data,
  corregir: async (id: number, input: GuiaInput) => (await http.put<{ data: GuiaDetalle }>(`/guias/${id}`, input)).data.data,
  reintentar: async (id: number) => (await http.post<{ data: Guia }>(`/guias/${id}/reintentar`)).data.data,
  descartar: async (id: number) => (await http.post<{ data: Guia }>(`/guias/${id}/descartar`)).data.data,
  archivo: (id: number, archivo: 'pdf' | 'xml' | 'cdr') => pedirArchivo(`/guias/${id}/${archivo}`),
}
