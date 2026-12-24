import { useState } from 'react'
import { EyeIcon } from 'lucide-react'
import { useSearchParams } from 'react-router'
import { useQuery } from '@tanstack/react-query'
import { CompraDialog } from './CompraDialog'
import { comprasApi, comprasKeys, TIPOS_COMPRA, type PorPagar } from './api'
import { TRAMOS } from '@/features/cuentas/api'
import { DataTable, type DataTableColumn } from '@/components/shared/DataTable'
import { PageHeader } from '@/components/shared/PageHeader'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { mensajeError } from '@/lib/errors'
import { formatFecha, formatMoneda, plural } from '@/lib/format'

export function PorPagarPage() {
  const [params, setParams] = useSearchParams()
  const ver = Number(params.get('ver')) || null
  const [estado, setEstado] = useState('todos')
  const resumen = useQuery({ queryKey: comprasKeys.resumen, queryFn: comprasApi.resumen, staleTime: 0 })
  const r = resumen.data

  const columnas: DataTableColumn<PorPagar>[] = [
    {
      header: 'Comprobante',
      cell: ({ row: { original: c } }) => (
        <div className="grid leading-tight">
          <span className="font-medium">{c.numero}</span>
          <span className="text-muted-foreground text-xs">{TIPOS_COMPRA[c.tipo_comprobante]}</span>
        </div>
      ),
    },
    {
      header: 'Proveedor',
      cell: ({ row: { original: c } }) => (
        <div className="grid leading-tight">
          <span>{c.proveedor_nombre}</span>
          <span className="text-muted-foreground text-xs">{c.proveedor_num_doc}</span>
        </div>
      ),
    },
    { id: 'emision', header: 'Emisión', sortKey: 'fecha_emision', cell: ({ row }) => formatFecha(row.original.fecha_emision) },
    {
      id: 'vence',
      header: 'Vence',
      sortKey: 'fecha_vencimiento',
      cell: ({ row: { original: c } }) => (
        <div className="grid leading-tight">
          <span>{formatFecha(c.fecha_vencimiento)}</span>
          {c.dias_atraso > 0 && <span className="text-destructive text-xs">{plural(c.dias_atraso, 'día')} de atraso</span>}
        </div>
      ),
    },
    { header: 'Total', cell: ({ row }) => <span className="tabular-nums">{formatMoneda(row.original.total)}</span> },
    { header: 'Se debe', cell: ({ row }) => <span className="font-medium tabular-nums">{formatMoneda(row.original.saldo)}</span> },
    {
      id: 'acciones',
      header: '',
      cell: ({ row }) => (
        <Button variant="ghost" size="icon-sm" aria-label="Ver detalle" onClick={() => setParams({ ver: String(row.original.id) }, { replace: true })}>
          <EyeIcon />
        </Button>
      ),
    },
  ]

  return (
    <>
      <PageHeader
        titulo="Cuentas por pagar"
        descripcion={
          r
            ? `${formatMoneda(r.total)} por pagar · ${plural(r.documentos, 'compra')} · ${plural(r.proveedores, 'proveedor', 'proveedores')}.`
            : 'Compras con saldo.'
        }
      />
      {resumen.error ? (
        <Alert variant="destructive">
          <AlertDescription>{mensajeError(resumen.error)}</AlertDescription>
        </Alert>
      ) : (
        <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
          {(Object.keys(TRAMOS) as (keyof typeof TRAMOS)[]).map((t) => (
            <Card key={t}>
              <CardContent className="grid gap-1">
                <span className="text-muted-foreground text-sm">{TRAMOS[t]}</span>
                <span className="text-2xl font-semibold tabular-nums">{r ? formatMoneda(r.tramos[t]) : '…'}</span>
              </CardContent>
            </Card>
          ))}
        </div>
      )}
      <DataTable
        queryKey={comprasKeys.porPagar}
        fetcher={comprasApi.porPagar}
        columns={columnas}
        defaultSort="fecha_vencimiento"
        buscador="Buscar por número o proveedor…"
        filtros={{ estado: estado === 'todos' ? undefined : estado }}
        vacio="No se debe nada."
        toolbar={
          <Select value={estado} onValueChange={setEstado}>
            <SelectTrigger className="w-44" aria-label="Vencimiento">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="todos">Todas</SelectItem>
              <SelectItem value="vencido">Vencidas</SelectItem>
              <SelectItem value="por_vencer">Por vencer</SelectItem>
            </SelectContent>
          </Select>
        }
      />
      {ver && <CompraDialog key={ver} id={ver} onCerrar={() => setParams({}, { replace: true })} />}
    </>
  )
}
