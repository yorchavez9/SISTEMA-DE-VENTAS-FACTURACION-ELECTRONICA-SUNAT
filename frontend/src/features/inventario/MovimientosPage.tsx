import { useMemo, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router'
import { ChevronDownIcon, EyeIcon, PlusIcon, TruckIcon } from 'lucide-react'
import { inventarioApi, inventarioKeys, TIPOS, type Almacen, type Operacion, type TipoOperacion } from './api'
import { OperacionDialog } from './OperacionDialog'
import { useSesion } from '@/features/auth/sesion-context'
import { DataTable, type DataTableColumn } from '@/components/shared/DataTable'
import { PageHeader } from '@/components/shared/PageHeader'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { mensajeError } from '@/lib/errors'
import { formatCantidad, formatCosto, formatFechaHora } from '@/lib/format'

const TODOS = 'todos'
const tipos = Object.entries(TIPOS) as [TipoOperacion, (typeof TIPOS)[TipoOperacion]][]

export function MovimientosPage() {
  const { puede } = useSesion()
  const [tipo, setTipo] = useState(TODOS)
  const [nueva, setNueva] = useState<TipoOperacion>()
  const [detalle, setDetalle] = useState<Operacion>()
  const almacenes = useQuery({ queryKey: inventarioKeys.almacenes, queryFn: inventarioApi.almacenes })
  const permitidos = tipos.filter(([, t]) => puede(t.permiso))

  const columns = useMemo<DataTableColumn<Operacion>[]>(
    () => [
      { id: 'numero', header: 'N.º', sortKey: 'numero', cell: ({ row }) => <span className="font-mono text-xs">{row.original.numero}</span> },
      { id: 'fecha', header: 'Fecha', cell: ({ row }) => formatFechaHora(row.original.created_at) },
      { id: 'tipo', header: 'Tipo', cell: ({ row }) => <Badge variant="secondary">{TIPOS[row.original.tipo].titulo}</Badge> },
      {
        id: 'almacen',
        header: 'Almacén',
        cell: ({ row: { original: o } }) => (o.destino ? `${o.almacen.nombre} → ${o.destino.nombre}` : o.almacen.nombre),
      },
      {
        id: 'observacion',
        header: 'Motivo',
        cell: ({ row }) => <span className="block max-w-64 truncate">{row.original.observacion ?? '-'}</span>,
      },
      { id: 'usuario', header: 'Usuario', cell: ({ row }) => row.original.usuario?.name ?? '-' },
      {
        id: 'acciones',
        header: '',
        cell: ({ row: { original: o } }) => (
          <Button variant="ghost" size="icon-sm" aria-label={`Ver operación ${o.numero}`} onClick={() => setDetalle(o)}>
            <EyeIcon />
          </Button>
        ),
      },
    ],
    [],
  )

  return (
    <>
      <PageHeader titulo="Ajustes y transferencias" descripcion="Entradas, salidas, conteos y traslados entre almacenes." />
      <DataTable
        queryKey={inventarioKeys.operaciones}
        fetcher={inventarioApi.operaciones}
        columns={columns}
        defaultSort="-numero"
        buscador="Buscar por número o motivo…"
        filtros={{ tipo: tipo === TODOS ? undefined : tipo }}
        toolbar={
          <>
            <Select value={tipo} onValueChange={setTipo}>
              <SelectTrigger className="w-48" aria-label="Tipo de operación">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value={TODOS}>Todos los tipos</SelectItem>
                {tipos.map(([valor, t]) => (
                  <SelectItem key={valor} value={valor}>
                    {t.titulo}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
            {permitidos.length > 0 && (
              <DropdownMenu>
                <DropdownMenuTrigger asChild>
                  <Button className="ml-auto" disabled={!almacenes.data}>
                    <PlusIcon />
                    Nueva operación
                    <ChevronDownIcon />
                  </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end" className="w-72">
                  {permitidos.map(([valor, t]) => (
                    <DropdownMenuItem key={valor} onSelect={() => setNueva(valor)}>
                      <div className="grid leading-tight">
                        <span>{t.titulo}</span>
                        <span className="text-muted-foreground text-xs">{t.ayuda}</span>
                      </div>
                    </DropdownMenuItem>
                  ))}
                </DropdownMenuContent>
              </DropdownMenu>
            )}
          </>
        }
      />
      {nueva && almacenes.data && <OperacionDialog tipo={nueva} almacenes={almacenes.data} onCerrar={() => setNueva(undefined)} />}
      {detalle && <DetalleDialog operacion={detalle} almacenes={almacenes.data ?? []} onCerrar={() => setDetalle(undefined)} />}
    </>
  )
}

function DetalleDialog({ operacion: o, almacenes, onCerrar }: { operacion: Operacion; almacenes: Almacen[]; onCerrar: () => void }) {
  const { puede } = useSesion()
  const verCostos = puede('productos.ver_costos')
  const q = useQuery({ queryKey: [...inventarioKeys.operaciones, 'detalle', o.id], queryFn: () => inventarioApi.operacion(o.id) })
  // Una transferencia tiene dos movimientos por producto: basta mostrar la salida.
  const movimientos = q.data?.movimientos?.filter((m) => o.tipo !== 'transferencia' || m.tipo === 'salida')
  // Entre establecimientos distintos, el traslado necesita guía de remisión.
  const sucursal = (id?: number) => almacenes.find((a) => a.id === id)?.sucursal.id
  const conGuia = o.tipo === 'transferencia' && o.destino !== null && sucursal(o.almacen.id) !== sucursal(o.destino.id) && puede('guias.crear')

  return (
    <Dialog open onOpenChange={(v) => !v && onCerrar()}>
      <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-2xl">
        <DialogHeader>
          <DialogTitle>
            {TIPOS[o.tipo].titulo} N.º {o.numero}
          </DialogTitle>
          <DialogDescription>
            {[formatFechaHora(o.created_at), o.destino ? `${o.almacen.nombre} → ${o.destino.nombre}` : o.almacen.nombre, o.usuario?.name, o.observacion]
              .filter(Boolean)
              .join(' · ')}
          </DialogDescription>
        </DialogHeader>
        {conGuia && (
          <Button size="sm" variant="outline" className="justify-self-start" asChild>
            <Link to={`/ventas/guias/nueva?transferencia=${o.id}`}>
              <TruckIcon />
              Guía de remisión
            </Link>
          </Button>
        )}
        {q.error ? (
          <Alert variant="destructive">
            <AlertDescription>{mensajeError(q.error)}</AlertDescription>
          </Alert>
        ) : !movimientos ? (
          <Skeleton className="h-24" />
        ) : movimientos.length === 0 ? (
          <p className="text-muted-foreground text-sm">El conteo coincidió con el sistema: no hubo diferencias.</p>
        ) : (
          <div className="min-w-0">
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Producto</TableHead>
                  <TableHead>Cantidad</TableHead>
                  {verCostos && <TableHead>Costo unit.</TableHead>}
                  {verCostos && <TableHead>Costo total</TableHead>}
                </TableRow>
              </TableHeader>
              <TableBody>
                {movimientos.map((m) => (
                  <TableRow key={m.id}>
                    <TableCell className="whitespace-normal">
                      {m.producto?.nombre} <span className="text-muted-foreground font-mono text-xs">{m.producto?.sku}</span>
                    </TableCell>
                    <TableCell className="tabular-nums">
                      {o.tipo === 'transferencia' ? '' : m.tipo === 'entrada' ? '+' : '−'}
                      {formatCantidad(m.cantidad)} {m.producto?.unidad}
                    </TableCell>
                    {verCostos && <TableCell className="tabular-nums">{formatCosto(m.costo_unitario)}</TableCell>}
                    {verCostos && <TableCell className="tabular-nums">{formatCosto(m.costo_total)}</TableCell>}
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </div>
        )}
      </DialogContent>
    </Dialog>
  )
}
