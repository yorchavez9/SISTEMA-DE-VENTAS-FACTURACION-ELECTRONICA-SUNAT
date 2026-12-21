import { createContext, useContext } from 'react'
import type { LoginInput, RegistroInput } from './api'
import type { EmpresaActiva, Sesion } from '@/types/api'

export interface SesionContextValue {
  sesion: Sesion | null
  cargando: boolean
  empresa: EmpresaActiva | null
  iniciarSesion: (input: LoginInput) => Promise<void>
  registrar: (input: RegistroInput) => Promise<void>
  cerrarSesion: () => Promise<void>
  seleccionarEmpresa: (id: number) => Promise<void>
  puede: (permiso: string | string[]) => boolean
}

export const SesionContext = createContext<SesionContextValue | null>(null)

export function useSesion(): SesionContextValue {
  const ctx = useContext(SesionContext)
  if (!ctx) throw new Error('useSesion debe usarse dentro de <SesionProvider>')
  return ctx
}

/** true si el usuario tiene AL MENOS uno de los permisos en la empresa activa. */
export function usePuede(permiso: string | string[]): boolean {
  return useSesion().puede(permiso)
}
