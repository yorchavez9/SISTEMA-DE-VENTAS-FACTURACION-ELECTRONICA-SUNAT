import { http } from '@/lib/http'
import type { ListParams, Paginated } from '@/types/api'

export interface Sucursal {
  id: number
  nombre: string
  cod_local: string
  direccion: string
  ubigeo: string
  telefono: string | null
  email: string | null
  es_principal: boolean
  activo: boolean
  api_sucursal_id: number | null
  api_error: string | null
}

type SucursalRef = Pick<Sucursal, 'id' | 'nombre' | 'cod_local'>

export interface Almacen {
  id: number
  sucursal_id: number
  sucursal: SucursalRef
  nombre: string
  es_principal: boolean
  activo: boolean
}

export interface Caja {
  id: number
  sucursal_id: number
  sucursal: SucursalRef
  nombre: string
  activo: boolean
}

export interface Serie {
  id: number
  sucursal: SucursalRef
  tipo_comprobante: string
  serie: string
  correlativo_actual: number
  activo: boolean
  api_serie_id: number | null
  api_error: string | null
}

export const TIPOS_SERIE = [
  { value: '01', label: 'Factura', prefijo: 'F' },
  { value: '03', label: 'Boleta de venta', prefijo: 'B' },
  { value: '07', label: 'Nota de crédito', prefijo: 'F o B' },
  { value: '08', label: 'Nota de débito', prefijo: 'F o B' },
  { value: '09', label: 'Guía de remisión remitente', prefijo: 'T' },
  { value: '31', label: 'Guía de remisión transportista', prefijo: 'V' },
  { value: '20', label: 'Retención', prefijo: 'R' },
  { value: '40', label: 'Percepción', prefijo: 'P' },
  { value: '04', label: 'Liquidación de compra', prefijo: 'L' },
]

function recurso<T>(ruta: string) {
  return {
    listar: async (params: ListParams) => (await http.get<Paginated<T>>(ruta, { params })).data,
    guardar: async (id: number | null, input: unknown) =>
      (id ? await http.put<{ data: T }>(`${ruta}/${id}`, input) : await http.post<{ data: T }>(ruta, input)).data.data,
    eliminar: async (id: number) => {
      await http.delete(`${ruta}/${id}`)
    },
  }
}

export const sucursalesApi = recurso<Sucursal>('/sucursales')
export const almacenesApi = recurso<Almacen>('/almacenes')
export const cajasApi = recurso<Caja>('/cajas')
export const seriesApi = {
  ...recurso<Serie>('/series'),
  porDefecto: async (sucursal_id: number) => (await http.post<{ data: Serie[] }>('/series/por-defecto', { sucursal_id })).data.data,
  cambiarEstado: async (id: number, activo: boolean) => {
    await http.patch(`/series/${id}/estado`, { activo })
  },
  sincronizar: async () => (await http.post<{ message: string; data: { errores: number } }>('/series/sincronizar')).data,
}

/** Todas comparten prefijo: cambiar una sucursal refresca almacenes, cajas y series. */
export const organizacionKeys = {
  todo: ['organizacion'] as const,
  sucursales: ['organizacion', 'sucursales'] as const,
  almacenes: ['organizacion', 'almacenes'] as const,
  cajas: ['organizacion', 'cajas'] as const,
  series: ['organizacion', 'series'] as const,
}
