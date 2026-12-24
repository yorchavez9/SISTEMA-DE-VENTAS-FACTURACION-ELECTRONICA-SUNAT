const fechaHora = new Intl.DateTimeFormat('es-PE', { dateStyle: 'short', timeStyle: 'short', timeZone: 'America/Lima' })

export function formatFechaHora(valor: string | null | undefined): string {
  return valor ? fechaHora.format(new Date(valor)) : '-'
}

export function iniciales(nombre: string): string {
  return nombre.split(/\s+/).filter(Boolean).slice(0, 2).map((p) => p[0]?.toUpperCase()).join('')
}

/** Fecha sin hora (AAAA-MM-DD), sin conversión de zona horaria. */
export function formatFecha(valor: string | null | undefined): string {
  return valor ? valor.slice(0, 10).split('-').reverse().join('/') : '-'
}

export function hoyLima(): string {
  return new Intl.DateTimeFormat('en-CA', { timeZone: 'America/Lima' }).format(new Date())
}

const soles = new Intl.NumberFormat('es-PE', { style: 'currency', currency: 'PEN' })
const dolares = new Intl.NumberFormat('es-PE', { style: 'currency', currency: 'USD' })

/** En soles salvo que se indique 'USD'. */
export function formatMoneda(valor: string | number, moneda?: string | null): string {
  return (moneda === 'USD' ? dolares : soles).format(Number(valor))
}

const cantidades = new Intl.NumberFormat('es-PE', { maximumFractionDigits: 6 })

/** "10.500000" → "10.5" */
export function formatCantidad(valor: string | number): string {
  return cantidades.format(Number(valor))
}

const costos = new Intl.NumberFormat('es-PE', { style: 'currency', currency: 'PEN', maximumFractionDigits: 6 })

/** Con los decimales que tenga; "-" si aún no hay costo. */
export function formatCosto(valor: string | null | undefined): string {
  return valor == null ? '-' : costos.format(Number(valor))
}

export function formatLimite(valor: number | null): string {
  return valor === null ? 'Ilimitado' : valor.toLocaleString('es-PE')
}

/** «1 compra», «3 compras». El plural por defecto agrega «s»; pase otro para los irregulares. */
export function plural(n: number | string, singular: string, pluralForma = `${singular}s`): string {
  return `${n} ${Number(n) === 1 ? singular : pluralForma}`
}
