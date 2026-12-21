import { useRef, useState } from 'react'
import { Link } from 'react-router'
import type { ConsultaInicial } from '@/features/ventas/ConsultaCpePage'
import { useForm, useWatch } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { z } from 'zod'
import { PagarVariasDialog } from './PagarVariasDialog'
import { comprasApi, comprasKeys, ESTADOS_RETENCION, EXCLUSIONES_RETENCION, TIPOS_COMPRA, type CompraDetalle, type Retencion } from './api'
import { cajaKeys, METODOS, type Metodo } from '@/features/caja/api'
import { inventarioKeys } from '@/features/inventario/api'
import { useSesion } from '@/features/auth/sesion-context'
import { CampoSelect, CampoTexto } from '@/components/shared/Campos'
import { FormDialog } from '@/components/shared/FormDialog'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Skeleton } from '@/components/ui/skeleton'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { mensajeError } from '@/lib/errors'
import { formatCantidad, formatCosto, formatFecha, formatFechaHora, formatMoneda } from '@/lib/format'
import { nuevaIdempotencyKey } from '@/lib/http'

export function CompraDialog({ id, onCerrar }: { id: number; onCerrar: () => void }) {
  const { puede } = useSesion()
  const [abierto, setAbierto] = useState<'pago' | 'varias' | 'anular' | null>(null)
  const q = useQuery({ queryKey: comprasKeys.detalle(id), queryFn: () => comprasApi.ver(id), staleTime: 0 })
  const c = q.data

  if (c && abierto === 'pago') return <PagoDialog c={c} onCerrar={() => setAbierto(null)} />
  if (c && abierto === 'varias')
    return <PagarVariasDialog proveedor={{ id: c.tercero_id, nombre: c.proveedor_nombre }} inicial={c.id} onCerrar={() => setAbierto(null)} />
  if (c && abierto === 'anular') return <AnularDialog c={c} onCerrar={() => setAbierto(null)} />

  const conImportes = c?.total !== undefined
  return (
    <Dialog open onOpenChange={(v) => !v && onCerrar()}>
      <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-3xl">
        <DialogHeader>
          <DialogTitle>{c ? `${TIPOS_COMPRA[c.tipo_comprobante]} ${c.numero}` : 'Compra'}</DialogTitle>
          <DialogDescription>{c ? `${c.proveedor_nombre} · ${c.proveedor_num_doc}` : 'Cargando…'}</DialogDescription>
        </DialogHeader>
        {q.error ? (
          <Alert variant="destructive">
            <AlertDescription>{mensajeError(q.error)}</AlertDescription>
          </Alert>
        ) : !c ? (
          <Skeleton className="h-48" />
        ) : (
          <div className="grid min-w-0 gap-4 text-sm">
            {c.estado === 'anulada' && (
              <Alert variant="destructive">
                <AlertDescription>Anulada: {c.motivo_anulacion}</AlertDescription>
              </Alert>
            )}
            <div className="flex flex-wrap items-center justify-between gap-2">
              <p>
                Emitida el {formatFecha(c.fecha_emision)} ·{' '}
                {c.forma_pago === 'credito' ? `al crédito, vence el ${formatFecha(c.fecha_vencimiento)}` : 'al contado'} · {c.almacen.nombre}
              </p>
              {c.estado === 'registrada' && (
                <div className="flex gap-2">
                  {puede('facturacion.consultas') && ['01', '03', '07', '08'].includes(c.tipo_comprobante) && c.total !== undefined && (
                    <Button size="sm" variant="outline" asChild>
                      <Link
                        to="/facturacion/consultas"
                        state={
                          {
                            ruc_emisor: c.proveedor_num_doc,
                            tipo_doc: c.tipo_comprobante as '01',
                            serie: c.numero.split('-')[0],
                            correlativo: String(Number(c.numero.split('-')[1])),
                            fecha_emision: c.fecha_emision.slice(0, 10),
                            monto: Number(c.total).toFixed(2),
                          } satisfies ConsultaInicial
                        }
                      >
                        Verificar en SUNAT
                      </Link>
                    </Button>
                  )}
                  {puede('compras.anular') && (
                    <Button size="sm" variant="outline" onClick={() => setAbierto('anular')}>
                      Anular
                    </Button>
                  )}
                  {Number(c.saldo ?? 0) > 0 && puede('cuentas.pagar') && (
                    <>
                      <Button size="sm" variant="outline" onClick={() => setAbierto('varias')}>
                        Pagar con otras facturas
                      </Button>
                      <Button size="sm" onClick={() => setAbierto('pago')}>
                        Registrar pago
                      </Button>
                    </>
                  )}
                </div>
              )}
            </div>
            <div className="min-w-0 rounded-lg border">
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>Producto</TableHead>
                    <TableHead className="text-right">Cantidad</TableHead>
                    {conImportes && (
                      <>
                        <TableHead className="text-right">Costo unit.</TableHead>
                        <TableHead className="text-right">Total</TableHead>
                      </>
                    )}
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
                      {conImportes && (
                        <>
                          <TableCell className="text-right tabular-nums">{formatCosto(i.costo_unitario)}</TableCell>
                          <TableCell className="text-right tabular-nums">{formatMoneda(i.total ?? 0)}</TableCell>
                        </>
                      )}
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </div>
            {conImportes && (
              <div className="grid gap-1 tabular-nums sm:justify-self-end sm:text-right">
                <p className="text-muted-foreground">
                  Gravado {formatMoneda(c.gravadas ?? 0)} · No gravado {formatMoneda(c.no_gravadas ?? 0)} · IGV {formatMoneda(c.igv ?? 0)}
                  {Number(c.redondeo ?? 0) !== 0 && ` · Redondeo ${formatMoneda(c.redondeo ?? 0)}`}
                </p>
                <p>
                  Total <strong>{formatMoneda(c.total ?? 0)}</strong>
                  {c.estado === 'registrada' && (Number(c.saldo ?? 0) > 0 ? ` · se debe ${formatMoneda(c.saldo ?? 0)}` : ' · pagada')}
                </p>
                <p className="text-muted-foreground text-xs">{c.credito_fiscal ? 'Costo sin IGV: se usa como crédito fiscal.' : 'El costo incluye el IGV.'}</p>
              </div>
            )}
            {(c.pagos?.length ?? 0) > 0 && (
              <div className="grid gap-1">
                <p className="font-medium">Pagos</p>
                {c.pagos?.map((m) => (
                  <p key={m.id} className="text-muted-foreground tabular-nums">
                    {formatFechaHora(m.created_at)} · {METODOS[m.metodo]} · {m.tipo === 'ingreso' ? 'devuelto ' : ''}
                    {formatMoneda(m.monto)}
                    {m.referencia && ` · op. ${m.referencia}`}
                    {m.usuario && ` · ${m.usuario.name}`}
                  </p>
                ))}
              </div>
            )}
            {(c.retenciones?.length ?? 0) > 0 && <Retenciones lista={c.retenciones ?? []} compraId={c.id} />}
            {(c.observacion || c.usuario || c.orden) && (
              <p className="text-muted-foreground">
                {c.observacion} {c.usuario && `Registrada por ${c.usuario.name}.`}
                {c.orden && (puede('compras.ordenes') ? (
                  <>
                    {' '}
                    Atiende la orden{' '}
                    <Link to={`/compras/ordenes?ver=${c.orden.id}`} className="underline">
                      {c.orden.codigo}
                    </Link>
                    .
                  </>
                ) : ` Atiende la orden ${c.orden.codigo}.`)}
              </p>
            )}
          </div>
        )}
      </DialogContent>
    </Dialog>
  )
}

function PagoDialog({ c, onCerrar }: { c: CompraDetalle; onCerrar: () => void }) {
  const queryClient = useQueryClient()
  const clave = useRef({ datos: '', valor: '' })
  const saldo = c.saldo ?? '0'
  const schema = z.object({
    metodo: z.string(),
    monto: z
      .string()
      .trim()
      .regex(/^\d{1,9}(\.\d{1,2})?$/, 'Use hasta 2 decimales.')
      .refine((v) => Number(v) > 0, 'Debe ser mayor que cero.')
      .refine((v) => Number(v) <= Number(saldo), `Se debe ${formatMoneda(saldo)}.`),
    referencia: z.string().trim().max(50),
    sin_retencion: z.string(),
  })
  const form = useForm<z.infer<typeof schema>>({
    resolver: zodResolver(schema),
    defaultValues: { metodo: 'transferencia', monto: saldo, referencia: '', sin_retencion: RETENER },
  })
  const [monto, sinRetencion] = useWatch({ control: form.control, name: ['monto', 'sin_retencion'] })
  const tasa = c.retencion && sinRetencion === RETENER ? Number(c.retencion) : 0
  const retenido = Math.round(Number(monto || 0) * tasa) / 100

  return (
    <FormDialog
      form={form}
      queryKey={comprasKeys.todo}
      titulo={`Pagar ${c.numero}`}
      descripcion={`Se debe ${formatMoneda(saldo)} a ${c.proveedor_nombre}. El pago sale de su turno de caja.`}
      onCerrar={onCerrar}
      guardar={async (v) => {
        // Reintentar lo mismo conserva la clave: no se paga dos veces.
        const datos = JSON.stringify(v)
        if (clave.current.datos !== datos) clave.current = { datos, valor: nuevaIdempotencyKey() }
        await comprasApi.pagar(
          c.id,
          { metodo: v.metodo as Metodo, monto: v.monto, referencia: v.referencia || null, sin_retencion: v.sin_retencion === RETENER ? null : v.sin_retencion },
          clave.current.valor,
        )
        queryClient.invalidateQueries({ queryKey: cajaKeys.todo })
      }}
    >
      <CampoTexto control={form.control} name="monto" label="Monto (S/)" inputMode="decimal" autoComplete="off" autoFocus />
      <CampoSelect control={form.control} name="metodo" label="Medio" opciones={Object.entries(METODOS).map(([value, label]) => ({ value, label }))} />
      <CampoTexto control={form.control} name="referencia" label="N.º de operación (opcional)" maxLength={50} className="sm:col-span-2" />
      {c.retencion && (
        <>
          <CampoSelect
            control={form.control}
            name="sin_retencion"
            label="Retención"
            className="sm:col-span-2"
            opciones={[
              { value: RETENER, label: `Retener ${Number(c.retencion)}% (régimen general)` },
              ...Object.entries(EXCLUSIONES_RETENCION).map(([value, label]) => ({ value, label: `No retener: ${label.toLowerCase()}` })),
            ]}
          />
          {tasa > 0 && (
            <Alert className="sm:col-span-2">
              <AlertDescription>
                Se cancelan {formatMoneda(monto || 0)} de la factura: se entregan {formatMoneda(Number(monto || 0) - retenido)} al proveedor y se retienen{' '}
                {formatMoneda(retenido)}. Se emitirá el comprobante de retención y se enviará a SUNAT.
              </AlertDescription>
            </Alert>
          )}
        </>
      )}
    </FormDialog>
  )
}

const RETENER = 'retener'

function Retenciones({ lista, compraId }: { lista: Retencion[]; compraId: number }) {
  const queryClient = useQueryClient()
  const reintentar = useMutation({
    mutationFn: comprasApi.reintentarRetencion,
    onSuccess: () => toast.success('Retención enviada de nuevo.'),
    onError: (e) => toast.error(mensajeError(e)),
    onSettled: () => queryClient.invalidateQueries({ queryKey: comprasKeys.detalle(compraId) }),
  })
  const pdf = async (id: number) => {
    try {
      await comprasApi.pdfRetencion(id)
    } catch (e) {
      toast.error(mensajeError(e))
    }
  }
  return (
    <div className="grid gap-1">
      <p className="font-medium">Comprobantes de retención</p>
      {lista.map((r) => (
        <div key={r.id} className="flex flex-wrap items-center justify-between gap-2">
          <div className="grid leading-tight">
            <span className="tabular-nums">
              {r.numero} · {formatFecha(r.fecha_emision)} · {Number(r.porcentaje)}% de {formatMoneda(r.importe)} = <strong>{formatMoneda(r.monto)}</strong>
            </span>
            <span className={r.sunat_estado === 'error' || r.sunat_estado === 'rechazado' ? 'text-destructive text-xs' : 'text-muted-foreground text-xs'}>
              {ESTADOS_RETENCION[r.sunat_estado]}
              {(r.envio_error || r.sunat_mensaje) && `: ${r.envio_error ?? r.sunat_mensaje}`}
            </span>
          </div>
          <div className="flex gap-2">
            {r.sunat_estado === 'error' && r.api_id === null && (
              <Button size="sm" variant="outline" disabled={reintentar.isPending} onClick={() => reintentar.mutate(r.id)}>
                Reintentar
              </Button>
            )}
            {r.api_id !== null && (
              <Button size="sm" variant="outline" onClick={() => pdf(r.id)}>
                PDF
              </Button>
            )}
          </div>
        </div>
      ))}
    </div>
  )
}

const anularSchema = z.object({ motivo: z.string().trim().min(3, 'Explique el motivo.').max(250) })

function AnularDialog({ c, onCerrar }: { c: CompraDetalle; onCerrar: () => void }) {
  const queryClient = useQueryClient()
  const form = useForm<z.infer<typeof anularSchema>>({ resolver: zodResolver(anularSchema), defaultValues: { motivo: '' } })
  return (
    <FormDialog
      form={form}
      queryKey={comprasKeys.todo}
      titulo={`Anular compra ${c.numero}`}
      descripcion="Se retirará el stock que entró y lo pagado volverá a su turno de caja. No se puede deshacer; si fue un error, regístrela de nuevo."
      onCerrar={onCerrar}
      guardar={async ({ motivo }) => {
        await comprasApi.anular(c.id, motivo)
        queryClient.invalidateQueries({ queryKey: cajaKeys.todo })
        queryClient.invalidateQueries({ queryKey: inventarioKeys.todo })
      }}
    >
      <CampoTexto control={form.control} name="motivo" label="Motivo" maxLength={250} className="sm:col-span-2" autoFocus />
    </FormDialog>
  )
}
