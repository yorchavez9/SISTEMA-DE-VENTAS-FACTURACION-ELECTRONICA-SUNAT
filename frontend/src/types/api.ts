export interface Paginated<T> {
  data: T[]
  meta: {
    current_page: number
    last_page: number
    per_page: number
    total: number
    from: number | null
    to: number | null
  }
}

export interface ListParams {
  page?: number
  per_page?: number
  search?: string
  sort?: string
  [filtro: string]: string | number | undefined
}

export interface EmpresaResumen {
  id: number
  ruc: string
  razon_social: string
  nombre_comercial: string | null
}

export interface EmpresaActiva extends EmpresaResumen {
  entorno: 'beta' | 'production'
  /** Cambia con cada icono subido; null = sin icono propio. */
  icono_version: string | null
  integracion_estado: 'sin_configurar' | 'verificada' | 'error' | null
  roles: string[]
  permisos: string[]
}

export type EstadoCuenta = 'trial' | 'activa' | 'vencida' | 'suspendida'

/** Límite null = sin límite. */
export interface PlanSaas {
  id: number
  nombre: string
  descripcion: string | null
  precio_mensual: string
  precio_anual: string
  max_empresas: number | null
  max_usuarios: number | null
  max_sucursales: number | null
  max_comprobantes_mes: number | null
}

export interface Sesion {
  user: { id: number; name: string; email: string; es_superadmin: boolean; es_propietario: boolean; correo_verificado: boolean; dos_pasos: boolean }
  /** Nombre del superadmin de soporte que está dentro de esta cuenta, o null. */
  impersonador: string | null
  cuenta: { id: number; uuid: string; nombre: string; estado: EstadoCuenta; vence: string | null } | null
  empresas: EmpresaResumen[]
  empresa_activa: EmpresaActiva | null
}
