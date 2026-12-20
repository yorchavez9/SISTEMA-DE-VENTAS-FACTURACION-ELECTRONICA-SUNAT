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
  integracion_estado: 'sin_configurar' | 'verificada' | 'error' | null
  roles: string[]
  permisos: string[]
}

export interface Sesion {
  user: { id: number; name: string; email: string; es_superadmin: boolean }
  cuenta: { id: number; uuid: string; nombre: string; estado: string; trial_hasta: string | null } | null
  empresas: EmpresaResumen[]
  empresa_activa: EmpresaActiva | null
}
