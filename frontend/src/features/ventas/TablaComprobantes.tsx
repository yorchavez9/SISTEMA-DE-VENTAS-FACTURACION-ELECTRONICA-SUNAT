import { useMemo, type ReactNode } from 'react'
import { useSearchParams } from 'react-router'
import { EyeIcon } from 'lucide-react'
import { enCurso, ESTADOS_SUNAT, TIPOS_COMPROBANTE, ventasApi, ventasKeys, type Comprobante } from './api'
import { ComprobanteDialog } from './ComprobanteDialog'
import { DataTable, type DataTableColumn } from '@/components/shared/DataTable'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { formatFecha, formatMoneda } from '@/lib/format'

interface Props {
  filtros: Record<string, string | number | undefined>
  toolbar?: ReactNode
  vacio?: string
}

/** Lista de comprobantes con su detalle. El abierto va en la dirección (?ver=id). */
export function TablaComprobantes({ filtros, toolbar, vacio }: Props) {
  const [params, setParams] = useSearchParams()
  const ver = Number(params.get('ver')) || null

  const columns = useMemo<DataTableColumn<Comprobante>[]>(
    () => [
      {
        id: 'numero',
        header: 'Comprobante',
        sortKey: 'id',
        cell: ({ row: { original: c } }) => (
          <div className="grid leading-tight">
            <span className="font-mono">{c.numero}</span>
            <span className="text-muted-foreground text-xs">{TIPOS_COMPROBANTE[c.tipo_comprobante]}</span>
          </div>
        ),
      },
      { id: 'fecha', header: 'Fecha', cell: ({ row }) => formatFecha(row.original.fecha_emision) },
      {
        id: 'cliente',
        header: 'Cliente',
        cell: ({ row: { original: c } }) => (
          <div className="grid max-w-72 leading-tight">
            <span className="truncate">{c.cliente_nombre}</span>
            <span className="text-muted-foreground text-xs tabular-nums">{c.cliente_num_doc}</span>
          </div>
        ),
      },
      { id: 'pago', header: 'Pago', cell: ({ row }) => (row.original.forma_pago === 'credito' ? 'Crédito' : 'Contado') },
      { id: 'total', header: 'Total', sortKey: 'total', cell: ({ row }) => <span className="tabular-nums">{formatMoneda(row.original.total, row.original.moneda)}</span> },
      { id: 'estado', header: 'SUNAT', cell: ({ row }) => <Badge variant={ESTADOS_SUNAT[row.original.sunat_estado].variante}>{ESTADOS_SUNAT[row.original.sunat_estado].titulo}</Badge> },
      {
        id: 'acciones',
        header: '',
        cell: ({ row: { original: c } }) => (
          <Button variant="ghost" size="icon-sm" aria-label={`Ver ${c.numero}`} onClick={() => setParams({ ver: String(c.id) }, { replace: true })}>
            <EyeIcon />
          </Button>
        ),
      },
    ],
    [setParams],
  )

  return (
    <>
      <DataTable
        queryKey={ventasKeys.lista}
        fetcher={ventasApi.listar}
        columns={columns}
        defaultSort="-id"
        buscador="Buscar por número o cliente…"
        refrescarSi={enCurso}
        filtros={filtros}
        toolbar={toolbar}
        vacio={vacio}
      />
      {ver && <ComprobanteDialog key={ver} id={ver} onCerrar={() => setParams({}, { replace: true })} />}
    </>
  )
}
