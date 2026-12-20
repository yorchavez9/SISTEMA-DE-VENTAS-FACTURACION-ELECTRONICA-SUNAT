import axios, { AxiosError } from 'axios'

/**
 * Cliente de la API interna. Sanctum SPA: cookies de sesión + XSRF (mismo origen vía proxy de Vite).
 * La empresa activa viaja en la cabecera X-Empresa-Id.
 */
export const http = axios.create({
  baseURL: '/api',
  withCredentials: true,
  withXSRFToken: true,
  headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
})

let empresaActivaId: number | null = null
let onNoAutenticado: (() => void) | null = null

export function setEmpresaActivaId(id: number | null) {
  empresaActivaId = id
}

export function setOnNoAutenticado(handler: () => void) {
  onNoAutenticado = handler
}

http.interceptors.request.use((config) => {
  if (empresaActivaId) config.headers.set('X-Empresa-Id', String(empresaActivaId))
  return config
})

http.interceptors.response.use(
  (r) => r,
  (error: AxiosError) => {
    const status = error.response?.status
    const url = error.config?.url ?? ''
    if ((status === 401 || status === 419) && !url.startsWith('/auth/login')) onNoAutenticado?.()
    return Promise.reject(error)
  },
)

export async function csrf() {
  await axios.get('/sanctum/csrf-cookie', { withCredentials: true })
}

/** UUID para la cabecera Idempotency-Key (un valor por intento de operación). */
export function nuevaIdempotencyKey(): string {
  return crypto.randomUUID()
}
