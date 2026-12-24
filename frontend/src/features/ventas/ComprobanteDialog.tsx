import { useState } from 'react'
import { mostrarDocumento } from '@/features/documentos/visor'
import { Link } from 'react-router'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { DownloadIcon, FileTextIcon, Loader2Icon, MailIcon, PencilIcon, PrinterIcon, SendIcon, TruckIcon } from 'lucide-react'
import { Input } from '@/components/ui/input'
import { Field, FieldDescription, FieldLabel } from '@/components/ui/field'
import { toast } from 'sonner'
import { BajaDialog } from './BajaDialog'
import { ConvertirDialog } from './ConvertirDialog'
import { DevolucionDialog, NotaCreditoDialog } from './NotaCreditoDialog'
import { NotaDebitoDialog } from './NotaDebitoDialog'
import {
  BOLETA,
  FACTURA,
  cobradoPorMetodo,
  corregible,
  enCurso,
  enPlazoDeBaja,
  ESTADOS_SUNAT,
  guardarArchivo,
  NOTA_CREDITO,
  NOTA_DEBITO,
  NOTA_VENTA,
  noAceptado,
  resumenEnCurso,
  TIPOS_COMPROBANTE,
  ventasApi,
  ventasKeys,
  type Comprobante,
} from './api'
import { RegistroApi } from './RegistroApi'
import { ResumenTotales } from './ResumenTotales'
import { cajaKeys, METODOS } from '@/features/caja/api'
import { useSesion } from '@/features/auth/sesion-context'
import { inventarioKeys } from '@/features/inventario/api'
import { ConfirmDialog } from '@/components/shared/ConfirmDialog'
import { DataTable, type DataTableColumn } from '@/components/shared/DataTable'
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Skeleton } from '@/components/ui/skeleton'
import { mensajeError } from '@/lib/errors'
import { formatCantidad, formatFecha, formatFechaHora, formatMoneda } from '@/lib/format'

export function ComprobanteDialog({ id, onCerrar }: { id: number; onCerrar: () => void }) {
  const q = useQuery({
    queryKey: ventasKeys.detalle(id),
    queryFn: () => ventasApi.ver(id),
    refetchInterval: ({ state }) => (state.data && (enCurso(state.data) || (state.data.baja && resumenEnCurso(state.data.baja))) ? 4000 : false),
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
  const [dandoBaja, setDandoBaja] = useState(false)
  const [abierto, setAbierto] = useState<'nota' | 'debito' | 'devolucion' | 'convertir' | null>(null)
  const [descargando, setDescargando] = useState<string | null>(null)
  const refrescar = () => queryClient.invalidateQueries({ queryKey: ventasKeys.todo })

  const enviar = useMutation({
    mutationFn: () => ventasApi.enviar(c.id),
    onSuccess: () => toast.success('Envío solicitado.'),
    onError: (e) => toast.error(mensajeError(e)),
    onSettled: refrescar,
  })

  const devolver = useMutation({
    mutationFn: () => ventasApi.devolver(c.id),
    onSuccess: () => {
      toast.success('Devolución registrada en su caja.')
      queryClient.invalidateQueries({ queryKey: cajaKeys.todo })
    },
    onError: (e) => toast.error(mensajeError(e)),
    onSettled: refrescar,
  })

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
  const notaVenta = c.tipo_comprobante === NOTA_VENTA && c.estado === 'emitido'
  const enviable =
    c.sunat_estado !== 'interno' &&
    c.estado === 'emitido' &&
    c.sunat_estado !== 'aceptado' &&
    c.sunat_estado !== 'anulado' &&
    !(c.sunat_estado === 'pendiente' && c.resumen && resumenEnCurso(c.resumen))
  const boletaEnEspera = enviable && c.tipo_comprobante === BOLETA && c.sunat_estado === 'pendiente' && c.envio_modo !== 'individual'
  const esNota = c.tipo_comprobante === NOTA_CREDITO || c.tipo_comprobante === NOTA_DEBITO
  const notas = c.notas?.filter((n) => n.estado === 'emitido') ?? []
  const aceptado = c.estado === 'emitido' && c.sunat_estado === 'aceptado' && !esNota
  // Las notas de facturas se dan de baja como la factura; el servidor explica si una no se puede.
  const anulable = (aceptado && notas.length === 0) || (esNota && c.estado === 'emitido' && c.sunat_estado === 'aceptado' && c.numero.startsWith('F'))
  const acreditado = notas.filter((n) => n.tipo_comprobante === NOTA_CREDITO).reduce((s, n) => s + Number(n.total), 0)
  const porDevolver = cobradoPorMetodo(c)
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
      {c.baja && c.baja.estado !== 'aceptado' && (
        <Alert variant={resumenEnCurso(c.baja) ? 'default' : 'destructive'}>
          <AlertTitle>{resumenEnCurso(c.baja) ? 'Baja en proceso' : 'SUNAT no anuló este comprobante'}</AlertTitle>
          <AlertDescription>
            {c.baja.envio_error ?? c.baja.sunat_mensaje ?? 'Esperando la respuesta de SUNAT. La venta sigue vigente hasta entonces.'}
          </AlertDescription>
        </Alert>
      )}
      {c.estado === 'anulado' && porDevolver.length > 0 && (
        <Alert>
          <AlertTitle>Falta devolver el dinero</AlertTitle>
          <AlertDescription>
            {porDevolver.map((p) => `${METODOS[p.metodo]} ${formatMoneda(p.monto)}`).join(' · ')}. Saldrá de su turno de caja.
          </AlertDescription>
        </Alert>
      )}
      {/* Anulada sin llegar a la API: ya no hay nada que registrar ni reintentar. */}
      {c.tipo_comprobante === NOTA_VENTA && !(c.estado === 'anulado' && c.nota_venta_api_id == null) && (
        <RegistroApi
          registrado={c.nota_venta_api_id != null}
          error={c.nota_venta_api_error}
          puedeReintentar={c.estado === 'emitido' && puede('cotizaciones.crear')}
          reintentar={() => ventasApi.registrarNotaVenta(c.id)}
          invalidar={[ventasKeys.todo]}
        />
      )}
      {aceptado && notas.length === 0 && !enPlazoDeBaja(c) && puede('facturacion.bajas') && (
        <p className="text-muted-foreground text-xs">Pasaron más de 7 días: ya no se puede dar de baja, solo con nota de crédito.</p>
      )}
      {diferencia && (
        <Alert variant="destructive">
          <AlertTitle>El total no coincide con la API</AlertTitle>
          <AlertDescription>
            Aquí es {formatMoneda(c.total, c.moneda)} y en la API {formatMoneda(c.api_total ?? 0, c.moneda)}. Avise al soporte del sistema antes de seguir
            emitiendo.
          </AlertDescription>
        </Alert>
      )}

      <div className="flex flex-wrap gap-2">
        {c.nota_venta !== null && c.nota_venta_api_id != null && (
          <Button size="sm" variant="outline" onClick={() => mostrarDocumento({ tipo: 'nota_venta', id: c.id })}>
            <FileTextIcon />
            {c.tipo_comprobante === NOTA_VENTA ? 'Ver PDF' : `PDF de NV-${c.nota_venta}`}
          </Button>
        )}
        {c.tipo_comprobante === NOTA_VENTA && c.nota_venta_api_id == null && (
          <Button size="sm" variant="outline" asChild>
            <Link to={`/ventas/notas-venta/${c.id}/imprimir`} target="_blank">
              <PrinterIcon />
              Imprimir
            </Link>
          </Button>
        )}
        {(c.tipo_comprobante === FACTURA || c.tipo_comprobante === BOLETA) &&
          c.tercero_id !== null &&
          c.estado === 'emitido' &&
          !['rechazado', 'anulado'].includes(c.sunat_estado) &&
          puede('guias.crear') && (
            <Button size="sm" variant="outline" asChild>
              <Link to={`/ventas/guias/nueva?venta=${c.id}`}>
                <TruckIcon />
                Guía de remisión
              </Link>
            </Button>
          )}
        {notaVenta && puede('ventas.crear') && (
          <Button size="sm" onClick={() => setAbierto('convertir')}>
            Convertir en boleta o factura
          </Button>
        )}
        {abierto === 'convertir' && <ConvertirDialog c={c} onCerrar={() => setAbierto(null)} />}
        {c.api_id !== null && c.estado === 'emitido' && !['rechazado', 'anulado'].includes(c.sunat_estado) && <CorreoDialog c={c} />}
        {c.api_id !== null && (
          <Button size="sm" variant="outline" onClick={() => mostrarDocumento({ tipo: 'venta', id: c.id })}>
            <FileTextIcon /> Ver PDF
          </Button>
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
        {aceptado && acreditado < Number(c.total) && !(c.baja && resumenEnCurso(c.baja)) && puede('ventas.anular') && (
          <Button size="sm" variant="outline" onClick={() => setAbierto('nota')}>
            Nota de crédito
          </Button>
        )}
        {abierto === 'nota' && <NotaCreditoDialog c={c} onCerrar={() => setAbierto(null)} />}
        {aceptado && c.tercero_id !== null && !(c.baja && resumenEnCurso(c.baja)) && puede('ventas.crear') && (
          <Button size="sm" variant="outline" onClick={() => setAbierto('debito')}>
            Nota de débito
          </Button>
        )}
        {abierto === 'debito' && <NotaDebitoDialog c={c} onCerrar={() => setAbierto(null)} />}
        {Number(c.por_devolver ?? 0) > 0 && puede('ventas.anular') && (
          <Button size="sm" onClick={() => setAbierto('devolucion')}>
            Devolver {formatMoneda(c.por_devolver ?? 0, c.moneda)}
          </Button>
        )}
        {abierto === 'devolucion' && (
          <DevolucionDialog
            c={c}
            onCerrar={() => {
              setAbierto(null)
              queryClient.invalidateQueries({ queryKey: cajaKeys.todo })
            }}
          />
        )}
        {anulable && enPlazoDeBaja(c) && !(c.baja && resumenEnCurso(c.baja) && c.baja.estado !== 'sin_respuesta') && puede('facturacion.bajas') && (
          <Button size="sm" variant="destructive" onClick={() => setDandoBaja(true)}>
            Dar de baja
          </Button>
        )}
        {dandoBaja && <BajaDialog c={c} onCerrar={() => setDandoBaja(false)} />}
        {c.estado === 'anulado' && porDevolver.length > 0 && puede('ventas.anular') && (
          <Button size="sm" disabled={devolver.isPending} onClick={() => devolver.mutate()}>
            {devolver.isPending && <Loader2Icon className="animate-spin" />}
            Registrar devolución
          </Button>
        )}
        {(noAceptado(c) || boletaEnEspera || notaVenta) && puede('ventas.anular') && (
          <ConfirmDialog
            trigger={
              <Button size="sm" variant="destructive">
                Anular venta
              </Button>
            }
            titulo={`¿Anular ${c.numero}?`}
            descripcion={`${notaVenta ? '' : 'SUNAT no lo aceptó. '}${esNota ? 'La nota queda sin efecto' : 'Se devolverá el stock, lo cobrado saldrá de su caja'} y el número quedará sin usar. Esta acción no se puede deshacer.`}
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
        {c.cotizacion && (
          <p className="mt-1">
            De la{' '}
            <Link to={`/ventas/cotizaciones?ver=${c.cotizacion.id}`} className="font-medium underline">
              cotización {c.cotizacion.numero}
            </Link>
          </p>
        )}
        {c.afectado && (
          <p className="mt-1">
            Modifica {TIPOS_COMPROBANTE[c.afectado.tipo_comprobante].toLowerCase()}{' '}
            <Link to={`/ventas/comprobantes?ver=${c.afectado.id}`} className="font-medium underline">
              {c.afectado.numero}
            </Link>
            : {c.des_motivo}
          </p>
        )}
        {c.es_anticipo && (
          <p className="mt-1">
            Comprobante de anticipo.
            {c.aplicaciones?.map((a) => (
              <span key={a.id}>
                {' '}
                Descontado {formatMoneda(a.monto, c.moneda)} en{' '}
                <Link to={`/ventas/comprobantes?ver=${a.comprobante.id}`} className="font-medium underline">
                  {a.comprobante.numero}
                </Link>
                .
              </span>
            ))}
          </p>
        )}
        {c.anticipos_aplicados?.map((a) => (
          <p key={a.id} className="mt-1">
            Descuenta el anticipo{' '}
            <Link to={`/ventas/comprobantes?ver=${a.anticipo.id}`} className="font-medium underline">
              {a.anticipo.numero}
            </Link>{' '}
            por {formatMoneda(a.monto, c.moneda)}.
          </p>
        ))}
        {(c.guias ?? []).filter((g) => g.sunat_estado !== 'descartado').length > 0 && (
          <p className="mt-1">
            {c.guias!.some((g) => g.en_factura) ? 'Guías de remisión: ' : 'Despachada con las guías '}
            {c
              .guias!.filter((g) => g.sunat_estado !== 'descartado')
              .map((g, i) => (
                <span key={g.id}>
                  {i > 0 && ', '}
                  {puede('guias.ver') ? (
                    <Link to={`/ventas/guias?ver=${g.id}`} className="font-medium underline">
                      {g.numero}
                    </Link>
                  ) : (
                    g.numero
                  )}
                </span>
              ))}
            .
          </p>
        )}
        {notas.map((n) => (
          <p key={n.id} className="mt-1">
            {TIPOS_COMPROBANTE[n.tipo_comprobante]}{' '}
            <Link to={`/ventas/comprobantes?ver=${n.id}`} className="font-medium underline">
              {n.numero}
            </Link>{' '}
            por {formatMoneda(n.total, c.moneda)} · {ESTADOS_SUNAT[n.sunat_estado].titulo}
          </p>
        ))}
        {c.nota_venta && c.tipo_comprobante !== NOTA_VENTA && <p className="mt-1">Antes fue la nota de venta NV-{c.nota_venta}.</p>}
        {c.observacion && <p className="mt-1">{c.observacion}</p>}
      </div>

      <div className="min-w-0">
        <DataTable
          datos={c.items ?? []}
          porPagina={false}
          columns={
            [
              {
                id: 'producto',
                header: 'Producto',
                cell: ({ row: { original: i } }) => (
                  <div className="whitespace-normal">
                    {i.descripcion} <span className="text-muted-foreground font-mono text-xs">{i.codigo}</span>
                    {Number(i.descuento) > 0 && (
                      <span className="text-muted-foreground block text-xs">Descuento {formatMoneda(i.descuento, c.moneda)} sin IGV</span>
                    )}
                  </div>
                ),
              },
              {
                id: 'cantidad',
                header: 'Cantidad',
                alinear: 'derecha',
                cell: ({ row: { original: i } }) => (
                  <span className="tabular-nums">
                    {formatCantidad(i.cantidad)} {i.unidad}
                  </span>
                ),
              },
              {
                id: 'precio',
                header: 'Precio',
                alinear: 'derecha',
                cell: ({ row }) => <span className="tabular-nums">{formatMoneda(row.original.precio_unitario, c.moneda)}</span>,
              },
              {
                id: 'total',
                header: 'Total',
                alinear: 'derecha',
                cell: ({ row }) => <span className="tabular-nums">{formatMoneda(row.original.total, c.moneda)}</span>,
              },
            ] satisfies DataTableColumn<NonNullable<Comprobante['items']>[number]>[]
          }
        />
      </div>

      <div className="grid items-start gap-4 sm:grid-cols-2">
        <div>
          <p className="font-medium">
            {c.forma_pago === 'credito' ? 'Al crédito' : 'Al contado'}
            {c.moneda === 'USD' && <span className="text-muted-foreground font-normal"> · en dólares, tipo de cambio {c.tipo_cambio}</span>}
            {c.forma_pago === 'credito' && c.tipo_comprobante !== NOTA_CREDITO && puede('cuentas.ver') && (
              <Link to={`/cuentas/cobrar?ver=${c.id}`} className="ml-2 font-normal underline">
                Ver cuenta
              </Link>
            )}
          </p>
          {cobradoPorMetodo(c).map((p) => (
            <p key={p.metodo} className="text-muted-foreground tabular-nums">
              {METODOS[p.metodo]}: {formatMoneda(p.monto)}
              {p.referencia && ` · op. ${p.referencia}`}
            </p>
          ))}
          {c.cuotas?.map((q) => (
            <p key={q.id} className="text-muted-foreground tabular-nums">
              Cuota {q.numero}: {formatMoneda(q.monto, c.moneda)} · vence {formatFecha(q.fecha_pago)}
            </p>
          ))}
        </div>
        <ResumenTotales t={c} moneda={c.moneda} />
      </div>
    </div>
  )
}

/** Envía el PDF (y el XML y CDR si existen) al cliente, por el servidor de correo del sistema. */
function CorreoDialog({ c }: { c: Comprobante }) {
  const [abierto, setAbierto] = useState(false)
  const [email, setEmail] = useState('')
  const m = useMutation({
    mutationFn: () => ventasApi.enviarCorreo(c.id, email.trim()),
    onSuccess: (mensaje) => {
      toast.success(mensaje)
      setAbierto(false)
    },
    onError: (e) => toast.error(mensajeError(e)),
  })
  return (
    <>
      <Button
        size="sm"
        variant="outline"
        onClick={() => {
          setEmail(c.cliente_email ?? '')
          setAbierto(true)
        }}
      >
        <MailIcon />
        Enviar por correo
      </Button>
      <Dialog open={abierto} onOpenChange={setAbierto}>
        <DialogContent className="sm:max-w-sm">
          <DialogHeader>
            <DialogTitle>Enviar {c.numero}</DialogTitle>
            <DialogDescription>Con el PDF y, si la API los tiene, el XML y el CDR.</DialogDescription>
          </DialogHeader>
          <form
            className="grid gap-4"
            onSubmit={(e) => {
              e.preventDefault()
              m.mutate()
            }}
          >
            <Field>
              <FieldLabel htmlFor="correo-comprobante">Correo</FieldLabel>
              <Input
                placeholder="cliente@correo.com"
                id="correo-comprobante"
                type="email"
                autoComplete="off"
                required
                value={email}
                onChange={(e) => setEmail(e.target.value)}
              />
              {!c.cliente_email && c.tercero_id !== null && <FieldDescription>El cliente no tiene correo en su ficha.</FieldDescription>}
            </Field>
            <Button type="submit" disabled={m.isPending || email.trim() === ''}>
              {m.isPending ? <Loader2Icon className="animate-spin" /> : <SendIcon />}
              Enviar
            </Button>
          </form>
        </DialogContent>
      </Dialog>
    </>
  )
}
