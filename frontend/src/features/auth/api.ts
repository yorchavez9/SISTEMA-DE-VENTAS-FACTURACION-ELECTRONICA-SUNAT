import { csrf, http } from '@/lib/http'
import type { PlanSaas, Sesion } from '@/types/api'

export interface LoginInput {
  email: string
  password: string
  remember?: boolean
}

/** Con la verificación en dos pasos activa, la contraseña sola no abre la sesión: falta el código. */
export async function login(input: LoginInput): Promise<Sesion | { requiere_dos_pasos: true }> {
  await csrf()
  const { data } = await http.post<{ data: Sesion | { requiere_dos_pasos: true } }>('/auth/login', input)
  return data.data
}

export type CodigoDosPasos = { codigo: string } | { recuperacion: string }

export async function verificarDosPasos(input: CodigoDosPasos): Promise<Sesion> {
  const { data } = await http.post<{ data: Sesion }>('/auth/dos-pasos', input)
  return data.data
}

export const dosPasosApi = {
  estado: async () => (await http.get<{ data: { activo: boolean; codigos_restantes: number } }>('/auth/dos-pasos')).data.data,
  activar: async (password: string) => (await http.post<{ data: { qr: string; secreto: string } }>('/auth/dos-pasos/activar', { password })).data.data,
  confirmar: async (codigo: string) => (await http.post<{ data: { codigos: string[] } }>('/auth/dos-pasos/confirmar', { codigo })).data.data.codigos,
  codigos: async (password: string, codigo: string) =>
    (await http.post<{ data: { codigos: string[] } }>('/auth/dos-pasos/codigos', { password, codigo })).data.data.codigos,
  desactivar: async (password: string, codigo: string) => {
    await http.post('/auth/dos-pasos/desactivar', { password, codigo })
  },
}

/** Soporte: entrar como el propietario de una cuenta y volver. */
export async function impersonar(cuentaId: number): Promise<Sesion> {
  const { data } = await http.post<{ data: Sesion }>(`/admin/cuentas/${cuentaId}/impersonar`)
  return data.data
}

export async function terminarImpersonacion(): Promise<Sesion> {
  const { data } = await http.post<{ data: Sesion }>('/auth/impersonacion/terminar')
  return data.data
}

export async function logout(): Promise<void> {
  await http.post('/auth/logout')
}

export async function obtenerSesion(): Promise<Sesion | null> {
  try {
    const { data } = await http.get<{ data: Sesion }>('/auth/me')
    return data.data
  } catch (e: unknown) {
    const status = (e as { response?: { status?: number } }).response?.status
    if (status === 401 || status === 419) return null
    throw e
  }
}

export async function cambiarEmpresa(empresaId: number): Promise<Sesion> {
  const { data } = await http.post<{ data: Sesion }>('/auth/empresa-activa', { empresa_id: empresaId })
  return data.data
}

export interface RegistroInput {
  name: string
  email: string
  password: string
  ruc: string
  razon_social: string
  plan_id: number
}

export async function obtenerPlanes(): Promise<{ data: PlanSaas[]; dias_prueba: number }> {
  return (await http.get<{ data: PlanSaas[]; dias_prueba: number }>('/saas/planes')).data
}

export async function registrar(input: RegistroInput): Promise<Sesion> {
  await csrf()
  return (await http.post<{ data: Sesion }>('/saas/registro', input)).data.data
}

/** Primer arranque: ¿falta crear el superadmin? En producción se pide además el token del servidor. */
export async function estadoInstalacion(): Promise<{ requiere_superadmin: boolean; requiere_token: boolean }> {
  return (await http.get<{ data: { requiere_superadmin: boolean; requiere_token: boolean } }>('/instalacion')).data.data
}

export interface InstalacionInput {
  name: string
  email: string
  password: string
  password_confirmation: string
  token?: string
}

export async function instalarSuperadmin(input: InstalacionInput): Promise<Sesion> {
  await csrf()
  return (await http.post<{ data: Sesion }>('/instalacion/superadmin', input)).data.data
}

export async function olvidePassword(email: string): Promise<string> {
  await csrf()
  return (await http.post<{ message: string }>('/auth/olvide', { email })).data.message
}

export async function restablecerPassword(input: { token: string; email: string; password: string }): Promise<string> {
  await csrf()
  return (await http.post<{ message: string }>('/auth/restablecer', input)).data.message
}

export async function reenviarVerificacion(): Promise<string> {
  return (await http.post<{ message: string }>('/auth/reenviar-verificacion')).data.message
}
