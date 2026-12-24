import { useState } from 'react'
import { Link, useSearchParams } from 'react-router'
import { EyeIcon, PlusIcon } from 'lucide-react'
import { CompraDialog } from './CompraDialog'
import { comprasApi, comprasKeys, TIPOS_COMPRA, type Compra } from './api'
import { useSesion } from '@/features/auth/sesion-context'
import { DataTable, type DataTableColumn } from '@/components/shared/DataTable'
import { PageHeader } from '@/components/shared/PageHeader'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { formatFecha, formatMoneda } from '@/lib/format'

export function ComprasPage() {
  const { puede } = useSesion()
  const [params, setParams] = useSearchParams()
  const ver = Number(params.get('ver')) || null
  const [tipo, setTipo] = useState('todos')

  const columnas: DataTableColumn<Compra>[] = [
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
    { id: 'almacen', header: 'Almacén', cell: ({ row }) => row.original.almacen.nombre },
    {
      id: 'total',
      header: 'Total',
      cell: ({ row: { original: c } }) => (
        <span className="flex items-center gap-2 tabular-nums">
          {c.total === undefined ? '-' : formatMoneda(c.total)}
          {c.estado === 'anulada' && <Badge variant="destructive">Anulada</Badge>}
        </span>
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
        titulo="Compras"
        descripcion="Comprobantes de proveedores. Al registrarlos entra el stock y se actualiza el costo."
        acciones={
          puede('compras.crear') && (
            <Button asChild>
              <Link to="/compras/nueva">
                <PlusIcon />
                Registrar compra
              </Link>
            </Button>
          )
        }
      />
      <DataTable
        queryKey={comprasKeys.lista}
        fetcher={comprasApi.listar}
        columns={columnas}
        defaultSort="-id"
        buscador="Buscar por número o proveedor…"
        filtros={{ tipo: tipo === 'todos' ? undefined : tipo }}
        vacio="Todavía no hay compras."
        toolbar={
          <Select value={tipo} onValueChange={setTipo}>
            <SelectTrigger className="w-44" aria-label="Tipo de comprobante">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="todos">Todos los tipos</SelectItem>
              {Object.entries(TIPOS_COMPRA).map(([value, label]) => (
                <SelectItem key={value} value={value}>
                  {label}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        }
      />
      {ver && <CompraDialog key={ver} id={ver} onCerrar={() => setParams({}, { replace: true })} />}
    </>
  )
}
