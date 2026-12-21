import { useState } from 'react'
import { Link } from 'react-router'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { DownloadIcon, FileTextIcon, Loader2Icon, PencilIcon, SendIcon } from 'lucide-react'
import { toast } from 'sonner'
import { abrirPdf, cobradoPorMetodo, corregible, enCurso, ESTADOS_SUNAT, FACTURA, guardarArchivo, resumenEnCurso, TIPOS_COMPROBANTE, ventasApi, ventasKeys, type Comprobante } from './api'
import { ResumenTotales } from './ResumenTotales'
import { cajaKeys, METODOS } from '@/features/caja/api'
import { useSesion } from '@/features/auth/sesion-context'
import { inventarioKeys } from '@/features/inventario/api'
import { ConfirmDialog } from '@/components/shared/ConfirmDialog'
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Skeleton } from '@/components/ui/skeleton'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { mensajeError } from '@/lib/errors'
import { formatCantidad, formatFecha, formatFechaHora, formatMoneda } from '@/lib/format'

export function ComprobanteDialog({ id, onCerrar }: { id: number; onCerrar: () => void }) {
  const q = useQuery({
    queryKey: ventasKeys.detalle(id),
    queryFn: () => ventasApi.ver(id),
    refetchInterval: ({ state }) => (state.data && enCurso(state.data) ? 4000 : false),
  })
  const c = q.data

  return (
    <Dialog open onOpenChange={(v) => !v && onCerrar()}>
      <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-3xl">
        <DialogHeader>
          <DialogTitle className="flex flex-wrap items-center gap-2">
            {c ? `${TIPOS_COMPROBANTE[c.tipo_comprobante]} ${c.numero}` : 'Comprobante'}
            {c && <Badge variant={ESTADOS_SUNAT[c.sunat_estado].variante}>{ESTADOS_SUNAT[c.sunat_estado].titulo}</Badge>}
          </DialogTitle>
          <DialogDescription>
            {c ? [formatFechaHora(c.created_at), c.sucursal?.nombre, c.almacen?.nombre, c.usuario?.name].filter(Boolean).join(' · ') : 'Cargando…'}
          </DialogDescription>
        </DialogHeader>
        {c ? (
          <Detalle c={c} />
        ) : q.error ? (
          <Alert variant="destructive">
            <AlertDescription>{mensajeError(q.error)}</AlertDescription>
          </Alert>
        ) : (
          <Skeleton className="h-48" />
        )}
      </DialogContent>
    </Dialog>
  )
}

function Detalle({ c }: { c: Comprobante }) {
  const { puede } = useSesion()
  const queryClient = useQueryClient()
  const [descargando, setDescargando] = useState<string | null>(null)
  const refrescar = () => queryClient.invalidateQueries({ queryKey: ventasKeys.todo })

  const enviar = useMutation({
    mutationFn: () => ventasApi.enviar(c.id),
    onSuccess: () => toast.success('Envío solicitado.'),
    onError: (e) => toast.error(mensajeError(e)),
    onSettled: refrescar,
  })

  const verPdf = async (formato: string) => {
    setDescargando(formato)
    try {
      await abrirPdf(c.id, formato)
    } catch (e) {
      toast.error(mensajeError(e))
    } finally {
      setDescargando(null)
    }
  }

  const descargar = async (archivo: 'xml' | 'cdr') => {
    setDescargando(archivo)
    try {
      guardarArchivo(await ventasApi.archivo(c.id, archivo), archivo === 'cdr' ? `R-${c.numero}.zip` : `${c.numero}.xml`)
    } catch (e) {
      toast.error(mensajeError(e))
    } finally {
      setDescargando(null)
    }
  }

  // Una boleta enviada en resumen no tiene XML ni CDR propios: son los del resumen.
  const deResumen = c.envio_modo === 'resumen' || !!c.resumen
  const diferencia = c.api_total !== null && Number(c.api_total) !== Number(c.total)
  const enviable = c.estado === 'emitido' && c.sunat_estado !== 'aceptado' && c.sunat_estado !== 'anulado' && !(c.sunat_estado === 'pendiente' && c.resumen && resumenEnCurso(c.resumen))
  const boletaEnEspera = enviable && c.tipo_comprobante !== FACTURA && c.sunat_estado === 'pendiente' && c.envio_modo !== 'individual'
  const icono = (k: string, otro: React.ReactNode) => (descargando === k ? <Loader2Icon className="animate-spin" /> : otro)

  return (
    <div className="grid min-w-0 gap-4 text-sm">
      {c.envio_modo === 'resumen' && c.sunat_estado === 'pendiente' && (
        <Alert>
          <AlertDescription>
            {c.resumen && resumenEnCurso(c.resumen)
              ? 'Está en un resumen diario en proceso.'
              : 'Se enviará en el resumen diario de esta noche. También puede enviarla ahora por separado.'}
          </AlertDescription>
        </Alert>
      )}
      {c.envio_error && (
        <Alert variant={c.sunat_estado === 'error' ? 'destructive' : 'default'}>
          <AlertTitle>{c.sunat_estado === 'error' ? 'No se pudo enviar' : 'Se reintentará automáticamente'}</AlertTitle>
          <AlertDescription>{c.envio_error}</AlertDescription>
        </Alert>
      )}
      {c.sunat_mensaje && (
        <Alert variant={c.sunat_estado === 'rechazado' ? 'destructive' : 'default'}>
          <AlertTitle>Respuesta de SUNAT{c.sunat_codigo && ` (${c.sunat_codigo})`}</AlertTitle>
          <AlertDescription>{[c.sunat_mensaje, ...(c.sunat_notas ?? [])].join(' ')}</AlertDescription>
        </Alert>
      )}
      {diferencia && (
        <Alert variant="destructive">
          <AlertTitle>El total no coincide con la API</AlertTitle>
          <AlertDescription>
            Aquí es {formatMoneda(c.total)} y en la API {formatMoneda(c.api_total ?? 0)}. Avise al soporte del sistema antes de seguir emitiendo.
          </AlertDescription>
        </Alert>
      )}

      <div className="flex flex-wrap gap-2">
        {c.api_id !== null && (
          <>
            <Button size="sm" variant="outline" disabled={!!descargando} onClick={() => verPdf('a4')}>
              {icono('a4', <FileTextIcon />)} PDF A4
            </Button>
            <Button size="sm" variant="outline" disabled={!!descargando} onClick={() => verPdf('ticket-80')}>
              {icono('ticket-80', <FileTextIcon />)} Ticket 80 mm
            </Button>
          </>
        )}
        {c.api_id !== null && !deResumen && (
          <Button size="sm" variant="outline" disabled={!!descargando} onClick={() => descargar('xml')}>
            {icono('xml', <DownloadIcon />)} XML
          </Button>
        )}
        {c.sunat_estado === 'aceptado' && !deResumen && (
          <Button size="sm" variant="outline" disabled={!!descargando} onClick={() => descargar('cdr')}>
            {icono('cdr', <DownloadIcon />)} CDR
          </Button>
        )}
        {enviable && puede('facturacion.enviar') && (
          <Button size="sm" disabled={enviar.isPending} onClick={() => enviar.mutate()}>
            {enviar.isPending ? <Loader2Icon className="animate-spin" /> : <SendIcon />}
            {enCurso(c) ? 'Actualizar estado' : c.sunat_estado === 'pendiente' ? 'Enviar a SUNAT' : 'Reintentar envío'}
          </Button>
        )}
        {corregible(c) && puede('ventas.corregir') && puede('ventas.crear') && (
          <Button size="sm" variant="outline" asChild>
            <Link to={`/ventas/comprobantes/${c.id}/corregir`}>
              <PencilIcon />
              Corregir
            </Link>
          </Button>
        )}
        {(corregible(c) || boletaEnEspera) && puede('ventas.anular') && (
          <ConfirmDialog
            trigger={
              <Button size="sm" variant="destructive">
                Anular venta
              </Button>
            }
            titulo={`¿Anular ${c.numero}?`}
            descripcion="SUNAT no lo aceptó. Se devolverá el stock, lo cobrado saldrá de su caja y el número quedará sin usar. Esta acción no se puede deshacer."
            textoConfirmar="Anular"
            destructivo
            onConfirmar={async () => {
              try {
                await ventasApi.anular(c.id)
                toast.success('Venta anulada.')
                queryClient.invalidateQueries({ queryKey: inventarioKeys.todo })
                queryClient.invalidateQueries({ queryKey: cajaKeys.todo })
              } catch (e) {
                toast.error(mensajeError(e))
              }
              await refrescar()
            }}
          />
        )}
      </div>

      <div>
        <p className="font-medium">{c.cliente_nombre}</p>
        <p className="text-muted-foreground">{[c.cliente_num_doc, c.cliente_direccion].filter(Boolean).join(' · ')}</p>
        {c.observacion && <p className="mt-1">{c.observacion}</p>}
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
            {c.items?.map((i) => (
              <TableRow key={i.id}>
                <TableCell className="whitespace-normal">
                  {i.descripcion} <span className="text-muted-foreground font-mono text-xs">{i.codigo}</span>
                  {Number(i.descuento) > 0 && <span className="text-muted-foreground block text-xs">Descuento {formatMoneda(i.descuento)} sin IGV</span>}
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

      <div className="grid items-start gap-4 sm:grid-cols-2">
        <div>
          <p className="font-medium">{c.forma_pago === 'credito' ? 'Al crédito' : 'Al contado'}</p>
          {cobradoPorMetodo(c).map((p) => (
            <p key={p.metodo} className="text-muted-foreground tabular-nums">
              {METODOS[p.metodo]}: {formatMoneda(p.monto)}
              {p.referencia && ` · op. ${p.referencia}`}
            </p>
          ))}
          {c.cuotas?.map((q) => (
            <p key={q.id} className="text-muted-foreground tabular-nums">
              Cuota {q.numero}: {formatMoneda(q.monto)} · vence {formatFecha(q.fecha_pago)}
            </p>
          ))}
        </div>
        <ResumenTotales t={c} />
      </div>
    </div>
  )
}
