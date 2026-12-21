import { useEffect } from 'react'
import { useParams } from 'react-router'
import { useQuery } from '@tanstack/react-query'
import { PrinterIcon } from 'lucide-react'
import { ordenesApi, ordenesKeys } from './api'
import { Button } from '@/components/ui/button'
import { mensajeError } from '@/lib/errors'
import { formatCantidad, formatFecha, formatMoneda } from '@/lib/format'

/** Orden de compra en A4, para enviarla al proveedor. El navegador la imprime o la guarda como PDF. */
export function OrdenImprimirPage() {
  const id = Number(useParams().id)
  const q = useQuery({ queryKey: ordenesKeys.detalle(id), queryFn: () => ordenesApi.ver(id), staleTime: 0 })
  const o = q.data
  useEffect(() => {
    if (o) document.title = `Orden de compra ${o.codigo} - ${o.proveedor_nombre}`
  }, [o])

  if (q.error) return <p className="p-8">{mensajeError(q.error)}</p>
  if (!o) return <p className="p-8">Cargando…</p>

  return (
    <div className="min-h-svh bg-white text-black">
      <div className="mx-auto grid max-w-[210mm] gap-6 p-8 text-sm print:p-0">
        <Button className="justify-self-end print:hidden" onClick={() => window.print()}>
          <PrinterIcon />
          Imprimir o guardar PDF
        </Button>
        {o.estado === 'anulada' && <p className="border border-black p-2 text-center font-semibold">ORDEN ANULADA: {o.motivo_anulacion}</p>}
        <header className="flex items-start justify-between gap-6">
          <div className="grid gap-0.5">
            <p className="text-lg font-semibold">{o.empresa.nombre_comercial || o.empresa.razon_social}</p>
            {o.empresa.nombre_comercial && <p>{o.empresa.razon_social}</p>}
            {o.empresa.direccion && <p>{o.empresa.direccion}</p>}
            <p>{[o.empresa.telefono, o.empresa.email].filter(Boolean).join(' · ')}</p>
          </div>
          <div className="grid shrink-0 gap-0.5 rounded border border-black p-3 text-center">
            <p>RUC {o.empresa.ruc}</p>
            <p className="font-semibold">ORDEN DE COMPRA</p>
            <p>N.º {o.codigo.replace('OC-', '')}</p>
          </div>
        </header>
        <section className="grid grid-cols-[1fr_auto] gap-x-6 gap-y-0.5">
          <p>
            <strong>Proveedor:</strong> {o.proveedor_nombre}
          </p>
          <p>
            <strong>Fecha:</strong> {formatFecha(o.fecha_emision)}
          </p>
          <p>
            {o.proveedor_num_doc.length === 11 ? 'RUC' : 'Doc.'} {o.proveedor_num_doc}
          </p>
          <p>
            <strong>Entrega:</strong> {o.fecha_entrega ? formatFecha(o.fecha_entrega) : 'a coordinar'}
          </p>
          {o.proveedor_direccion && <p>{o.proveedor_direccion}</p>}
          <p className="col-start-2">
            <strong>Lugar:</strong> {o.almacen.nombre}
          </p>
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
            {o.items.map((i) => (
              <tr key={i.id} className="break-inside-avoid border-b border-neutral-300 align-top">
                <td className="py-1.5 pr-2">{i.codigo}</td>
                <td className="py-1.5 pr-2">{i.descripcion}</td>
                <td className="py-1.5 pr-2 text-right whitespace-nowrap tabular-nums">
                  {formatCantidad(i.cantidad)} {i.unidad}
                </td>
                <td className="py-1.5 pr-2 text-right whitespace-nowrap tabular-nums">{formatMoneda(i.precio)}</td>
                <td className="py-1.5 text-right whitespace-nowrap tabular-nums">{formatMoneda(i.total)}</td>
              </tr>
            ))}
          </tbody>
        </table>
        <p className="justify-self-end border-t border-black pt-1 font-semibold tabular-nums">Total {formatMoneda(o.total)}</p>
        {o.condiciones && (
          <section>
            <p className="font-semibold">Condiciones</p>
            <p className="whitespace-pre-line">{o.condiciones}</p>
          </section>
        )}
        <footer className="text-xs">
          Precios en soles, con IGV. Indique el número de esta orden en su comprobante.{o.usuario && ` Emitida por ${o.usuario.name}.`}
        </footer>
      </div>
    </div>
  )
}
