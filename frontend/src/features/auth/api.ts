import { csrf, http } from '@/lib/http'
import type { PlanSaas, Sesion } from '@/types/api'

export interface LoginInput {
  email: string
  password: string
  remember?: boolean
}

export async function login(input: LoginInput): Promise<Sesion> {
  await csrf()
  const { data } = await http.post<{ data: Sesion }>('/auth/login', input)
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
