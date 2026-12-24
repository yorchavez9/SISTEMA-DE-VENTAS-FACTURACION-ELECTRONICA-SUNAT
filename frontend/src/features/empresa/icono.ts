import { useEffect, useState } from 'react'
import { empresaApi } from './api'
import { useSesion } from '@/features/auth/sesion-context'

/** Copia local del último icono, para mostrarlo al recargar sin esperar a la API. index.html la lee al arrancar. */
const CLAVE = 'icono-empresa'

interface IconoGuardado {
  empresa: number
  version: string
  url: string
}

// Se lee una vez: el sidebar se vuelve a dibujar a menudo.
let memoria: IconoGuardado | null | undefined

function leer(): IconoGuardado | null {
  if (memoria === undefined) {
    try {
      memoria = JSON.parse(localStorage.getItem(CLAVE) ?? 'null') as IconoGuardado | null
    } catch {
      memoria = null
    }
  }
  return memoria
}

function guardar(icono: IconoGuardado) {
  memoria = icono
  try {
    localStorage.setItem(CLAVE, JSON.stringify(icono))
  } catch {
    // Sin espacio: solo se pierde el arranque rápido.
  }
}

/** Al cerrar sesión: la pantalla de ingreso vuelve al icono de la plataforma. */
export function olvidarIconoEmpresa() {
  memoria = null
  localStorage.removeItem(CLAVE)
}

const aDataUrl = (blob: Blob) =>
  new Promise<string>((resolve, reject) => {
    const lector = new FileReader()
    lector.onload = () => resolve(lector.result as string)
    lector.onerror = () => reject(lector.error)
    lector.readAsDataURL(blob)
  })

/**
 * URL del icono de la empresa activa, o undefined si no tiene. La sesión trae `icono_version`, que cambia con cada
 * icono subido: si coincide con la copia local se usa al instante; si no, se descarga y se reemplaza la copia.
 */
export function useIconoEmpresa(): string | undefined {
  const { empresa, cargando } = useSesion()
  const id = empresa?.id ?? null
  const version = empresa?.icono_version ?? null
  const local = leer()
  const vigente = local && local.empresa === id && local.version === version ? local.url : undefined
  const [descargado, setDescargado] = useState<{ clave: string; url: string }>()
  const clave = `${id}:${version}`

  useEffect(() => {
    if (cargando) return
    // Sin empresa (plataforma) o sin icono: al recargar no debe aparecer uno viejo.
    if (id === null || version === null) {
      olvidarIconoEmpresa()
      return
    }
    if (vigente) return
    let vivo = true
    empresaApi
      .icono()
      .then(aDataUrl)
      .then((url) => {
        guardar({ empresa: id, version, url })
        if (vivo) setDescargado({ clave: `${id}:${version}`, url })
      })
      .catch(() => {})
    return () => {
      vivo = false
    }
  }, [cargando, id, version, vigente])

  if (version === null) return undefined
  return vigente ?? (descargado?.clave === clave ? descargado.url : undefined)
}
