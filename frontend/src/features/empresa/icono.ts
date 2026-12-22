import { useEffect, useMemo } from 'react'
import { useQuery } from '@tanstack/react-query'
import { empresaApi } from './api'
import { useSesion } from '@/features/auth/sesion-context'

/**
 * URL local del icono de la empresa activa, o undefined si no tiene. La sesión trae `icono_version`, que cambia
 * con cada icono subido: así el sidebar y la pestaña se actualizan sin recargar.
 */
export function useIconoEmpresa(): string | undefined {
  const { empresa } = useSesion()
  const version = empresa?.icono_version ?? null
  const { data: blob } = useQuery({
    queryKey: ['empresa-icono', empresa?.id, version],
    queryFn: empresaApi.icono,
    enabled: version !== null,
    staleTime: Infinity,
  })
  const url = useMemo(() => (blob && version ? URL.createObjectURL(blob) : undefined), [blob, version])
  useEffect(
    () => () => {
      if (url) URL.revokeObjectURL(url)
    },
    [url],
  )
  return url
}
