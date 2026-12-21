import { useState } from 'react'
import { Link, useSearchParams } from 'react-router'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { PlusIcon, PrinterIcon } from 'lucide-react'
import { toast } from 'sonner'
import { cotizacionesApi, SITUACIONES, ventasKeys, type Cotizacion, type Situacion } from './api'
import { ResumenTotales } from './ResumenTotales'
import { useSesion } from '@/features/auth/sesion-context'
import { ConfirmDialog } from '@/components/shared/ConfirmDialog'
import { DataTable, type DataTableColumn } from '@/components/shared/DataTable'
import { PageHeader } from '@/components/shared/PageHeader'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { mensajeError } from '@/lib/errors'
import { formatCantidad, formatFecha, formatMoneda } from '@/lib/format'

const EstadoCotizacion = ({ s }: { s: Situacion }) => <Badge variant={SITUACIONES[s].variante}>{SITUACIONES[s].titulo}</Badge>

export function CotizacionesPage() {
  const { puede } = useSesion()
  const [params, setParams] = useSearchParams()
  const ver = Number(params.get('ver')) || null
  const [situacion, setSituacion] = useState('todas')

  const columnas: DataTableColumn<Cotizacion>[] = [
    { id: 'numero', header: 'N.º', sortKey: 'numero', cell: ({ row }) => <span className="font-medium">{row.original.numero}</span> },
    {
      header: 'Cliente',
      cell: ({ row: { original: c } }) => (
        <div className="grid leading-tight">
          <span>{c.cliente_nombre}</span>
          {c.tercero_id && <span className="text-muted-foreground text-xs">{c.cliente_num_doc}</span>}
        </div>
      ),
    },
    { id: 'fecha', header: 'Fecha', cell: ({ row }) => formatFecha(row.original.fecha) },
    { id: 'valida', header: 'Válida hasta', sortKey: 'valida_hasta', cell: ({ row }) => formatFecha(row.original.valida_hasta) },
    { id: 'total', header: 'Total', sortKey: 'total', cell: ({ row }) => <span className="tabular-nums">{formatMoneda(row.original.total)}</span> },
    { id: 'situacion', header: 'Estado', cell: ({ row }) => <EstadoCotizacion s={row.original.situacion} /> },
    {
      id: 'acciones',
      header: '',
      cell: ({ row }) => (
        <Button variant="outline" size="sm" onClick={() => setParams({ ver: String(row.original.id) }, { replace: true })}>
          Ver
        </Button>
      ),
    },
  ]

  return (
    <>
      <PageHeader
        titulo="Cotizaciones"
        descripcion="Propuestas de precio. No reservan stock ni van a SUNAT."
        acciones={
          puede('cotizaciones.crear') && (
            <Button asChild>
              <Link to="/ventas/cotizaciones/nueva">
                <PlusIcon />
                Nueva cotización
              </Link>
            </Button>
          )
        }
      />
      <DataTable
        queryKey={ventasKeys.cotizaciones}
        fetcher={cotizacionesApi.listar}
        columns={columnas}
        defaultSort="-numero"
        buscador="Buscar por número o cliente…"
        filtros={{ situacion: situacion === 'todas' ? undefined : situacion }}
        vacio="No hay cotizaciones."
        toolbar={
          <Select value={situacion} onValueChange={setSituacion}>
            <SelectTrigger className="w-40" aria-label="Estado">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="todas">Todas</SelectItem>
              {Object.entries(SITUACIONES).map(([value, s]) => (
                <SelectItem key={value} value={value}>
                  {s.titulo}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        }
      />
      {ver && <CotizacionDialog key={ver} id={ver} onCerrar={() => setParams({}, { replace: true })} />}
    </>
  )
}

function CotizacionDialog({ id, onCerrar }: { id: number; onCerrar: () => void }) {
  const { puede } = useSesion()
  const queryClient = useQueryClient()
  const q = useQuery({ queryKey: ventasKeys.cotizacion(id), queryFn: () => cotizacionesApi.ver(id), staleTime: 0 })
  const estado = useMutation({
    mutationFn: (e: 'pendiente' | 'aceptada' | 'descartada') => cotizacionesApi.estado(id, e),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ventasKeys.cotizaciones })
      queryClient.invalidateQueries({ queryKey: ventasKeys.cotizacion(id) })
      toast.success('Guardado.')
    },
    onError: (e) => toast.error(mensajeError(e)),
  })
  const c = q.data
  const abierta = c && c.situacion !== 'facturada' && c.situacion !== 'descartada'
  const vigente = abierta && c.situacion !== 'vencida'

  return (
    <Dialog open onOpenChange={(v) => !v && onCerrar()}>
      <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-3xl">
        <DialogHeader>
          <DialogTitle>Cotización {c?.numero}</DialogTitle>
          <DialogDescription>{c ? `${c.cliente_nombre} · válida hasta el ${formatFecha(c.valida_hasta)}` : 'Cargando…'}</DialogDescription>
        </DialogHeader>
        {q.error ? (
          <Alert variant="destructive">
            <AlertDescription>{mensajeError(q.error)}</AlertDescription>
          </Alert>
        ) : !c ? (
          <Skeleton className="h-48" />
        ) : (
          <div className="grid min-w-0 gap-4 text-sm">
            <div className="flex flex-wrap items-center gap-2">
              <EstadoCotizacion s={c.situacion} />
              {c.comprobante && (
                <Link to={`/ventas/comprobantes?ver=${c.comprobante.id}`} className="font-medium underline">
                  {c.comprobante.numero}
                </Link>
              )}
              <span className="flex-1" />
              <Button size="sm" variant="outline" asChild>
                <Link to={`/ventas/cotizaciones/${c.id}/imprimir`} target="_blank">
                  <PrinterIcon />
                  Imprimir o PDF
                </Link>
              </Button>
              {abierta && puede('cotizaciones.editar') && (
                <Button size="sm" variant="outline" asChild>
                  <Link to={`/ventas/cotizaciones/${c.id}/editar`}>{vigente ? 'Editar' : 'Renovar'}</Link>
                </Button>
              )}
              {vigente && puede('cotizaciones.editar') && (
                <Button
                  size="sm"
                  variant="outline"
                  disabled={estado.isPending}
                  onClick={() => estado.mutate(c.situacion === 'aceptada' ? 'pendiente' : 'aceptada')}
                >
                  {c.situacion === 'aceptada' ? 'Volver a pendiente' : 'El cliente aceptó'}
                </Button>
              )}
              {abierta && puede('cotizaciones.anular') && (
                <ConfirmDialog
                  trigger={
                    <Button size="sm" variant="outline">
                      Descartar
                    </Button>
                  }
                  titulo={`¿Descartar la cotización ${c.numero}?`}
                  descripcion="Ya no se podrá editar ni facturar. Esta acción no se puede deshacer."
                  textoConfirmar="Descartar"
                  destructivo
                  onConfirmar={() => estado.mutateAsync('descartada').catch(() => {})}
                />
              )}
              {vigente && puede('ventas.crear') && (
                <Button size="sm" asChild>
                  <Link to={`/ventas/nueva?cotizacion=${c.id}`}>Facturar</Link>
                </Button>
              )}
            </div>
            <div className="min-w-0 rounded-lg border">
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>Producto</TableHead>
                    <TableHead className="text-right">Cantidad</TableHead>
                    <TableHead className="text-right">Precio</TableHead>
                    <TableHead className="text-right">Total</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {c.items.map((i) => (
                    <TableRow key={i.id}>
                      <TableCell>
                        <div className="grid leading-tight">
                          <span>{i.descripcion}</span>
                          <span className="text-muted-foreground font-mono text-xs">{i.codigo}</span>
                        </div>
                      </TableCell>
                      <TableCell className="text-right tabular-nums">
                        {formatCantidad(i.cantidad)} {i.unidad}
                      </TableCell>
                      <TableCell className="text-right tabular-nums">{formatMoneda(i.precio_unitario)}</TableCell>
                      <TableCell className="text-right tabular-nums">{formatMoneda(i.total)}</TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </div>
            <div className="sm:w-64 sm:justify-self-end">
              <ResumenTotales t={{ ...c, detraccion: null }} />
            </div>
            {c.condiciones && <p className="whitespace-pre-line">{c.condiciones}</p>}
          </div>
        )}
      </DialogContent>
    </Dialog>
  )
}
