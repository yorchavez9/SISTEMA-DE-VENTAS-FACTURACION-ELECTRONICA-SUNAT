import { http } from '@/lib/http'
import type { ListParams, Paginated } from '@/types/api'
import type { Nombrado } from '@/features/catalogo/api'

export interface Almacen extends Nombrado {
  es_principal: boolean
  activo: boolean
  /** El usuario puede operar desde él (se le limitan los almacenes en Usuarios). */
  permitido: boolean
  sucursal: Nombrado
}

/** Los costos no llegan si el usuario no puede verlos; null = todavía sin costo conocido. */
export interface StockProducto {
  id: number
  sku: string
  codigo_barras: string | null
  nombre: string
  unidad: string
  stock_minimo: string
  activo: boolean
  total: string
  stocks: { almacen_id: number; cantidad: string; costo_promedio?: string | null }[]
}

export interface Movimiento {
  id: number
  almacen_id: number
  producto_id: number
  tipo: 'entrada' | 'salida'
  motivo: string
  cantidad: string
  costo_unitario?: string | null
  costo_total?: string | null
  saldo_cantidad: string
  saldo_costo_promedio?: string | null
  created_at: string
  usuario?: { id: number; name: string } | null
  documento?: { numero: number | string; observacion: string | null } | null
  producto?: { id: number; sku: string; nombre: string; unidad: string }
}

export type TipoOperacion = 'inicial' | 'entrada' | 'salida' | 'conteo' | 'transferencia'

export interface Operacion {
  id: number
  numero: number
  tipo: TipoOperacion
  observacion: string | null
  created_at: string
  almacen: Nombrado
  destino: Nombrado | null
  usuario: { id: number; name: string } | null
  movimientos?: Movimiento[]
}

export const TIPOS: Record<TipoOperacion, { titulo: string; permiso: string; ayuda: string }> = {
  entrada: { titulo: 'Entrada', permiso: 'inventario.ajustar', ayuda: 'Suma stock: donación recibida, sobrante, etc.' },
  salida: { titulo: 'Salida', permiso: 'inventario.ajustar', ayuda: 'Resta stock: merma, pérdida, consumo propio, etc.' },
  transferencia: { titulo: 'Transferencia', permiso: 'inventario.transferir', ayuda: 'Mueve stock entre almacenes al instante.' },
  conteo: { titulo: 'Conteo físico', permiso: 'inventario.inventario_fisico', ayuda: 'Escriba lo que contó: el sistema registra la diferencia.' },
  inicial: { titulo: 'Stock inicial', permiso: 'inventario.ajustar', ayuda: 'Solo para productos sin movimientos en el almacén.' },
}

/** Motivos del kardex que no son operaciones de inventario. */
export const MOTIVOS: Record<string, string> = {
  venta: 'Venta',
  correccion_venta: 'Corrección de venta',
  anulacion_venta: 'Anulación de venta',
  nota_credito: 'Devolución por nota de crédito',
  compra: 'Compra',
  anulacion_compra: 'Anulación de compra',
}

export const inventarioKeys = {
  todo: ['inventario'] as const,
  almacenes: ['inventario', 'almacenes'] as const,
  stocks: ['inventario', 'stocks'] as const,
  kardex: ['inventario', 'kardex'] as const,
  operaciones: ['inventario', 'operaciones'] as const,
}

export const inventarioApi = {
  almacenes: async () => (await http.get<{ data: Almacen[] }>('/inventario/almacenes')).data.data,
  stocks: async (params: ListParams) => (await http.get<Paginated<StockProducto> & { valor_total?: number }>('/inventario/stocks', { params })).data,
  kardex: async (params: ListParams) => (await http.get<Paginated<Movimiento>>('/inventario/kardex', { params })).data,
  operaciones: async (params: ListParams) => (await http.get<Paginated<Operacion>>('/inventario/operaciones', { params })).data,
  operacion: async (id: number) => (await http.get<{ data: Operacion }>(`/inventario/operaciones/${id}`)).data.data,
  registrar: async (input: unknown, clave: string) =>
    (await http.post<{ data: Operacion }>('/inventario/operaciones', input, { headers: { 'Idempotency-Key': clave } })).data.data,
}

/** Stock del producto en un almacén; 0 si nunca tuvo. */
export const stockEn = (p: Pick<StockProducto, 'stocks'>, almacenId: number) => p.stocks.find((s) => s.almacen_id === almacenId)?.cantidad ?? '0'
