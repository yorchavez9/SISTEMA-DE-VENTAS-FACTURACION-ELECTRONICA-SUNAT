import { useMemo, useState } from 'react'
import { inventarioApi, inventarioKeys, MOTIVOS, TIPOS, type Almacen, type Movimiento, type StockProducto, type TipoOperacion } from './api'
import { useSesion } from '@/features/auth/sesion-context'
import { DataTable, type DataTableColumn } from '@/components/shared/DataTable'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { formatCantidad, formatCosto, formatFechaHora } from '@/lib/format'

interface Props {
  producto: StockProducto
  almacenes: Almacen[]
  almacenInicial?: number
  onCerrar: () => void
}

export function KardexDialog({ producto, almacenes, almacenInicial, onCerrar }: Props) {
  const { puede } = useSesion()
  const verCostos = puede('productos.ver_costos')
  const [almacen, setAlmacen] = useState(String(almacenInicial ?? producto.stocks[0]?.almacen_id ?? almacenes[0]?.id ?? ''))
  const [desde, setDesde] = useState('')
  const [hasta, setHasta] = useState('')

  const columns = useMemo<DataTableColumn<Movimiento>[]>(() => {
    const cantidad = (tipo: Movimiento['tipo']): DataTableColumn<Movimiento> => ({
      id: tipo,
      header: tipo === 'entrada' ? 'Entrada' : 'Salida',
      cell: ({ row: { original: m } }) => <span className="tabular-nums">{m.tipo === tipo ? formatCantidad(m.cantidad) : ''}</span>,
    })
    const costo = (id: 'costo_unitario' | 'costo_total' | 'saldo_costo_promedio', header: string): DataTableColumn<Movimiento> => ({
      id,
      header,
      cell: ({ row }) => <span className="tabular-nums">{formatCosto(row.original[id])}</span>,
    })
    return [
      { id: 'fecha', header: 'Fecha', cell: ({ row }) => formatFechaHora(row.original.created_at) },
      {
        id: 'detalle',
        header: 'Detalle',
        cell: ({ row: { original: m } }) => (
          <div className="grid max-w-56 leading-tight whitespace-normal">
            <span>
              {TIPOS[m.motivo as TipoOperacion]?.titulo ?? MOTIVOS[m.motivo] ?? m.motivo}
              {m.documento && ` N.º ${m.documento.numero}`}
            </span>
            <span className="text-muted-foreground text-xs">{[m.documento?.observacion, m.usuario?.name].filter(Boolean).join(' · ')}</span>
          </div>
        ),
      },
      cantidad('entrada'),
      cantidad('salida'),
      { id: 'saldo', header: 'Saldo', cell: ({ row }) => <strong className="tabular-nums">{formatCantidad(row.original.saldo_cantidad)}</strong> },
      ...(verCostos ? [costo('costo_unitario', 'Costo unit.'), costo('costo_total', 'Costo total'), costo('saldo_costo_promedio', 'Promedio')] : []),
    ]
  }, [verCostos])

  return (
    <Dialog open onOpenChange={(v) => !v && onCerrar()}>
      <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-5xl">
        <DialogHeader>
          <DialogTitle>Kardex · {producto.nombre}</DialogTitle>
          <DialogDescription>
            {producto.sku} · {producto.unidad}. Del movimiento más reciente al más antiguo.
          </DialogDescription>
        </DialogHeader>
        <div className="min-w-0">
          <DataTable
            queryKey={inventarioKeys.kardex}
            fetcher={inventarioApi.kardex}
            columns={columns}
            buscador={false}
            vacio="Sin movimientos en este almacén y fechas."
            filtros={{ producto_id: producto.id, almacen_id: Number(almacen), desde: desde || undefined, hasta: hasta || undefined }}
            toolbar={
              <>
                <Select value={almacen} onValueChange={setAlmacen}>
                  <SelectTrigger className="w-52" aria-label="Almacén">
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    {almacenes.map((a) => (
                      <SelectItem key={a.id} value={String(a.id)}>
                        {a.nombre}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
                <Input type="date" className="w-40" aria-label="Desde" value={desde} max={hasta || undefined} onChange={(e) => setDesde(e.target.value)} />
                <Input type="date" className="w-40" aria-label="Hasta" value={hasta} min={desde || undefined} onChange={(e) => setHasta(e.target.value)} />
              </>
            }
          />
        </div>
      </DialogContent>
    </Dialog>
  )
}
