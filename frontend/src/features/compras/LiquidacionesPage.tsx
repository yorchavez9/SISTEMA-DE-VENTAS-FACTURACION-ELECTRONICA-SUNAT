import { useState } from 'react'
import { Link, useSearchParams } from 'react-router'
import { EyeIcon, PlusIcon } from 'lucide-react'
import { ESTADOS_LIQUIDACION, liquidacionesApi, liquidacionesKeys, type EstadoLiquidacion, type Liquidacion } from './liquidacionesApi'
import { LiquidacionDialog } from './LiquidacionDialog'
import { RetencionesDialog } from './LiquidacionAcciones'
import { useSesion } from '@/features/auth/sesion-context'
import { DataTable, type DataTableColumn } from '@/components/shared/DataTable'
import { PageHeader } from '@/components/shared/PageHeader'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { formatFecha, formatMoneda } from '@/lib/format'

export function LiquidacionesPage() {
  const { puede } = useSesion()
  const [params, setParams] = useSearchParams()
  const ver = Number(params.get('ver')) || null
  const [estado, setEstado] = useState('todos')
  const [retenciones, setRetenciones] = useState(false)

  const columnas: DataTableColumn<Liquidacion>[] = [
    { header: 'Liquidación', cell: ({ row }) => <span className="font-medium">{row.original.numero}</span> },
    {
      header: 'Vendedor',
      cell: ({ row: { original: l } }) => (
        <div className="grid leading-tight">
          <span>{l.vendedor_nombre}</span>
          <span className="text-muted-foreground text-xs">{l.vendedor_num_doc}</span>
        </div>
      ),
    },
    { id: 'fecha', header: 'Emisión', sortKey: 'fecha_emision', cell: ({ row }) => formatFecha(row.original.fecha_emision) },
    { id: 'total', header: 'Total', cell: ({ row }) => <span className="tabular-nums">{formatMoneda(row.original.total)}</span> },
    {
      id: 'neto',
      header: 'Neto al vendedor',
      cell: ({ row }) => <span className="tabular-nums">{row.original.neto === null ? '—' : formatMoneda(row.original.neto)}</span>,
    },
    {
      id: 'estado',
      header: 'SUNAT',
      cell: ({ row }) => (
        <Badge variant={ESTADOS_LIQUIDACION[row.original.sunat_estado].variante}>{ESTADOS_LIQUIDACION[row.original.sunat_estado].titulo}</Badge>
      ),
    },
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
        titulo="Liquidaciones de compra"
        descripcion="Compras a personas sin RUC: usted emite el comprobante, retiene el IGV y la renta y paga el neto al vendedor."
        acciones={
          <>
            {puede('reportes.tributarios') && (
              <Button variant="outline" onClick={() => setRetenciones(true)}>
                Retenciones (617)
              </Button>
            )}
            {puede('compras.crear') && (
              <Button asChild>
                <Link to="/compras/liquidaciones/nueva">
                  <PlusIcon />
                  Nueva liquidación
                </Link>
              </Button>
            )}
          </>
        }
      />
      <DataTable
        queryKey={liquidacionesKeys.lista}
        fetcher={liquidacionesApi.listar}
        columns={columnas}
        defaultSort="-id"
        buscador="Buscar por número (L001-5), vendedor o DNI…"
        filtros={{ sunat_estado: estado === 'todos' ? undefined : estado }}
        vacio="Todavía no hay liquidaciones de compra."
        toolbar={
          <Select value={estado} onValueChange={setEstado}>
            <SelectTrigger className="w-40" aria-label="Estado en SUNAT">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="todos">Todos</SelectItem>
              {(Object.keys(ESTADOS_LIQUIDACION) as EstadoLiquidacion[]).map((e) => (
                <SelectItem key={e} value={e}>
                  {ESTADOS_LIQUIDACION[e].titulo}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        }
      />
      {retenciones && <RetencionesDialog onCerrar={() => setRetenciones(false)} />}
      {ver && <LiquidacionDialog key={ver} id={ver} onCerrar={() => setParams({}, { replace: true })} />}
    </>
  )
}
