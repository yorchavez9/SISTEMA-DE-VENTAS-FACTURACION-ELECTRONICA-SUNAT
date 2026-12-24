import { createContext, useContext } from 'react'
import type { CodigoDosPasos, InstalacionInput, LoginInput, RegistroInput } from './api'
import type { EmpresaActiva, Sesion } from '@/types/api'

export interface SesionContextValue {
  sesion: Sesion | null
  cargando: boolean
  empresa: EmpresaActiva | null
  /** Devuelve 'dos_pasos' si falta el código de la aplicación de autenticación. */
  iniciarSesion: (input: LoginInput) => Promise<'dos_pasos' | void>
  verificarDosPasos: (input: CodigoDosPasos) => Promise<void>
  registrar: (input: RegistroInput) => Promise<void>
  /** Primer arranque: crea el superadmin y entra con él. */
  instalar: (input: InstalacionInput) => Promise<void>
  cerrarSesion: () => Promise<void>
  seleccionarEmpresa: (id: number) => Promise<void>
  impersonar: (cuentaId: number) => Promise<void>
  terminarImpersonacion: () => Promise<void>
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
