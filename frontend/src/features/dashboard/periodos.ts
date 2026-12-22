import { hoyLima } from '@/lib/format'

export const PERIODOS = { hoy: 'Hoy', ayer: 'Ayer', semana: 'Semana', mes: 'Mes', anio: 'Año', rango: 'Rango' } as const
export type Periodo = keyof typeof PERIODOS

const fecha = (iso: string) => new Date(`${iso}T00:00:00Z`)
const iso = (d: Date) => d.toISOString().slice(0, 10)
const mas = (d: string, dias: number) => {
  const f = fecha(d)
  f.setUTCDate(f.getUTCDate() + dias)
  return iso(f)
}

/** Rango [desde, hasta] de un periodo, a la fecha de Lima. La semana empieza el lunes. */
export function rangoDe(p: Exclude<Periodo, 'rango'>): [string, string] {
  const hoy = hoyLima()
  switch (p) {
    case 'hoy':
      return [hoy, hoy]
    case 'ayer':
      return [mas(hoy, -1), mas(hoy, -1)]
    case 'semana':
      return [mas(hoy, -((fecha(hoy).getUTCDay() + 6) % 7)), hoy]
    case 'mes':
      return [`${hoy.slice(0, 8)}01`, hoy]
    case 'anio':
      return [`${hoy.slice(0, 5)}01-01`, hoy]
  }
}

const MESES = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'set', 'oct', 'nov', 'dic']

/** "2026-12-05" → "5 dic"; "2026-12" → "dic 26". */
export function etiquetaFecha(clave: string): string {
  const [a, m, d] = clave.split('-')
  return d ? `${Number(d)} ${MESES[Number(m) - 1]}` : `${MESES[Number(m) - 1]} ${a.slice(2)}`
}

/** Variación porcentual; null si no hay base para comparar. */
export function variacion(actual: string | number, anterior: string | number): number | null {
  const a = Number(anterior)
  return a === 0 ? null : ((Number(actual) - a) / Math.abs(a)) * 100
}

/** "hace 12 s", "hace 3 min". */
export function hace(ms: number): string {
  const s = Math.max(0, Math.round(ms / 1000))
  if (s < 60) return `hace ${s} s`
  const m = Math.round(s / 60)
  return m < 60 ? `hace ${m} min` : `hace ${Math.round(m / 60)} h`
}
