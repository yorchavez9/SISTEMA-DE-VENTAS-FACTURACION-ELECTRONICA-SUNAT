import { csrf, http } from '@/lib/http'
import type { Sesion } from '@/types/api'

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
