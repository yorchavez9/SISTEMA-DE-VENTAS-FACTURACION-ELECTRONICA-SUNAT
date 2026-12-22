import { http } from '@/lib/http'
import type { ListParams, Paginated } from '@/types/api'
import type { Opcion } from '@/components/shared/Campos'

export interface Nombrado {
  id: number
  nombre: string
}

export interface Clasificacion extends Nombrado {
  productos_count: number
}

export type RecursoClasificacion = 'categorias' | 'marcas' | 'listas-precio'

export interface Producto {
  id: number
  tipo: 'bien' | 'servicio'
  sku: string
  codigo_barras: string | null
  nombre: string
  categoria_id: number | null
  marca_id: number | null
  categoria: Nombrado | null
  marca: Nombrado | null
  unidad: string
  cod_producto_sunat: string | null
  tip_afe_igv: string
  tip_sis_isc: string | null
  porcentaje_isc: string | null
  afecto_icbper: boolean
  detraccion_tasa_id: number | null
  sujeto_percepcion: boolean
  precio_venta: string
  /** Ausente si el usuario no puede ver costos. */
  precio_compra?: string | null
  stock_minimo: string
  activo: boolean
  precios: { lista_precio_id: number; cantidad_minima: string; precio: string }[]
  /** URL firmada de la foto, o null. */
  imagen_url: string | null
}

export interface OpcionesProducto {
  unidades: Opcion[]
  afectaciones: Opcion[]
  sistemas_isc: Opcion[]
  categorias: Nombrado[]
  marcas: Nombrado[]
  listas_precio: Nombrado[]
  detracciones: { id: number; codigo: string; descripcion: string; porcentaje: string; activo: boolean }[]
}

export interface ProductoSunat {
  codigo: string
  descripcion: string
}

/** Todo bajo una clave: cambiar una categoría también refresca productos y opciones. */
export const catalogoKeys = {
  todo: ['catalogo'] as const,
  productos: ['catalogo', 'productos'] as const,
  opciones: ['catalogo', 'opciones'] as const,
  clasificacion: (r: RecursoClasificacion) => ['catalogo', r] as const,
}

const guardar = async (ruta: string, id: number | null, input: unknown) => {
  if (id) await http.put(`/${ruta}/${id}`, input)
  else await http.post(`/${ruta}`, input)
}

export const catalogoApi = {
  productos: async (params: ListParams) => (await http.get<Paginated<Producto>>('/productos', { params })).data,
  opciones: async () => (await http.get<{ data: OpcionesProducto }>('/productos/opciones')).data.data,
  clasificacion: (recurso: RecursoClasificacion) => async (params: ListParams) =>
    (await http.get<Paginated<Clasificacion>>(`/${recurso}`, { params })).data,
  buscarSunat: async (q: string) =>
    (await http.get<{ data: ProductoSunat[]; total: number }>('/catalogos/producto-sunat', { params: { q } })).data,
  productoSunat: async (codigo: string) => (await http.get<{ data: ProductoSunat }>(`/catalogos/producto-sunat/${codigo}`)).data.data,
  guardar,
  eliminar: async (ruta: string, id: number) => {
    await http.delete(`/${ruta}/${id}`)
  },
}

export const imagenesApi = {
  subir: async (id: number, imagen: File) => {
    const datos = new FormData()
    datos.append('imagen', imagen)
    return (await http.post<{ data: Producto }>(`/productos/${id}/imagen`, datos)).data.data
  },
  quitar: async (id: number) => (await http.delete<{ data: Producto }>(`/productos/${id}/imagen`)).data.data,
}
