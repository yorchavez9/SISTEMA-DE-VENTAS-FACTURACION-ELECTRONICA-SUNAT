import { http } from '@/lib/http'
import type { ListParams, Paginated } from '@/types/api'

/** SUNAT Catálogo 06. */
export const TIPOS_DOC = [
  { value: '6', label: 'RUC' },
  { value: '1', label: 'DNI' },
  { value: '4', label: 'Carnet de extranjería' },
  { value: '7', label: 'Pasaporte' },
  { value: '0', label: 'Otro / sin documento' },
]

export interface Tercero {
  id: number
  tipo_doc: string
  num_doc: string
  razon_social: string
  nombre_comercial: string | null
  direccion: string | null
  ubigeo: string | null
  departamento: string | null
  provincia: string | null
  distrito: string | null
  email: string | null
  telefono: string | null
  es_cliente: boolean
  es_proveedor: boolean
  es_agente_retencion: boolean
  es_agente_percepcion: boolean
  es_buen_contribuyente: boolean
  limite_credito: string | null
  dias_credito: number
  estado_ruc: string | null
  condicion_ruc: string | null
  activo: boolean
}

export type DatosDocumento = Partial<
  Pick<
    Tercero,
    'razon_social' | 'nombre_comercial' | 'direccion' | 'ubigeo' | 'departamento' | 'provincia' | 'distrito' | 'estado_ruc' | 'condicion_ruc'
  >
>

export const tercerosKeys = { todo: ['terceros'] as const }

export const tercerosApi = {
  listar: async (params: ListParams) => (await http.get<Paginated<Tercero>>('/terceros', { params })).data,
  guardar: async (id: number | null, input: unknown) =>
    (await (id ? http.put<{ data: Tercero }>(`/terceros/${id}`, input) : http.post<{ data: Tercero }>('/terceros', input))).data.data,
  eliminar: async (id: number) => {
    await http.delete(`/terceros/${id}`)
  },
  consultar: async (tipo_doc: string, num_doc: string) =>
    (await http.get<{ data: DatosDocumento }>('/terceros/consulta-documento', { params: { tipo_doc, num_doc } })).data.data,
}
