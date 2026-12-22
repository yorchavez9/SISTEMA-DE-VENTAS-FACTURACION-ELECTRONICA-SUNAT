import { useSyncExternalStore } from 'react'

/** Documento que muestra el visor global. Retenciones y percepciones no tienen consulta propia: llegan con su número. */
export type DocumentoVisor =
  | { tipo: 'venta' | 'guia' | 'liquidacion' | 'cotizacion' | 'nota_venta'; id: number }
  | { tipo: 'retencion' | 'percepcion'; id: number; numero: string; estado?: { titulo: string; variante: 'default' | 'secondary' | 'outline' | 'destructive' } }

let actual: DocumentoVisor | null = null
const oyentes = new Set<() => void>()
const avisar = () => oyentes.forEach((o) => o())

/** Abre la representación impresa del documento (por ejemplo, apenas se emite). Sobrevive a la navegación. */
export function mostrarDocumento(d: DocumentoVisor) {
  actual = d
  avisar()
}

export function cerrarDocumento() {
  actual = null
  avisar()
}

export function useDocumentoVisible() {
  return useSyncExternalStore(
    (o) => {
      oyentes.add(o)
      return () => oyentes.delete(o)
    },
    () => actual,
  )
}
