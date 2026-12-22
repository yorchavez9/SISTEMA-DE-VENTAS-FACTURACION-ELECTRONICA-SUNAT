import { http } from '@/lib/http'

export const AGRUPACIONES = {
  dia: 'Por día',
  mes: 'Por mes',
  producto: 'Por producto',
  cliente: 'Por cliente',
  vendedor: 'Por vendedor',
  sucursal: 'Por sucursal',
  comprobante: 'Por comprobante',
} as const

export type Agrupacion = keyof typeof AGRUPACIONES

export interface FiltrosVentas {
  desde: string
  hasta: string
  agrupar: Agrupacion
  sucursal_id?: number
}

export interface FilaVentas {
  clave: string | number | null
  nombre: string | null
  documentos: number
  base: string
  igv: string
  total: string
  /** Solo con permiso para ver costos */
  costo?: string
  utilidad?: string
  /** Algún producto salió sin costo conocido: la utilidad está sobrestimada */
  sin_costo?: boolean
  codigo?: string
  unidad?: string
  cantidad?: string
  tipo?: string
  fecha?: string
  cliente?: string
}

export interface ReporteVentas {
  filas: FilaVentas[]
  truncado: boolean
  totales: Omit<FilaVentas, 'clave' | 'nombre'>
  con_costos: boolean
  sucursales: { id: number; nombre: string }[]
}

/** Lo que requiere acción, según los permisos del usuario. */
export interface Alerta {
  clave: 'sunat_observados' | 'sunat_en_proceso' | 'cobrar_vencido' | 'pagar_vencido' | 'stock_bajo'
  nivel: 'critica' | 'aviso'
  cantidad?: number
  monto?: string
  ruta: string
}

export interface FiltrosDashboard {
  desde: string
  hasta: string
  sucursal_id?: number
  tipo?: '01' | '03' | 'NV'
  moneda?: 'PEN' | 'USD'
}

type Monto = { total: string; documentos: number }
type TotalesVentas = Monto & { base: string; costo?: string; utilidad?: string; sin_costo?: boolean; ticket: string }

/** Indicadores del periodo; montos en soles. Los bloques en null no están permitidos al usuario. */
export interface Dashboard {
  alcance: 'empresa' | 'propias'
  /** Sin permiso de costos no llegan costo, utilidad ni sin_costo. */
  con_costos: boolean
  periodo: { desde: string; hasta: string; anterior_desde: string; anterior_hasta: string }
  actualizado: string
  sucursales: { id: number; nombre: string }[]
  ventas: { actual: TotalesVentas; anterior: TotalesVentas }
  acumulados: Record<'hoy' | 'semana' | 'mes' | 'anio', Monto & { anterior: string }>
  serie: { granularidad: 'dia' | 'mes'; puntos: { clave: string; ventas: string; compras?: string }[] }
  por_tipo: { tipo: string; documentos: number; total: string }[]
  top_productos: { clave: number; nombre: string; cantidad: string; unidad: string; total: string; utilidad?: string }[]
  top_clientes: { clave: string; nombre: string; documentos: number; total: string }[]
  categorias: { nombre: string; cantidad: string; total: string }[]
  por_sucursal: { clave: number; nombre: string; documentos: number; total: string }[] | null
  metodos: { metodo: string; total: string }[]
  compras: { actual: Monto; anterior: Monto } | null
  sunat: { aceptados: number; en_proceso: number; observados: number; anulados: number; por_atender: number } | null
  por_cobrar: { total: string; vencido: string; documentos: number } | null
  por_pagar: { total: string; vencido: string; documentos: number } | null
  stock_bajo: { cantidad: number; productos: { id: number; sku: string; nombre: string; unidad: string; stock: string; stock_minimo: string }[] } | null
  recientes: { id: number; numero: string; tipo_comprobante: string; cliente_nombre: string; total: string; moneda: 'PEN' | 'USD'; estado: string; sunat_estado: string; creado: string }[] | null
}

export const AGRUPACIONES_COMPRAS = { dia: 'Por día', mes: 'Por mes', proveedor: 'Por proveedor', producto: 'Por producto', comprobante: 'Por comprobante' } as const
export const AGRUPACIONES_INVENTARIO = { producto: 'Por producto', almacen: 'Por almacén', categoria: 'Por categoría' } as const

export interface FiltrosCompras {
  desde: string
  hasta: string
  agrupar: keyof typeof AGRUPACIONES_COMPRAS
  sucursal_id?: number
}

export const AGRUPACIONES_CAJA = { turno: 'Por turno', metodo: 'Por método de pago', dia: 'Por día' } as const

export interface FiltrosCaja {
  desde: string
  hasta: string
  agrupar: keyof typeof AGRUPACIONES_CAJA
  sucursal_id?: number
}

export interface FiltrosInventario {
  fecha: string
  agrupar: keyof typeof AGRUPACIONES_INVENTARIO
  almacen_id?: number
}

export type Fila = Record<string, string | number | boolean | null>

type Opciones = { id: number; nombre: string }[]

export interface Reporte {
  filas: Fila[]
  truncado: boolean
  totales: Fila
  sucursales?: Opciones
  almacenes?: Opciones
}

export const reportesKeys = {
  dashboard: (f: FiltrosDashboard) => ['dashboard', f] as const,
  alertas: ['alertas'] as const,
  ventas: (f: FiltrosVentas) => ['reportes', 'ventas', f] as const,
  compras: (f: FiltrosCompras) => ['reportes', 'compras', f] as const,
  inventario: (f: FiltrosInventario) => ['reportes', 'inventario', f] as const,
  caja: (f: FiltrosCaja) => ['reportes', 'caja', f] as const,
}

export const reportesApi = {
  alertas: async () => (await http.get<{ data: Alerta[] }>('/alertas')).data.data,
  dashboard: async (f: FiltrosDashboard) => (await http.get<{ data: Dashboard }>('/dashboard', { params: f })).data.data,
  ventas: async (f: FiltrosVentas) => (await http.get<{ data: ReporteVentas }>('/reportes/ventas', { params: f })).data.data,
  compras: async (f: FiltrosCompras) => (await http.get<{ data: Reporte }>('/reportes/compras', { params: f })).data.data,
  comprasExcel: async (f: FiltrosCompras) => (await http.get<Blob>('/reportes/compras/excel', { params: f, responseType: 'blob' })).data,
  inventario: async (f: FiltrosInventario) => (await http.get<{ data: Reporte }>('/reportes/inventario', { params: f })).data.data,
  inventarioExcel: async (f: FiltrosInventario) => (await http.get<Blob>('/reportes/inventario/excel', { params: f, responseType: 'blob' })).data,
  caja: async (f: FiltrosCaja) => (await http.get<{ data: Reporte }>('/reportes/caja', { params: f })).data.data,
  cajaExcel: async (f: FiltrosCaja) => (await http.get<Blob>('/reportes/caja/excel', { params: f, responseType: 'blob' })).data,
  ventasExcel: async (f: FiltrosVentas) => (await http.get<Blob>('/reportes/ventas/excel', { params: f, responseType: 'blob' })).data,
}
