import { useEffect } from 'react'
import { useParams } from 'react-router'
import { useQuery } from '@tanstack/react-query'
import { PrinterIcon } from 'lucide-react'
import { cobrarApi, cuentasKeys, TRAMOS } from './api'
import { TIPOS_COMPROBANTE } from '@/features/ventas/api'
import { Button } from '@/components/ui/button'
import { mensajeError } from '@/lib/errors'
import { formatFecha, formatMoneda, plural } from '@/lib/format'

/** Estado de cuenta del cliente en A4, sin el menú. El navegador lo imprime o lo guarda como PDF. */
export function EstadoCuentaPage() {
  const id = Number(useParams().id)
  const q = useQuery({ queryKey: cuentasKeys.estado(id), queryFn: () => cobrarApi.estado(id), staleTime: 0 })
  const e = q.data
  useEffect(() => {
    if (e) document.title = `Estado de cuenta - ${e.cliente.razon_social} - ${e.fecha}`
  }, [e])

  if (q.error) return <p className="p-8">{mensajeError(q.error)}</p>
  if (!e) return <p className="p-8">Cargando…</p>

  return (
    <div className="min-h-svh bg-white text-black">
      <div className="mx-auto grid max-w-[210mm] gap-6 p-8 text-sm print:p-0">
        <Button className="justify-self-end print:hidden" onClick={() => window.print()}>
          <PrinterIcon />
          Imprimir o guardar PDF
        </Button>
        <header className="flex items-start justify-between gap-6">
          <div className="grid gap-0.5">
            <p className="text-lg font-semibold">{e.empresa.nombre_comercial || e.empresa.razon_social}</p>
            {e.empresa.nombre_comercial && <p>{e.empresa.razon_social}</p>}
            <p>RUC {e.empresa.ruc}</p>
            {e.empresa.direccion && <p>{e.empresa.direccion}</p>}
            <p>{[e.empresa.telefono, e.empresa.email].filter(Boolean).join(' · ')}</p>
          </div>
          <div className="grid shrink-0 gap-0.5 rounded border border-black p-3 text-center">
            <p className="font-semibold">ESTADO DE CUENTA</p>
            <p>Al {formatFecha(e.fecha)}</p>
          </div>
        </header>
        <section className="grid gap-0.5">
          <p>
            <strong>Cliente:</strong> {e.cliente.razon_social}
          </p>
          <p>
            {e.cliente.tipo_doc === '6' ? 'RUC' : 'Doc.'} {e.cliente.num_doc}
            {e.cliente.direccion && ` · ${e.cliente.direccion}`}
          </p>
          {e.cliente.limite_credito !== null && <p>Línea de crédito: {formatMoneda(e.cliente.limite_credito)}</p>}
        </section>

        {e.documentos.length === 0 ? (
          <p className="rounded border border-black p-4 text-center">El cliente no tiene deudas pendientes.</p>
        ) : (
          <table className="w-full border-collapse">
            <thead>
              <tr className="border-y border-black text-left">
                <th className="py-1">Comprobante</th>
                <th>Emisión</th>
                <th>Cuota</th>
                <th>Vence</th>
                <th className="text-right">Monto</th>
                <th className="text-right">Saldo</th>
                <th className="text-right">Atraso</th>
              </tr>
            </thead>
            <tbody>
              {e.documentos.flatMap((d) =>
                d.cuotas.map((c, i) => (
                  <tr key={`${d.id}-${c.numero}`} className={`break-inside-avoid ${i === d.cuotas.length - 1 ? 'border-b border-gray-400' : ''}`}>
                    <td className="py-1">{i === 0 && `${TIPOS_COMPROBANTE[d.tipo_comprobante]} ${d.numero}`}</td>
                    <td>{i === 0 && formatFecha(d.fecha_emision)}</td>
                    <td>{c.numero}</td>
                    <td>{formatFecha(c.fecha_pago)}</td>
                    <td className="text-right tabular-nums">{formatMoneda(c.monto, d.moneda)}</td>
                    <td className="text-right tabular-nums">{formatMoneda(c.saldo, d.moneda)}</td>
                    <td className="text-right tabular-nums">{c.dias_atraso > 0 ? plural(c.dias_atraso, 'día') : ''}</td>
                  </tr>
                )),
              )}
            </tbody>
          </table>
        )}

        <section className="grid justify-end">
          <table className="min-w-72">
            <tbody>
              {Object.entries(TRAMOS).map(([k, t]) => (
                <tr key={k}>
                  <td className="pr-6">{t}</td>
                  <td className="text-right tabular-nums">{formatMoneda(e.resumen.tramos[k as keyof typeof TRAMOS])}</td>
                </tr>
              ))}
              <tr className="border-t border-black font-semibold">
                <td className="pt-1 pr-6">Total por pagar</td>
                <td className="pt-1 text-right tabular-nums">{formatMoneda(e.resumen.total)}</td>
              </tr>
            </tbody>
          </table>
        </section>
        <p className="text-xs">Montos en soles. Incluye los pagos y notas de crédito registrados hasta la fecha. Si ya realizó el pago, por favor omita este aviso.</p>
      </div>
    </div>
  )
}
