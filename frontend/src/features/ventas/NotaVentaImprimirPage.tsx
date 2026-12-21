import { useEffect } from 'react'
import { useParams } from 'react-router'
import { useQuery } from '@tanstack/react-query'
import { PrinterIcon } from 'lucide-react'
import { cobradoPorMetodo, NOTA_VENTA, ventasApi, ventasKeys } from './api'
import { METODOS } from '@/features/caja/api'
import { Button } from '@/components/ui/button'
import { mensajeError } from '@/lib/errors'
import { formatCantidad, formatFechaHora, formatMoneda } from '@/lib/format'

/** Ticket de 80 mm sin el menú. */
export function NotaVentaImprimirPage() {
  const id = Number(useParams().id)
  const q = useQuery({ queryKey: ventasKeys.detalle(id), queryFn: () => ventasApi.ver(id), staleTime: 0 })
  const c = q.data
  useEffect(() => {
    if (c) document.title = `Nota de venta ${c.numero}`
  }, [c])

  if (q.error) return <p className="p-8">{mensajeError(q.error)}</p>
  if (!c) return <p className="p-8">Cargando…</p>
  if (c.tipo_comprobante !== NOTA_VENTA || !c.empresa)
    return <p className="p-8">Esta nota de venta ya es el comprobante {c.numero}. Imprímalo desde Comprobantes.</p>

  return (
    <div className="min-h-svh bg-white text-black">
      <style>{'@page { size: 80mm auto; margin: 4mm }'}</style>
      <div className="mx-auto grid w-[72mm] gap-2 py-6 text-xs print:py-0">
        <Button className="mb-4 print:hidden" onClick={() => window.print()}>
          <PrinterIcon />
          Imprimir
        </Button>
        <header className="grid text-center">
          <p className="text-sm font-semibold">{c.empresa.nombre_comercial || c.empresa.razon_social}</p>
          <p>RUC {c.empresa.ruc}</p>
          {c.empresa.direccion && <p>{c.empresa.direccion}</p>}
          {c.empresa.telefono && <p>Tel. {c.empresa.telefono}</p>}
          <p className="mt-2 text-sm font-semibold">NOTA DE VENTA {c.numero}</p>
          {c.estado === 'anulado' && <p className="text-sm font-semibold">ANULADA</p>}
        </header>
        <div>
          <p>{formatFechaHora(c.created_at)}</p>
          {c.tercero_id && (
            <p>
              {c.cliente_nombre} · {c.cliente_num_doc}
            </p>
          )}
        </div>
        <ul className="grid gap-1 border-y border-dashed border-black py-2">
          {c.items?.map((i) => (
            <li key={i.id} className="break-inside-avoid">
              <p>{i.descripcion}</p>
              <p className="flex justify-between tabular-nums">
                <span>
                  {formatCantidad(i.cantidad)} {i.unidad} × {formatMoneda(i.precio_unitario)}
                </span>
                <span>{formatMoneda(i.total)}</span>
              </p>
            </li>
          ))}
        </ul>
        <p className="flex justify-between text-sm font-semibold tabular-nums">
          <span>TOTAL</span>
          <span>{formatMoneda(c.total)}</span>
        </p>
        {cobradoPorMetodo(c).map((p) => (
          <p key={p.metodo} className="flex justify-between tabular-nums">
            <span>{METODOS[p.metodo]}</span>
            <span>{formatMoneda(p.monto)}</span>
          </p>
        ))}
        <p className="mt-2 text-center">Documento interno: no es un comprobante de pago. Puede pedir su boleta o factura.</p>
      </div>
    </div>
  )
}
