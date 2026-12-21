import type { Totales } from './api'
import { formatMoneda } from '@/lib/format'

export function ResumenTotales({ t }: { t: Totales }) {
  const filas: [string, string][] = [
    ['Op. gravadas', t.gravadas],
    ['Op. exoneradas', t.exoneradas],
    ['Op. inafectas', t.inafectas],
    ['Op. exportación', t.exportacion ?? '0'],
    ['Descuentos', t.descuentos],
    ['ISC', t.isc],
    ['IGV', t.igv],
    ['ICBPER', t.icbper],
  ]
  return (
    <dl className="grid grid-cols-[1fr_auto] gap-x-6 gap-y-1 text-sm tabular-nums">
      {filas
        .filter(([, v]) => Number(v) !== 0)
        .map(([titulo, v]) => (
          <div key={titulo} className="contents">
            <dt className="text-muted-foreground">{titulo}</dt>
            <dd className="text-right">{formatMoneda(v)}</dd>
          </div>
        ))}
      <dt className="border-t pt-2 text-base font-semibold">Total</dt>
      <dd className="border-t pt-2 text-right text-base font-semibold">{formatMoneda(t.total)}</dd>
      {t.percepcion && (
        <>
          <dt className="text-muted-foreground">Percepción {Number(t.percepcion.porcentaje)}% sobre {formatMoneda(t.percepcion.base)}</dt>
          <dd className="text-right">{formatMoneda(t.percepcion.monto)}</dd>
          <dt className="font-semibold">Total a cobrar</dt>
          <dd className="text-right font-semibold">{formatMoneda(Number(t.total) + Number(t.percepcion.monto))}</dd>
        </>
      )}
      {t.detraccion && (
        <>
          <dt className="text-muted-foreground">Detracción {Number(t.detraccion.porcentaje)}%</dt>
          <dd className="text-right">{formatMoneda(t.detraccion.monto)}</dd>
        </>
      )}
    </dl>
  )
}
