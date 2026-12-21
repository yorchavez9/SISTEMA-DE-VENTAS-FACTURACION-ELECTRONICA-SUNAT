import { useMemo, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { DownloadIcon, EyeIcon, Loader2Icon, RefreshCwIcon, SendIcon } from 'lucide-react'
import { toast } from 'sonner'
import { ESTADOS_SUNAT, guardarArchivo, resumenEnCurso, resumenesApi, ventasKeys, type EstadoResumen, type Resumen } from './api'
import { ConfirmDialog } from '@/components/shared/ConfirmDialog'
import { DataTable, type DataTableColumn } from '@/components/shared/DataTable'
import { PageHeader } from '@/components/shared/PageHeader'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Skeleton } from '@/components/ui/skeleton'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { mensajeError } from '@/lib/errors'
import { formatFecha, formatFechaHora, formatMoneda } from '@/lib/format'

function Estado({ estado }: { estado: EstadoResumen }) {
  const e = estado === 'sin_respuesta' ? { titulo: 'Sin respuesta', variante: 'outline' as const } : ESTADOS_SUNAT[estado]
  return <Badge variant={e.variante}>{e.titulo}</Badge>
}

const boletas = (n: number) => `${n} ${n === 1 ? 'boleta' : 'boletas'}`

export function ResumenesPage() {
  const queryClient = useQueryClient()
  const [detalle, setDetalle] = useState<number | null>(null)
  const pendientes = useQuery({ queryKey: [...ventasKeys.resumenes, 'pendientes'], queryFn: resumenesApi.pendientes, staleTime: 0 })

  const columns = useMemo<DataTableColumn<Resumen>[]>(
    () => [
      { id: 'fecha', header: 'Boletas del', sortKey: 'fecha_resumen', cell: ({ row }) => formatFecha(row.original.fecha_resumen) },
      { id: 'cantidad', header: 'Cantidad', cell: ({ row }) => boletas(row.original.cantidad) },
      { id: 'total', header: 'Total', cell: ({ row }) => <span className="tabular-nums">{formatMoneda(row.original.total)}</span> },
      { id: 'generado', header: 'Generado', sortKey: 'id', cell: ({ row }) => formatFechaHora(row.original.created_at) },
      { id: 'usuario', header: 'Por', cell: ({ row }) => row.original.usuario?.name ?? 'Automático' },
      { id: 'estado', header: 'SUNAT', cell: ({ row }) => <Estado estado={row.original.estado} /> },
      {
        id: 'acciones',
        header: '',
        cell: ({ row: { original: r } }) => (
          <Button variant="ghost" size="icon-sm" aria-label={`Ver resumen del ${formatFecha(r.fecha_resumen)}`} onClick={() => setDetalle(r.id)}>
            <EyeIcon />
          </Button>
        ),
      },
    ],
    [],
  )

  return (
    <>
      <PageHeader titulo="Resúmenes diarios" descripcion="Cada noche a las 23:30 se envían juntas las boletas marcadas para resumen." />
      <Card>
        <CardHeader>
          <CardTitle>Boletas por enviar</CardTitle>
        </CardHeader>
        <CardContent className="grid gap-2 text-sm">
          {pendientes.error ? (
            <Alert variant="destructive">
              <AlertDescription>{mensajeError(pendientes.error)}</AlertDescription>
            </Alert>
          ) : !pendientes.data ? (
            <Skeleton className="h-10" />
          ) : pendientes.data.length === 0 ? (
            <p className="text-muted-foreground">No hay boletas esperando un resumen.</p>
          ) : (
            pendientes.data.map((p) => (
              <div key={p.fecha} className="flex flex-wrap items-center justify-between gap-2 rounded-lg border p-3">
                <span>
                  <strong>{formatFecha(p.fecha)}</strong> · {boletas(p.cantidad)} · {formatMoneda(p.total)}
                </span>
                {p.vencido ? (
                  <Badge variant="destructive">Fuera del plazo de 7 días</Badge>
                ) : (
                  <ConfirmDialog
                    trigger={
                      <Button size="sm" variant="outline">
                        <SendIcon />
                        Enviar ahora
                      </Button>
                    }
                    titulo={`¿Enviar el resumen del ${formatFecha(p.fecha)}?`}
                    descripcion={`Se enviarán a SUNAT ${boletas(p.cantidad)} por ${formatMoneda(p.total)}.`}
                    textoConfirmar="Enviar"
                    onConfirmar={async () => {
                      try {
                        await resumenesApi.generar(p.fecha)
                        toast.success('Resumen generado.')
                      } catch (e) {
                        toast.error(mensajeError(e))
                      }
                      await queryClient.invalidateQueries({ queryKey: ventasKeys.todo })
                    }}
                  />
                )}
              </div>
            ))
          )}
        </CardContent>
      </Card>
      <DataTable
        queryKey={[...ventasKeys.resumenes, 'lista']}
        fetcher={resumenesApi.listar}
        columns={columns}
        defaultSort="-id"
        buscador={false}
        refrescarSi={resumenEnCurso}
        vacio="Todavía no hay resúmenes."
      />
      {detalle && <DetalleDialog id={detalle} onCerrar={() => setDetalle(null)} />}
    </>
  )
}

function DetalleDialog({ id, onCerrar }: { id: number; onCerrar: () => void }) {
  const queryClient = useQueryClient()
  const q = useQuery({
    queryKey: [...ventasKeys.resumenes, 'detalle', id],
    queryFn: () => resumenesApi.ver(id),
    refetchInterval: ({ state }) => (state.data && resumenEnCurso(state.data) ? 5000 : false),
  })
  const consultar = useMutation({
    mutationFn: () => resumenesApi.consultar(id),
    onError: (e) => toast.error(mensajeError(e)),
    onSettled: () => queryClient.invalidateQueries({ queryKey: ventasKeys.todo }),
  })
  const descargar = useMutation({
    mutationFn: (archivo: 'xml' | 'cdr') => resumenesApi.archivo(id, archivo),
    onSuccess: (blob, archivo) => guardarArchivo(blob, `${q.data?.identificador ?? `resumen-${id}`}.${archivo === 'cdr' ? 'zip' : 'xml'}`),
    onError: (e) => toast.error(mensajeError(e)),
  })
  const r = q.data

  return (
    <Dialog open onOpenChange={(v) => !v && onCerrar()}>
      <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-2xl">
        <DialogHeader>
          <DialogTitle className="flex flex-wrap items-center gap-2">
            Resumen diario {r && formatFecha(r.fecha_resumen)} {r && <Estado estado={r.estado} />}
          </DialogTitle>
          <DialogDescription>
            {r ? [r.identificador, boletas(r.cantidad), formatMoneda(r.total)].filter(Boolean).join(' · ') : 'Cargando…'}
          </DialogDescription>
        </DialogHeader>
        {q.error ? (
          <Alert variant="destructive">
            <AlertDescription>{mensajeError(q.error)}</AlertDescription>
          </Alert>
        ) : !r ? (
          <Skeleton className="h-32" />
        ) : (
          <div className="grid min-w-0 gap-4 text-sm">
            {(r.envio_error || r.sunat_mensaje) && (
              <Alert variant={r.estado === 'error' || r.estado === 'rechazado' ? 'destructive' : 'default'}>
                <AlertDescription>
                  {r.envio_error ?? r.sunat_mensaje}
                  {r.estado === 'error' && ' Las boletas quedaron libres para otro resumen.'}
                </AlertDescription>
              </Alert>
            )}
            {resumenEnCurso(r) && (
              <Button size="sm" variant="outline" className="justify-self-start" disabled={consultar.isPending} onClick={() => consultar.mutate()}>
                {consultar.isPending ? <Loader2Icon className="animate-spin" /> : <RefreshCwIcon />}
                Actualizar estado
              </Button>
            )}
            {r.estado === 'aceptado' && r.api_id !== null && (
              <div className="flex gap-2">
                {(['xml', 'cdr'] as const).map((a) => (
                  <Button key={a} size="sm" variant="outline" disabled={descargar.isPending} onClick={() => descargar.mutate(a)}>
                    <DownloadIcon />
                    {a.toUpperCase()}
                  </Button>
                ))}
              </div>
            )}
            <div className="min-w-0 rounded-lg border">
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>Boleta</TableHead>
                    <TableHead>Cliente</TableHead>
                    <TableHead className="text-right">Total</TableHead>
                    <TableHead>SUNAT</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {r.boletas?.map((b) => (
                    <TableRow key={b.id}>
                      <TableCell className="font-mono">{b.numero}</TableCell>
                      <TableCell className="max-w-56 truncate">{b.cliente_nombre}</TableCell>
                      <TableCell className="text-right tabular-nums">{formatMoneda(b.total)}</TableCell>
                      <TableCell>
                        <Badge variant={ESTADOS_SUNAT[b.sunat_estado].variante}>{ESTADOS_SUNAT[b.sunat_estado].titulo}</Badge>
                      </TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </div>
          </div>
        )}
      </DialogContent>
    </Dialog>
  )
}
