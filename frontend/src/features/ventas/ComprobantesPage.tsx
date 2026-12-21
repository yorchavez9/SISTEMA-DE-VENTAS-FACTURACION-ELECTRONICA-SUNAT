import { useMemo, useState } from 'react'
import { Link, useSearchParams } from 'react-router'
import { EyeIcon, PlusIcon } from 'lucide-react'
import { enCurso, ESTADOS_SUNAT, TIPOS_COMPROBANTE, ventasApi, ventasKeys, type Comprobante, type EstadoSunat } from './api'
import { ComprobanteDialog } from './ComprobanteDialog'
import { useSesion } from '@/features/auth/sesion-context'
import { DataTable, type DataTableColumn } from '@/components/shared/DataTable'
import { PageHeader } from '@/components/shared/PageHeader'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { formatFecha, formatMoneda } from '@/lib/format'

const TODOS = 'todos'
const estados = Object.entries(ESTADOS_SUNAT) as [EstadoSunat, (typeof ESTADOS_SUNAT)[EstadoSunat]][]

export function EstadoBadge({ estado }: { estado: EstadoSunat }) {
  return <Badge variant={ESTADOS_SUNAT[estado].variante}>{ESTADOS_SUNAT[estado].titulo}</Badge>
}

export function ComprobantesPage() {
  const { puede } = useSesion()
  const [params, setParams] = useSearchParams()
  const [tipo, setTipo] = useState(TODOS)
  const [estado, setEstado] = useState(TODOS)
  const [desde, setDesde] = useState('')
  const [hasta, setHasta] = useState('')
  const ver = Number(params.get('ver')) || null
  const abrir = (id: number | null) => setParams(id ? { ver: String(id) } : {}, { replace: true })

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
      { id: 'total', header: 'Total', sortKey: 'total', cell: ({ row }) => <span className="tabular-nums">{formatMoneda(row.original.total)}</span> },
      { id: 'estado', header: 'SUNAT', cell: ({ row }) => <EstadoBadge estado={row.original.sunat_estado} /> },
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
      <PageHeader titulo="Comprobantes" descripcion="Facturas y boletas emitidas, con su estado en SUNAT." />
      <DataTable
        queryKey={ventasKeys.lista}
        fetcher={ventasApi.listar}
        columns={columns}
        defaultSort="-id"
        buscador="Buscar por número o cliente…"
        refrescarSi={enCurso}
        filtros={{
          tipo: tipo === TODOS ? undefined : tipo,
          sunat_estado: estado === TODOS ? undefined : estado,
          desde: desde || undefined,
          hasta: hasta || undefined,
        }}
        toolbar={
          <>
            <Select value={tipo} onValueChange={setTipo}>
              <SelectTrigger className="w-40" aria-label="Tipo de comprobante">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value={TODOS}>Todos los tipos</SelectItem>
                {Object.entries(TIPOS_COMPROBANTE).map(([valor, titulo]) => (
                  <SelectItem key={valor} value={valor}>
                    {titulo}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
            <Select value={estado} onValueChange={setEstado}>
              <SelectTrigger className="w-44" aria-label="Estado en SUNAT">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value={TODOS}>Todos los estados</SelectItem>
                {estados.map(([valor, e]) => (
                  <SelectItem key={valor} value={valor}>
                    {e.titulo}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
            <Input type="date" className="w-40" aria-label="Desde" value={desde} onChange={(e) => setDesde(e.target.value)} />
            <Input type="date" className="w-40" aria-label="Hasta" value={hasta} onChange={(e) => setHasta(e.target.value)} />
            {puede('ventas.crear') && (
              <Button asChild className="ml-auto">
                <Link to="/ventas/nueva">
                  <PlusIcon />
                  Nueva venta
                </Link>
              </Button>
            )}
          </>
        }
      />
      {ver && <ComprobanteDialog key={ver} id={ver} onCerrar={() => abrir(null)} />}
    </>
  )
}
