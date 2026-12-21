import { useState } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import { FileTextIcon, RotateCcwIcon } from 'lucide-react'
import { toast } from 'sonner'
import { comprasApi, comprasKeys, ESTADOS_RETENCION, type Retencion, type RetencionFila } from './api'
import { CompraDialog } from './CompraDialog'
import { useSesion } from '@/features/auth/sesion-context'
import { DataTable, type DataTableColumn } from '@/components/shared/DataTable'
import { PageHeader } from '@/components/shared/PageHeader'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { mensajeError } from '@/lib/errors'
import { formatFecha, formatMoneda } from '@/lib/format'

const TODOS = 'todos'
const VARIANTE: Record<Retencion['sunat_estado'], 'secondary' | 'destructive' | 'outline'> = {
  por_enviar: 'outline',
  enviado: 'outline',
  aceptado: 'secondary',
  rechazado: 'destructive',
  error: 'destructive',
  anulado: 'outline',
}
const enCurso = (r: RetencionFila) => r.sunat_estado === 'por_enviar' || r.sunat_estado === 'enviado'

/** Comprobantes de retención (tipo 20). Se emiten al pagar una factura a un proveedor, desde Cuentas por pagar. */
export function RetencionesPage() {
  const { puede } = useSesion()
  const queryClient = useQueryClient()
  const [estado, setEstado] = useState(TODOS)
  const [desde, setDesde] = useState('')
  const [hasta, setHasta] = useState('')
  const [compra, setCompra] = useState<number | null>(null)
  const verCompra = puede('compras.ver') || puede('cuentas.ver')

  const reintentar = async (r: RetencionFila) => {
    try {
      await comprasApi.reintentarRetencion(r.id)
      toast.success('Retención enviada de nuevo.')
    } catch (e) {
      toast.error(mensajeError(e))
    }
    await queryClient.invalidateQueries({ queryKey: comprasKeys.retenciones })
  }

  const columnas: DataTableColumn<RetencionFila>[] = [
    {
      id: 'numero',
      header: 'Retención',
      sortKey: 'id',
      cell: ({ row: { original: r } }) => (
        <div className="grid leading-tight">
          <span className="font-mono font-medium">{r.numero}</span>
          <span className="text-muted-foreground text-xs">
            {formatFecha(r.fecha_emision)}
            {r.usuario && ` · ${r.usuario}`}
          </span>
        </div>
      ),
    },
    {
      header: 'Proveedor y factura',
      cell: ({ row: { original: r } }) =>
        r.compra && (
          <div className="grid leading-tight">
            <span>{r.compra.proveedor_nombre}</span>
            <span className="text-muted-foreground text-xs">
              RUC {r.compra.proveedor_num_doc} ·{' '}
              {verCompra ? (
                <button type="button" className="underline-offset-4 hover:underline" onClick={() => setCompra(r.compra!.id)}>
                  {r.compra.numero}
                </button>
              ) : (
                r.compra.numero
              )}
            </span>
          </div>
        ),
    },
    { header: 'Pago', cell: ({ row }) => <span className="tabular-nums">{formatMoneda(row.original.importe)}</span> },
    {
      id: 'monto',
      header: 'Retenido',
      sortKey: 'monto',
      cell: ({ row: { original: r } }) => (
        <span className="tabular-nums">
          {formatMoneda(r.monto)} <span className="text-muted-foreground text-xs">({Number(r.porcentaje)}%)</span>
        </span>
      ),
    },
    {
      header: 'SUNAT',
      cell: ({ row: { original: r } }) => (
        <div className="grid max-w-72 gap-1 leading-tight whitespace-normal">
          <Badge variant={VARIANTE[r.sunat_estado]}>{ESTADOS_RETENCION[r.sunat_estado]}</Badge>
          {(r.envio_error ?? r.sunat_mensaje) && <span className="text-muted-foreground text-xs">{r.envio_error ?? r.sunat_mensaje}</span>}
        </div>
      ),
    },
    {
      id: 'acciones',
      header: '',
      cell: ({ row: { original: r } }) => (
        <div className="flex justify-end gap-1">
          {r.sunat_estado === 'error' && r.api_id === null && puede('cuentas.pagar') && (
            <Button variant="ghost" size="icon-sm" title="Reintentar" aria-label={`Reintentar ${r.numero}`} onClick={() => reintentar(r)}>
              <RotateCcwIcon />
            </Button>
          )}
          {r.api_id !== null && (
            <Button variant="ghost" size="icon-sm" title="PDF" aria-label={`PDF de ${r.numero}`} onClick={() => comprasApi.pdfRetencion(r.id).catch((e) => toast.error(mensajeError(e)))}>
              <FileTextIcon />
            </Button>
          )}
        </div>
      ),
    },
  ]

  return (
    <>
      <PageHeader titulo="Retenciones" descripcion="Comprobantes de retención emitidos al pagar facturas de proveedores. Se generan desde Cuentas por pagar." />
      <DataTable
        queryKey={comprasKeys.retenciones}
        fetcher={comprasApi.retenciones}
        columns={columnas}
        defaultSort="-id"
        buscador="Buscar por serie, proveedor, RUC o factura…"
        filtros={{ estado: estado === TODOS ? undefined : estado, desde: desde || undefined, hasta: hasta || undefined }}
        refrescarSi={enCurso}
        vacio="No hay retenciones con estos filtros."
        toolbar={
          <>
            <Select value={estado} onValueChange={setEstado}>
              <SelectTrigger className="w-52" aria-label="Estado SUNAT">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value={TODOS}>Todos los estados</SelectItem>
                {Object.entries(ESTADOS_RETENCION).map(([v, l]) => (
                  <SelectItem key={v} value={v}>
                    {l}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
            <Input type="date" className="w-40" aria-label="Desde" value={desde} max={hasta || undefined} onChange={(e) => setDesde(e.target.value)} />
            <Input type="date" className="w-40" aria-label="Hasta" value={hasta} min={desde || undefined} onChange={(e) => setHasta(e.target.value)} />
          </>
        }
      />
      {compra !== null && <CompraDialog key={compra} id={compra} onCerrar={() => setCompra(null)} />}
    </>
  )
}
