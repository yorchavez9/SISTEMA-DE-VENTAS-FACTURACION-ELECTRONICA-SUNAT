/**
 * Impresión desde el navegador: el PDF va directo al diálogo de impresión, sin abrir otra pestaña.
 * Imprimir sin ese diálogo exigiría instalar un programa en cada equipo, por eso no se hace.
 */

/** Tamaños de hoja que la API genera (`format` en la colección). El primero es el predeterminado. */
export const FORMATOS_TICKET = { 'ticket-80': 'Ticket 80 mm', 'ticket-58': 'Ticket 58 mm', a5: 'A5', a4: 'A4' } as const
export type FormatoTicket = keyof typeof FORMATOS_TICKET
export const TODOS_LOS_FORMATOS = Object.keys(FORMATOS_TICKET) as FormatoTicket[]

export interface PreferenciaImpresion {
  formato: FormatoTicket
  /** Imprimir apenas el comprobante está listo, al terminar la venta. */
  alTerminar: boolean
}

// La impresora es de cada equipo: se guarda en el navegador, no en el servidor.
const CLAVE = 'impresion'

export function leerPreferencia(): PreferenciaImpresion {
  try {
    const p = JSON.parse(localStorage.getItem(CLAVE) ?? '{}') as Partial<PreferenciaImpresion>
    return { formato: p.formato && p.formato in FORMATOS_TICKET ? p.formato : 'ticket-80', alTerminar: p.alTerminar === true }
  } catch {
    return { formato: 'ticket-80', alTerminar: false }
  }
}

export function guardarPreferencia(p: PreferenciaImpresion) {
  localStorage.setItem(CLAVE, JSON.stringify(p))
}

/** Carga el PDF en un marco oculto y abre el diálogo de impresión. Si el navegador no lo permite, lo abre en otra pestaña. */
export function imprimirPdf(pdf: Blob): Promise<void> {
  const url = URL.createObjectURL(pdf)
  const marco = document.createElement('iframe')
  marco.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;visibility:hidden'
  marco.src = url
  const limpiar = () =>
    setTimeout(() => {
      marco.remove()
      URL.revokeObjectURL(url)
    }, 60_000)

  return new Promise((resolve) => {
    marco.onload = () => {
      try {
        marco.contentWindow?.focus()
        marco.contentWindow?.print()
      } catch {
        window.open(url, '_blank')
      }
      limpiar()
      resolve()
    }
    document.body.appendChild(marco)
  })
}
