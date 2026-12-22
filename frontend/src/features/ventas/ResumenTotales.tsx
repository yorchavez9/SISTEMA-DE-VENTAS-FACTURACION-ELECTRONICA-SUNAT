import type { Totales } from './api'
import { formatMoneda } from '@/lib/format'

/** moneda: la del comprobante (en soles si no se indica). */
export function ResumenTotales({ t, moneda }: { t: Totales; moneda?: string | null }) {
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
            <dd className="text-right">{formatMoneda(v, moneda)}</dd>
          </div>
        ))}
      {Number(t.anticipos ?? 0) > 0 && (
        <>
          <dt className="text-muted-foreground">Anticipos aplicados</dt>
          <dd className="text-right">−{formatMoneda(t.anticipos ?? 0, moneda)}</dd>
        </>
      )}
      <dt className="border-t pt-2 text-base font-semibold">Total</dt>
      <dd className="border-t pt-2 text-right text-base font-semibold">{formatMoneda(t.total, moneda)}</dd>
      {t.percepcion &&
        (t.percepcion.en_cobro ? (
          <p className="text-muted-foreground col-span-2 text-xs">
            Sujeta a percepción del {Number(t.percepcion.porcentaje)}% ({formatMoneda(t.percepcion.monto)} en total): al crédito va en una sola cuota, se cobra completa en un
            solo pago y se emite un comprobante de percepción.
          </p>
        ) : (
          <>
            <dt className="text-muted-foreground">Percepción {Number(t.percepcion.porcentaje)}% sobre {formatMoneda(t.percepcion.base)}</dt>
            <dd className="text-right">{formatMoneda(t.percepcion.monto)}</dd>
            <dt className="font-semibold">Total a cobrar</dt>
            <dd className="text-right font-semibold">{formatMoneda(Number(t.total) + Number(t.percepcion.monto))}</dd>
          </>
        ))}
      {t.detraccion && (
        <>
          <dt className="text-muted-foreground">Detracción {Number(t.detraccion.porcentaje)}%</dt>
          <dd className="text-right">{formatMoneda(t.detraccion.monto)}</dd>
        </>
      )}
    </dl>
  )
}
