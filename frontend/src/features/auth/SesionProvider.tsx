import { useCallback, useEffect, useMemo, type ReactNode } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import * as api from './api'
import { SesionContext, type SesionContextValue } from './sesion-context'
import { setEmpresaActivaId, setOnNoAutenticado } from '@/lib/http'
import type { Sesion } from '@/types/api'
import { olvidarIconoEmpresa } from '@/features/empresa/icono'

const SESION_KEY = ['sesion'] as const

export function SesionProvider({ children }: { children: ReactNode }) {
  const queryClient = useQueryClient()
  const { data: sesion = null, isPending } = useQuery({
    queryKey: SESION_KEY,
    queryFn: api.obtenerSesion,
    staleTime: Infinity,
    retry: false,
  })

  // Se fija sincrónicamente para que las consultas de esta misma renderización ya lleven la cabecera.
  setEmpresaActivaId(sesion?.empresa_activa?.id ?? null)

  const aplicarSesion = useCallback(
    (nueva: Sesion | null) => {
      setEmpresaActivaId(nueva?.empresa_activa?.id ?? null)
      queryClient.removeQueries({ predicate: (q) => q.queryKey[0] !== SESION_KEY[0] })
      queryClient.setQueryData(SESION_KEY, nueva)
    },
    [queryClient],
  )

  useEffect(() => {
    setOnNoAutenticado((aviso) => {
      aplicarSesion(null)
      if (aviso) toast.info(aviso)
    })
  }, [aplicarSesion])

  const value = useMemo<SesionContextValue>(() => {
    const permisos = new Set(sesion?.empresa_activa?.permisos ?? [])
    return {
      sesion,
      cargando: isPending,
      empresa: sesion?.empresa_activa ?? null,
      iniciarSesion: async (input) => {
        const r = await api.login(input)
        if ('requiere_dos_pasos' in r) return 'dos_pasos'
        aplicarSesion(r)
      },
      verificarDosPasos: async (input) => aplicarSesion(await api.verificarDosPasos(input)),
      registrar: async (input) => aplicarSesion(await api.registrar(input)),
      instalar: async (input) => aplicarSesion(await api.instalarSuperadmin(input)),
      cerrarSesion: async () => {
        try {
          await api.logout()
        } finally {
          olvidarIconoEmpresa()
          aplicarSesion(null)
        }
      },
      seleccionarEmpresa: async (id) => aplicarSesion(await api.cambiarEmpresa(id)),
      impersonar: async (cuentaId) => aplicarSesion(await api.impersonar(cuentaId)),
      terminarImpersonacion: async () => aplicarSesion(await api.terminarImpersonacion()),
      puede: (permiso) => (Array.isArray(permiso) ? permiso : [permiso]).some((p) => permisos.has(p)),
    }
  }, [sesion, isPending, aplicarSesion])

  return <SesionContext.Provider value={value}>{children}</SesionContext.Provider>
}
