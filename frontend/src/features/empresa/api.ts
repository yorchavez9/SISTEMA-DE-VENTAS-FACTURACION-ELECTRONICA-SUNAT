import { http } from '@/lib/http'

export interface Empresa {
  id: number
  ruc: string
  razon_social: string
  nombre_comercial: string | null
  direccion: string | null
  ubigeo: string | null
  departamento: string | null
  provincia: string | null
  distrito: string | null
  telefono: string | null
  email: string | null
  /** Hasta 5; el primero es el principal (telefono / email). */
  telefonos: string[] | null
  emails: string[] | null
  mensaje_agradecimiento: string | null
  mensaje_promocional: string | null
  /** Se imprimen en los comprobantes que genera la API. */
  cuentas_en_comprobantes: CuentaEnComprobante[] | null
  billeteras_digitales: BilleteraDigital[] | null
  es_agente_retencion: boolean
  es_agente_percepcion: boolean
  cuenta_detracciones: string | null
  boleta_envio_default: 'individual' | 'resumen'
  envio_diferido: boolean
  tiene_logo: boolean
  tiene_icono: boolean
}

export interface CuentaEnComprobante {
  banco: string
  tipo_cuenta: string
  moneda: 'PEN' | 'USD'
  numero: string
  cci?: string
  titular?: string
}

export interface BilleteraDigital {
  tipo: 'yape' | 'plin' | 'tunki' | 'otro'
  numero: string
  titular?: string
}

/** Lo que la API tiene de la empresa y el sistema no guarda. De las claves, solo si están cargadas. */
export interface PerfilApi {
  sol_user: string | null
  tiene_sol_pass: boolean
  tiene_client_secret: boolean
  tiene_certificado: boolean
  webhook_url: string | null
  documentos_este_mes: number | null
  max_documentos_mes: number | null
}

/** null = la API de facturación todavía no está conectada. */
export type Sincronizacion = { ok: boolean; mensaje: string | null } | null

export interface EmpresaRespuesta {
  data: Empresa
  sincronizacion: Sincronizacion
}

export interface Integracion {
  estado: 'sin_configurar' | 'verificada' | 'error'
  api_base_url: string | null
  api_key: string | null
  verificada_at: string | null
  ultimo_error: string | null
  sol_configurado: boolean
  certificado_configurado: boolean
  cert_vence_at: string | null
  gre_configurado: boolean
  plan_api: string | null
  uso_api: Record<string, unknown> | null
  uso_api_at: string | null
  tasa_igv_vigente: number | null
  entorno: 'beta' | 'production'
  tax_regime: 'general' | 'rer' | 'mype' | 'rus'
  nrus_categoria: '1' | '2' | null
  igv_rate_override: number | null
}

export interface Credenciales {
  api_key: string
  api_secret: string
}

export interface IntegracionRespuesta {
  data: Integracion
  credenciales?: Credenciales
  conexion?: { ok: boolean; mensaje: string }
  sunat?: { disponible?: boolean } | null
}

export interface ConsultaToken {
  configurado: boolean
  aviso: string | null
}

export const empresaKeys = {
  perfilApi: ['empresa', 'perfil-api'] as const,
  consultaToken: ['consulta-token'] as const,
  empresa: ['empresa'] as const,
  tiposCambio: ['tipos-cambio'] as const,
  integracion: ['integracion'] as const,
  suscripcion: ['integracion', 'suscripcion'] as const,
}

interface Contador {
  current?: number
  limit?: number
  unlimited?: boolean
}

/** Plan contratado con la API (GET /suscripcion y /suscripcion/pagos). Solo lectura. */
export interface SuscripcionApi {
  suscripcion: {
    plan?: { slug: string; nombre: string }
    estado?: string
    ciclo_facturacion?: string
    fin_prueba?: string | null
    fin_periodo_actual?: string | null
    cancelado_en?: string | null
  } | null
  uso: { usage?: Record<string, Contador>; features?: string[]; next_upgrade?: { slug: string; price: number } | null } | null
  /** null si la API no respondió el historial. */
  pagos: Record<string, unknown>[] | null
}

function formData(campos: Record<string, unknown>): FormData {
  const fd = new FormData()
  for (const [k, v] of Object.entries(campos)) {
    if (v instanceof File) fd.append(k, v)
    else if (v !== undefined && v !== null && v !== '') fd.append(k, String(v))
  }
  return fd
}

const BASE = '/empresa/integracion'

export interface TipoCambio {
  id: number
  fecha: string
  venta: string
  usuario: { id: number; name: string } | null
}

export const empresaApi = {
  tiposCambio: async () => (await http.get<{ data: TipoCambio[] }>('/empresa/tipos-cambio')).data.data,
  guardarTipoCambio: async (input: { fecha: string; venta: string }) => (await http.post<{ data: TipoCambio }>('/empresa/tipos-cambio', input)).data.data,
  obtener: async () => (await http.get<EmpresaRespuesta>('/empresa')).data.data,
  actualizar: async (input: unknown) => (await http.put<EmpresaRespuesta>('/empresa', input)).data,
  datosPago: async (input: unknown) => (await http.put<EmpresaRespuesta>('/empresa/datos-pago', input)).data,
  subirLogo: async (logo: File) => (await http.post<EmpresaRespuesta>('/empresa/logo', formData({ logo }))).data,
  logo: async () => (await http.get<Blob>('/empresa/logo', { responseType: 'blob' })).data,
  subirIcono: async (icono: File) => (await http.post<EmpresaRespuesta>('/empresa/icono', formData({ icono }))).data,
  icono: async () => (await http.get<Blob>('/empresa/icono', { responseType: 'blob' })).data,
  eliminarIcono: async () => (await http.delete<EmpresaRespuesta>('/empresa/icono')).data,

  consultaToken: async () => (await http.get<{ data: ConsultaToken }>('/empresa/consulta-token')).data.data,
  guardarConsultaToken: async (token: string) => (await http.put<{ data: ConsultaToken }>('/empresa/consulta-token', { token })).data.data,
  quitarConsultaToken: async () => (await http.delete<{ data: ConsultaToken }>('/empresa/consulta-token')).data.data,

  integracion: async () => (await http.get<IntegracionRespuesta>(BASE)).data.data,
  conectar: async (input: unknown) => (await http.put<IntegracionRespuesta>(BASE, input)).data,
  probar: async () => (await http.post<IntegracionRespuesta>(`${BASE}/probar`)).data,
  suscripcion: async () => (await http.get<{ data: SuscripcionApi }>(`${BASE}/suscripcion`)).data.data,
  registrar: async (input: Record<string, unknown>) => (await http.post<IntegracionRespuesta>(`${BASE}/registrar`, formData(input))).data,
  sunat: async (input: unknown) => (await http.put<IntegracionRespuesta>(`${BASE}/sunat`, input)).data,
  regimen: async (input: unknown) => (await http.put<IntegracionRespuesta>(`${BASE}/regimen`, input)).data,
  sol: async (input: unknown) => (await http.put<IntegracionRespuesta>(`${BASE}/sol`, input)).data,
  webhook: async (url_webhook: string) => (await http.put<IntegracionRespuesta>(`${BASE}/webhook`, { url_webhook })).data,
  perfilApi: async () => (await http.get<{ data: PerfilApi }>(`${BASE}/perfil-api`)).data.data,
  certificado: async (input: Record<string, unknown>) => (await http.post<IntegracionRespuesta>(`${BASE}/certificado`, formData(input))).data,
  regenerar: async () => (await http.post<IntegracionRespuesta>(`${BASE}/credenciales/regenerar`)).data,
  solicitarRecuperacion: async (api_base_url: string) =>
    (await http.post<{ message: string }>(`${BASE}/credenciales/recuperar`, { api_base_url })).data,
  verificarRecuperacion: async (input: unknown) =>
    (await http.post<IntegracionRespuesta>(`${BASE}/credenciales/recuperar/verificar`, input)).data,
}
