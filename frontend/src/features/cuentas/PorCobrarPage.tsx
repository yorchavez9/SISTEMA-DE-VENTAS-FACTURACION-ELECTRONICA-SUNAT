import { useRef, useState } from 'react'
import { Link, useSearchParams } from 'react-router'
import { useForm, useWatch } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { HandCoinsIcon } from 'lucide-react'
import { z } from 'zod'
import { toast } from 'sonner'
import { cobrarApi, cuentasKeys, percepcionDelCobro, TRAMOS, type CuentaDetalle, type PorCobrar } from './api'
import { AccionesTributario, EstadoTributario } from './ComprobantesTributarios'
import { cajaKeys, METODOS } from '@/features/caja/api'
import { useSesion } from '@/features/auth/sesion-context'
import { TIPOS_COMPROBANTE, ventasKeys } from '@/features/ventas/api'
import { CampoSelect, CampoTexto } from '@/components/shared/Campos'
import { DataTable, type DataTableColumn } from '@/components/shared/DataTable'
import { FormDialog } from '@/components/shared/FormDialog'
import { PageHeader } from '@/components/shared/PageHeader'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { mensajeError } from '@/lib/errors'
import { formatFecha, formatFechaHora, formatMoneda } from '@/lib/format'
import { NotaDebitoDialog } from '@/features/ventas/NotaDebitoDialog'
import { nuevaIdempotencyKey } from '@/lib/http'

export function PorCobrarPage() {
  const [params, setParams] = useSearchParams()
  const ver = Number(params.get('ver')) || null
  const [estado, setEstado] = useState('todos')
  const resumen = useQuery({ queryKey: cuentasKeys.resumen, queryFn: cobrarApi.resumen, staleTime: 0 })
  const r = resumen.data

  const columnas: DataTableColumn<PorCobrar>[] = [
    {
      header: 'Comprobante',
      cell: ({ row: { original: c } }) => (
        <div className="grid leading-tight">
          <span className="font-medium">{c.numero}</span>
          <span className="text-muted-foreground text-xs">{TIPOS_COMPROBANTE[c.tipo_comprobante]}</span>
        </div>
      ),
    },
    {
      header: 'Cliente',
      cell: ({ row: { original: c } }) => (
        <div className="grid leading-tight">
          <span>{c.cliente_nombre}</span>
          <span className="text-muted-foreground text-xs">{c.cliente_num_doc}</span>
        </div>
      ),
    },
    { id: 'emision', header: 'Emisión', sortKey: 'fecha_emision', cell: ({ row }) => formatFecha(row.original.fecha_emision) },
    { id: 'vence', header: 'Última cuota', sortKey: 'fecha_vencimiento', cell: ({ row }) => formatFecha(row.original.fecha_vencimiento) },
    { header: 'Total', cell: ({ row }) => <span className="tabular-nums">{formatMoneda(row.original.total, row.original.moneda)}</span> },
    {
      header: 'Debe',
      cell: ({ row: { original: c } }) => (
        <div className="grid leading-tight tabular-nums">
          <span className="font-medium">{formatMoneda(c.saldo, c.moneda)}</span>
          {Number(c.vencido) > 0 && <span className="text-destructive text-xs">Vencido {formatMoneda(c.vencido, c.moneda)}</span>}
        </div>
      ),
    },
    {
      id: 'acciones',
      header: '',
      cell: ({ row: { original: c } }) => (
        <Button variant="outline" size="sm" onClick={() => setParams({ ver: String(c.id) }, { replace: true })}>
          <HandCoinsIcon />
          Ver
        </Button>
      ),
    },
  ]

  return (
    <>
      <PageHeader
        titulo="Cuentas por cobrar"
        descripcion={r ? `${formatMoneda(r.total)} por cobrar · ${r.documentos} comprobantes · ${r.clientes} clientes.` : 'Ventas al crédito con saldo.'}
      />
      {resumen.error ? (
        <Alert variant="destructive">
          <AlertDescription>{mensajeError(resumen.error)}</AlertDescription>
        </Alert>
      ) : (
        <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
          {(Object.keys(TRAMOS) as (keyof typeof TRAMOS)[]).map((t) => (
            <Card key={t}>
              <CardContent className="grid gap-1">
                <span className="text-muted-foreground text-sm">{TRAMOS[t]}</span>
                <span className="text-2xl font-semibold tabular-nums">{r ? formatMoneda(r.tramos[t]) : '…'}</span>
              </CardContent>
            </Card>
          ))}
        </div>
      )}
      <DataTable
        queryKey={cuentasKeys.cobrar}
        fetcher={cobrarApi.listar}
        columns={columnas}
        defaultSort="fecha_vencimiento"
        buscador="Buscar por número o cliente…"
        filtros={{ estado: estado === 'todos' ? undefined : estado }}
        vacio="Nadie debe nada."
        toolbar={
          <Select value={estado} onValueChange={setEstado}>
            <SelectTrigger className="w-44" aria-label="Vencimiento">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="todos">Todas</SelectItem>
              <SelectItem value="vencido">Con cuotas vencidas</SelectItem>
              <SelectItem value="por_vencer">Al día</SelectItem>
            </SelectContent>
          </Select>
        }
      />
      {ver && <CuentaDialog key={ver} id={ver} onCerrar={() => setParams({}, { replace: true })} />}
    </>
  )
}

function CuentaDialog({ id, onCerrar }: { id: number; onCerrar: () => void }) {
  const { puede } = useSesion()
  const [abierto, setAbierto] = useState<'cobro' | 'mora' | null>(null)
  const q = useQuery({ queryKey: cuentasKeys.detalle(id), queryFn: () => cobrarApi.ver(id), staleTime: 0 })
  const c = q.data
  const notas = c?.notas.filter((n) => n.estado === 'emitido' && n.sunat_estado === 'aceptado') ?? []
  const vencidas = c?.cuotas.filter((x) => x.dias_atraso > 0 && Number(x.saldo) > 0) ?? []
  const mora = vencidas.length > 0 ? { dias: Math.max(...vencidas.map((x) => x.dias_atraso)), vencido: vencidas.reduce((s, x) => s + Number(x.saldo), 0) } : null
  // La mora se carga con una nota de débito sobre la factura o boleta, no sobre otra nota.
  const conMora = !!c && !!mora && c.estado === 'emitido' && ['01', '03'].includes(c.tipo_comprobante) && puede('ventas.crear')

  if (c && abierto === 'cobro') return <CobroCuenta c={c} onCerrar={() => setAbierto(null)} />
  if (c && mora && abierto === 'mora') return <NotaDebitoDialog c={c} mora={mora} onCerrar={() => setAbierto(null)} />

  return (
    <Dialog open onOpenChange={(v) => !v && onCerrar()}>
      <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-2xl">
        <DialogHeader>
          <DialogTitle>{c ? `${TIPOS_COMPROBANTE[c.tipo_comprobante]} ${c.numero}` : 'Cuenta por cobrar'}</DialogTitle>
          <DialogDescription>{c ? `${c.cliente_nombre} · ${c.cliente_num_doc}` : 'Cargando…'}</DialogDescription>
        </DialogHeader>
        {q.error ? (
          <Alert variant="destructive">
            <AlertDescription>{mensajeError(q.error)}</AlertDescription>
          </Alert>
        ) : !c ? (
          <Skeleton className="h-48" />
        ) : (
          <div className="grid min-w-0 gap-4 text-sm">
            {c.afectado && (
              <p className="text-muted-foreground">
                Cargo sobre {c.afectado}: {c.des_motivo}
              </p>
            )}
            <div className="flex flex-wrap items-center justify-between gap-2">
              <span>
                Debe <strong className="text-xl tabular-nums">{formatMoneda(Math.max(Number(c.saldo), 0), c.moneda)}</strong> de {formatMoneda(c.total, c.moneda)}
                {c.tipo_cambio && <span className="text-muted-foreground"> · tipo de cambio {c.tipo_cambio}</span>}
              </span>
              <div className="flex flex-wrap gap-2">
                {c.tercero_id && (
                  <Button size="sm" variant="outline" asChild>
                    <Link to={`/cuentas/cobrar/estado/${c.tercero_id}`} target="_blank">
                      Estado de cuenta
                    </Link>
                  </Button>
                )}
                {puede('ventas.ver') && (
                  <Button size="sm" variant="outline" asChild>
                    <Link to={`/ventas/comprobantes?ver=${c.id}`}>Ver comprobante</Link>
                  </Button>
                )}
                {conMora && (
                  <Button size="sm" variant="outline" onClick={() => setAbierto('mora')}>
                    Nota de débito por mora
                  </Button>
                )}
                {c.estado === 'emitido' && Number(c.saldo) > 0 && puede('cuentas.cobrar') && (
                  <Button size="sm" onClick={() => setAbierto('cobro')}>
                    Registrar cobro
                  </Button>
                )}
              </div>
            </div>
            {c.detraccion && <p className="text-muted-foreground">No incluye la detracción de {formatMoneda(c.detraccion.monto)}, que el cliente deposita aparte.</p>}
            {c.percepcion?.en_cobro && (
              <p className="text-muted-foreground">
                Sujeta a percepción del {Number(c.percepcion.porcentaje)}%: se cobra completa en un solo pago, el cliente paga además la percepción y se emite un
                comprobante de percepción.
              </p>
            )}
            <div className="min-w-0 rounded-lg border">
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>Cuota</TableHead>
                    <TableHead>Vence</TableHead>
                    <TableHead className="text-right">Monto</TableHead>
                    <TableHead className="text-right">Debe</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {c.cuotas.map((x) => (
                    <TableRow key={x.numero}>
                      <TableCell>{x.numero}</TableCell>
                      <TableCell>
                        {formatFecha(x.fecha_pago)} {x.dias_atraso > 0 && <Badge variant="destructive">{x.dias_atraso} días de atraso</Badge>}
                      </TableCell>
                      <TableCell className="text-right tabular-nums">{formatMoneda(x.monto, c.moneda)}</TableCell>
                      <TableCell className="text-right tabular-nums">{Number(x.saldo) === 0 ? 'Pagada' : formatMoneda(x.saldo, c.moneda)}</TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </div>
            <div className="grid gap-1">
              <p className="font-medium">Pagos</p>
              {c.cobros.length === 0 && notas.length === 0 && <p className="text-muted-foreground">Todavía no hay pagos.</p>}
              {c.cobros.map((m) => (
                <p key={m.id} className="text-muted-foreground tabular-nums">
                  {formatFechaHora(m.created_at)} · {METODOS[m.metodo]} · {m.tipo === 'egreso' ? '−' : ''}
                  {m.importe_documento !== null && c.moneda === 'USD' ? `${formatMoneda(m.importe_documento, 'USD')} (${formatMoneda(m.monto)})` : formatMoneda(m.monto)}
                  {m.referencia && ` · op. ${m.referencia}`}
                  {m.usuario && ` · ${m.usuario.name}`}
                </p>
              ))}
              {notas.map((n) => (
                <p key={n.id} className="text-muted-foreground tabular-nums">
                  Nota de crédito {n.numero} · {formatMoneda(n.total, c.moneda)}
                </p>
              ))}
            </div>
            {c.percepciones.length > 0 && (
              <div className="grid gap-2">
                <p className="font-medium">Comprobantes de percepción</p>
                {c.percepciones.map((p) => (
                  <div key={p.id} className="flex flex-wrap items-center justify-between gap-2 rounded-lg border p-2">
                    <span className="tabular-nums">
                      <span className="font-mono">{p.numero}</span> · {formatFecha(p.fecha_emision)} · {formatMoneda(p.monto)} sobre {formatMoneda(p.importe)}
                    </span>
                    <div className="flex items-center gap-2">
                      <EstadoTributario c={p} />
                      <AccionesTributario
                        c={p}
                        reintentar={
                          puede('cuentas.cobrar')
                            ? () =>
                                cobrarApi
                                  .reintentarPercepcion(p.id)
                                  .then(() => q.refetch())
                                  .then(
                                    () => undefined,
                                    (e) => {
                                      toast.error(mensajeError(e))
                                    },
                                  )
                            : undefined
                        }
                        pdf={() => cobrarApi.pdfPercepcion(p.id)}
                      />
                    </div>
                  </div>
                ))}
              </div>
            )}
          </div>
        )}
      </DialogContent>
    </Dialog>
  )
}

function CobroCuenta({ c, onCerrar }: { c: CuentaDetalle; onCerrar: () => void }) {
  const queryClient = useQueryClient()
  const clave = useRef({ datos: '', valor: '' })
  const schema = z.object({
    metodo: z.string(),
    monto: z
      .string()
      .trim()
      .regex(/^\d{1,9}(\.\d{1,2})?$/, 'Use hasta 2 decimales.')
      .refine((v) => Number(v) > 0, 'Debe ser mayor que cero.')
      .refine((v) => Number(v) <= Number(c.saldo), `Debe ${formatMoneda(c.saldo, c.moneda)}.`)
      .refine((v) => !c.percepcion?.en_cobro || Number(v) === Number(c.saldo), `Lleva percepción: se cobra completa, ${formatMoneda(c.saldo)}.`),
    referencia: z.string().trim().max(50),
  })
  // Propone lo vencido o, si está al día, la siguiente cuota.
  const vencido = c.cuotas.filter((x) => x.dias_atraso > 0).reduce((s, x) => s + Number(x.saldo), 0)
  const sugerido = c.percepcion?.en_cobro ? Number(c.saldo) : vencido || Number(c.cuotas.find((x) => Number(x.saldo) > 0)?.saldo ?? c.saldo)
  const form = useForm<z.infer<typeof schema>>({ resolver: zodResolver(schema), defaultValues: { metodo: 'efectivo', monto: sugerido.toFixed(2), referencia: '' } })
  const monto = Number(useWatch({ control: form.control, name: 'monto' })) || 0
  const percepcion = percepcionDelCobro(c, monto)

  return (
    <FormDialog
      form={form}
      queryKey={cuentasKeys.todo}
      titulo={`Cobrar ${c.numero}`}
      descripcion={`${c.cliente_nombre} debe ${formatMoneda(c.saldo, c.moneda)}. El cobro entra en su turno de caja y cubre primero la cuota más antigua.`}
      onCerrar={onCerrar}
      guardar={async (v) => {
        // Reintentar lo mismo conserva la clave: no se cobra dos veces.
        const datos = JSON.stringify(v)
        if (clave.current.datos !== datos) clave.current = { datos, valor: nuevaIdempotencyKey() }
        await cobrarApi.cobrar(c.id, { ...v, referencia: v.referencia || null }, clave.current.valor)
        queryClient.invalidateQueries({ queryKey: cajaKeys.todo })
        queryClient.invalidateQueries({ queryKey: ventasKeys.todo })
      }}
    >
      <CampoTexto control={form.control} name="monto" label={c.moneda === 'USD' ? 'Monto (US$)' : 'Monto (S/)'} inputMode="decimal" autoComplete="off" autoFocus />
      <CampoSelect control={form.control} name="metodo" label="Medio" opciones={Object.entries(METODOS).map(([value, label]) => ({ value, label }))} />
      <CampoTexto control={form.control} name="referencia" label="N.º de operación (opcional)" maxLength={50} className="sm:col-span-2" />
      {c.tipo_cambio && monto > 0 && (
        <Alert className="sm:col-span-2">
          <AlertDescription>
            Reciba {formatMoneda(Math.round((Math.round(monto * 100) * Math.round(Number(c.tipo_cambio) * 10000)) / 10000) / 100)} al tipo de cambio {c.tipo_cambio} de
            la venta: entra a caja en soles.
          </AlertDescription>
        </Alert>
      )}
      {percepcion > 0 && (
        <Alert className="sm:col-span-2">
          <AlertDescription>
            Además se percibe {Number(c.percepcion!.porcentaje)}%: {formatMoneda(percepcion)}. Reciba {formatMoneda(monto + percepcion)} y se emitirá un comprobante de
            percepción.
          </AlertDescription>
        </Alert>
      )}
    </FormDialog>
  )
}
