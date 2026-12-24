import { http } from '@/lib/http'
import type { EstadoCuenta, ListParams, Paginated, PlanSaas } from '@/types/api'

export const ESTADOS_CUENTA: Record<EstadoCuenta, string> = {
  trial: 'En prueba',
  activa: 'Activa',
  vencida: 'Vencida',
  suspendida: 'Suspendida',
}

export interface MiCuenta {
  nombre: string
  email: string
  estado: EstadoCuenta
  suscripcion: { ciclo: string; inicio: string; fin: string; monto: string; plan: PlanSaas } | null
  uso: { empresas: number; usuarios: number }
  empresas: EmpresaCuenta[]
}

export interface EmpresaCuenta {
  id: number
  ruc: string
  razon_social: string
  nombre_comercial: string | null
  entorno: 'beta' | 'production'
  estado: 'activa' | 'inactiva'
  integracion: 'sin_configurar' | 'verificada' | 'error'
  /** Lo que impide eliminarla; vacío = se puede eliminar. */
  movimientos: string[]
}

export interface CuentaAdmin {
  id: number
  nombre: string
  email: string
  estado: EstadoCuenta
  empresas_count: number
  usuarios_count: number
  propietario: { name: string; email: string } | null
  suscripcion: { plan_id: number; plan: string; ciclo: string; fin: string } | null
  /** Lo facturado menos lo pagado: positivo = debe. */
  saldo: string
}

export const MEDIOS_PAGO = [
  { value: 'transferencia', label: 'Transferencia' },
  { value: 'deposito', label: 'Depósito' },
  { value: 'yape', label: 'Yape' },
  { value: 'plin', label: 'Plin' },
  { value: 'tarjeta', label: 'Tarjeta' },
  { value: 'efectivo', label: 'Efectivo' },
  { value: 'otro', label: 'Otro' },
]

/** Ficha del cliente para el superadmin: sin datos comerciales. */
export interface FichaCuenta {
  id: number
  nombre: string
  email: string
  telefono: string | null
  estado: EstadoCuenta
  propietario: { name: string; email: string; dos_pasos: boolean } | null
  created_at: string | null
  saldo: string
  suscripcion: { id: number; plan_id: number; plan: string; ciclo: string; monto: string; inicio: string; fin: string } | null
  uso: { recurso: string; usado: number; maximo: number | null }[]
  modulos_fuera_del_plan: string[]
  empresas: { id: number; ruc: string; razon_social: string; nombre_comercial: string | null; estado: string; entorno: string; sucursales: number }[]
  usuarios: { id: number; name: string; email: string; estado: string; ultimo_acceso_at: string | null; es_propietario: boolean }[]
  suscripciones: { id: number; plan: string; ciclo: string; estado: string; monto: string; referencia: string | null; inicio: string; fin: string }[]
  pagos: {
    id: number
    suscripcion_id: number | null
    fecha: string
    monto: string
    medio: string
    referencia: string | null
    nota: string | null
    registrado_por: string | null
  }[]
}

export interface ModuloPlan {
  modulo: string
  label: string
}

export interface PlanAdmin extends PlanSaas {
  activo: boolean
  /** Módulos opcionales que incluye; null = todos. */
  modulos: string[] | null
  suscripciones_vigentes_count: number
}

export interface Tasa {
  id: number
  tipo: 'detraccion' | 'percepcion' | 'retencion'
  codigo: string
  descripcion: string
  porcentaje: string
  umbral: string | null
  activo: boolean
}

export interface Metricas {
  en_prueba: number
  de_pago: number
  vencidas: number
  suspendidas: number
  por_vencer_7_dias: number
  por_cobrar: string
}

export const saasKeys = {
  cuenta: ['mi-cuenta'] as const,
  plataforma: ['plataforma'] as const,
  metricas: ['plataforma', 'metricas'] as const,
  cuentas: ['plataforma', 'cuentas'] as const,
  ficha: (id: number) => ['plataforma', 'ficha', id] as const,
  modulos: ['plataforma', 'modulos'] as const,
  planes: ['plataforma', 'planes'] as const,
  tasas: ['plataforma', 'tasas'] as const,
}

export const cuentaApi = {
  obtener: async () => (await http.get<{ data: MiCuenta }>('/cuenta')).data.data,
  crearEmpresa: async (input: unknown) => (await http.post<{ data: { id: number } }>('/cuenta/empresas', input)).data.data,
  estadoEmpresa: async (id: number, activa: boolean) => {
    await http.patch(`/cuenta/empresas/${id}/estado`, { activa })
  },
  eliminarEmpresa: async (id: number, confirmacion: string) => {
    await http.delete(`/cuenta/empresas/${id}`, { data: { confirmacion } })
  },
}

const guardar = (ruta: string) => async (id: number | null, input: unknown) => {
  if (id) await http.put(`${ruta}/${id}`, input)
  else await http.post(ruta, input)
}

export const plataformaApi = {
  metricas: async () => (await http.get<{ data: Metricas }>('/admin/metricas')).data.data,
  cuentas: async (params: ListParams) => (await http.get<Paginated<CuentaAdmin>>('/admin/cuentas', { params })).data,
  suspender: async (id: number, suspendida: boolean) => {
    await http.patch(`/admin/cuentas/${id}/suspension`, { suspendida })
  },
  suscribir: async (id: number, input: unknown) => {
    await http.post(`/admin/cuentas/${id}/suscripcion`, input)
  },
  ficha: async (id: number) => (await http.get<{ data: FichaCuenta }>(`/admin/cuentas/${id}`)).data.data,
  actualizarCuenta: async (id: number, input: unknown) => {
    await http.put(`/admin/cuentas/${id}`, input)
  },
  vigencia: async (id: number, fin: string) => {
    await http.patch(`/admin/cuentas/${id}/vigencia`, { fin })
  },
  registrarPago: async (id: number, input: unknown, idempotencyKey: string) => {
    await http.post(`/admin/cuentas/${id}/pagos`, input, { headers: { 'Idempotency-Key': idempotencyKey } })
  },
  /** El propietario perdió el teléfono y los códigos: soporte le quita los dos pasos (con su propia contraseña). */
  quitarDosPasos: async (id: number, password: string) => {
    await http.post(`/admin/cuentas/${id}/dos-pasos/quitar`, { password })
  },
  eliminarPago: async (id: number, pago: number) => {
    await http.delete(`/admin/cuentas/${id}/pagos/${pago}`)
  },
  modulos: async () => (await http.get<{ data: ModuloPlan[] }>('/admin/modulos')).data.data,
  planes: async (params: ListParams) => (await http.get<Paginated<PlanAdmin>>('/admin/planes', { params })).data,
  guardarPlan: guardar('/admin/planes'),
  tasas: async (params: ListParams) => (await http.get<Paginated<Tasa>>('/admin/tasas', { params })).data,
  guardarTasa: guardar('/admin/tasas'),
}
