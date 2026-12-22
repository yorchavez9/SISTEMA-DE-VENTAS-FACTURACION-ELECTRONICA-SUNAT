import { useEffect } from 'react'
import { useParams } from 'react-router'
import { useQuery } from '@tanstack/react-query'
import { PrinterIcon } from 'lucide-react'
import { cotizacionesApi, ventasKeys } from './api'
import { Button } from '@/components/ui/button'
import { mensajeError } from '@/lib/errors'
import { formatCantidad, formatFecha, formatMoneda } from '@/lib/format'

/** Hoja A4 sin el menú. El navegador la imprime o la guarda como PDF. */
export function CotizacionImprimirPage() {
  const id = Number(useParams().id)
  const q = useQuery({ queryKey: ventasKeys.cotizacion(id), queryFn: () => cotizacionesApi.ver(id), staleTime: 0 })
  const c = q.data
  useEffect(() => {
    // El navegador lo propone como nombre del PDF.
    if (c) document.title = `Cotización ${c.numero} - ${c.cliente_nombre}`
  }, [c])

  if (q.error) return <p className="p-8">{mensajeError(q.error)}</p>
  if (!c) return <p className="p-8">Cargando…</p>

  const filas: [string, string][] = [
    ['Op. gravadas', c.gravadas],
    ['Op. exoneradas', c.exoneradas],
    ['Op. inafectas', c.inafectas],
    ['Descuentos', c.descuentos],
    ['ISC', c.isc],
    ['IGV', c.igv],
    ['ICBPER', c.icbper],
  ]
  return (
    <div className="min-h-svh bg-white text-black">
      <div className="mx-auto grid max-w-[210mm] gap-6 p-8 text-sm print:p-0">
        <Button className="justify-self-end print:hidden" onClick={() => window.print()}>
          <PrinterIcon />
          Imprimir o guardar PDF
        </Button>
        <header className="flex items-start justify-between gap-6">
          <div className="grid gap-0.5">
            <p className="text-lg font-semibold">{c.empresa.nombre_comercial || c.empresa.razon_social}</p>
            {c.empresa.nombre_comercial && <p>{c.empresa.razon_social}</p>}
            {c.empresa.direccion && <p>{c.empresa.direccion}</p>}
            <p>{[c.empresa.telefono, c.empresa.email].filter(Boolean).join(' · ')}</p>
          </div>
          <div className="grid shrink-0 gap-0.5 rounded border border-black p-3 text-center">
            <p>RUC {c.empresa.ruc}</p>
            <p className="font-semibold">COTIZACIÓN</p>
            <p>N.º {String(c.numero).padStart(6, '0')}</p>
          </div>
        </header>
        <section className="grid grid-cols-[1fr_auto] gap-x-6 gap-y-0.5">
          <p>
            <strong>Cliente:</strong> {c.tercero_id ? c.cliente_nombre : '-'}
          </p>
          <p>
            <strong>Fecha:</strong> {formatFecha(c.fecha)}
          </p>
          <p>{c.tercero_id && `${c.cliente_tipo_doc === '6' ? 'RUC' : 'Doc.'} ${c.cliente_num_doc}`}</p>
          <p>
            <strong>Válida hasta:</strong> {formatFecha(c.valida_hasta)}
          </p>
          {c.cliente_direccion && <p className="col-span-2">{c.cliente_direccion}</p>}
        </section>
        <table className="w-full border-collapse">
          <thead>
            <tr className="border-y border-black text-left">
              <th className="py-1.5 pr-2">Código</th>
              <th className="py-1.5 pr-2">Descripción</th>
              <th className="py-1.5 pr-2 text-right">Cantidad</th>
              <th className="py-1.5 pr-2 text-right">Precio</th>
              <th className="py-1.5 text-right">Total</th>
            </tr>
          </thead>
          <tbody>
            {c.items.map((i) => (
              <tr key={i.id} className="break-inside-avoid border-b border-neutral-300 align-top">
                <td className="py-1.5 pr-2">{i.codigo}</td>
                <td className="py-1.5 pr-2">
                  {i.descripcion}
                  {Number(i.descuento) > 0 && <span className="block text-xs">Descuento sin IGV: {formatMoneda(i.descuento)}</span>}
                </td>
                <td className="py-1.5 pr-2 text-right whitespace-nowrap tabular-nums">
                  {formatCantidad(i.cantidad)} {i.unidad}
                </td>
                <td className="py-1.5 pr-2 text-right whitespace-nowrap tabular-nums">{formatMoneda(i.precio_unitario)}</td>
                <td className="py-1.5 text-right whitespace-nowrap tabular-nums">{formatMoneda(i.total)}</td>
              </tr>
            ))}
          </tbody>
        </table>
        <dl className="grid w-64 break-inside-avoid grid-cols-2 gap-y-0.5 justify-self-end tabular-nums">
          {filas
            .filter(([, v]) => Number(v) !== 0)
            .map(([titulo, v]) => (
              <div key={titulo} className="contents">
                <dt>{titulo}</dt>
                <dd className="text-right">{formatMoneda(v)}</dd>
              </div>
            ))}
          <dt className="border-t border-black pt-1 font-semibold">Total</dt>
          <dd className="border-t border-black pt-1 text-right font-semibold">{formatMoneda(c.total)}</dd>
        </dl>
        {c.condiciones && (
          <section>
            <p className="font-semibold">Condiciones</p>
            <p className="whitespace-pre-line">{c.condiciones}</p>
          </section>
        )}
        <footer className="text-xs">
          Precios en soles, con IGV. Este documento no es un comprobante de pago.{c.usuario && ` Atendido por ${c.usuario.name}.`}
        </footer>
      </div>
    </div>
  )
}
