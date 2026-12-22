import { useEffect } from 'react'
import { useIconoEmpresa } from './icono'

const FAVICON_DEFECTO = '/favicon.svg'

/** Pone el icono de la empresa en la pestaña del navegador; al salir vuelve el de la plataforma. */
export function FaviconEmpresa() {
  const url = useIconoEmpresa()
  useEffect(() => {
    const link = document.querySelector<HTMLLinkElement>('link[rel="icon"]')
    if (!link) return
    link.type = url ? '' : 'image/svg+xml'
    link.href = url ?? FAVICON_DEFECTO
    return () => {
      link.type = 'image/svg+xml'
      link.href = FAVICON_DEFECTO
    }
  }, [url])
  return null
}
