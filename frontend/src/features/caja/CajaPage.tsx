import { useRef, useState } from 'react'
import { useForm, useWatch } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { ArrowDownIcon, ArrowUpIcon, EyeIcon, LockIcon } from 'lucide-react'
import { z } from 'zod'
import { AbrirTurno } from './AbrirTurno'
import { cajaApi, cajaKeys, METODOS, type Metodo, type Movimiento, type Turno, type TurnoDetalle } from './api'
import { ventasKeys } from '@/features/ventas/api'
import { useSesion } from '@/features/auth/sesion-context'
import { CampoSelect, CampoTexto } from '@/components/shared/Campos'
import { DataTable, type DataTableColumn } from '@/components/shared/DataTable'
import { FormDialog } from '@/components/shared/FormDialog'
import { PageHeader } from '@/components/shared/PageHeader'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardAction, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Skeleton } from '@/components/ui/skeleton'
import { mensajeError } from '@/lib/errors'
import { formatFechaHora, formatMoneda } from '@/lib/format'
import { nuevaIdempotencyKey } from '@/lib/http'

const importe = z.string().regex(/^\d{1,9}(\.\d{1,2})?$/, 'Use hasta 2 decimales.')

export function CajaPage() {
  const { puede, usuario } = useCajero()
  const [ver, setVer] = useState<number | null>(null)
  const [mover, setMover] = useState<'ingreso' | 'egreso' | null>(null)
  const [cerrar, setCerrar] = useState<TurnoDetalle | null>(null)
  const actual = useQuery({ queryKey: cajaKeys.actual, queryFn: cajaApi.actual, staleTime: 0 })
  const turno = actual.data?.turno

  const columnas: DataTableColumn<Turno>[] = [
    { header: 'Caja', cell: ({ row: { original: t } }) => <span className="font-medium">{t.caja.nombre}</span> },
    { header: 'Cajero', cell: ({ row: { original: t } }) => t.usuario?.name ?? '—' },
    { id: 'abierto', header: 'Apertura', sortKey: 'id', cell: ({ row: { original: t } }) => formatFechaHora(t.abierto_at) },
    { header: 'Cierre', cell: ({ row: { original: t } }) => (t.cerrado_at ? formatFechaHora(t.cerrado_at) : <Badge variant="secondary">Abierto</Badge>) },
    { header: 'Contado', cell: ({ row: { original: t } }) => <span className="tabular-nums">{t.monto_declarado ? formatMoneda(t.monto_declarado) : '—'}</span> },
    { header: 'Diferencia', cell: ({ row: { original: t } }) => <Diferencia valor={t.diferencia} /> },
    {
      id: 'acciones',
      header: '',
      cell: ({ row: { original: t } }) => (
        <Button variant="ghost" size="icon-sm" aria-label={`Ver turno de ${t.caja.nombre}`} onClick={() => setVer(t.id)}>
          <EyeIcon />
        </Button>
      ),
    },
  ]

  return (
    <>
      <PageHeader titulo="Caja" descripcion="Turnos, ingresos, egresos y arqueo del efectivo." />
      {actual.error ? (
        <Alert variant="destructive">
          <AlertDescription>{mensajeError(actual.error)}</AlertDescription>
        </Alert>
      ) : !actual.data ? (
        <Skeleton className="h-40" />
      ) : turno ? (
        <Card>
          <CardHeader>
            <CardTitle>Mi turno · {turno.caja.nombre}</CardTitle>
            <CardDescription>Abierto el {formatFechaHora(turno.abierto_at)}</CardDescription>
            <CardAction className="flex flex-wrap justify-end gap-2">
              {puede('caja.movimientos') && (
                <>
                  <Button size="sm" variant="outline" onClick={() => setMover('ingreso')}>
                    <ArrowDownIcon />
                    Ingreso
                  </Button>
                  <Button size="sm" variant="outline" onClick={() => setMover('egreso')}>
                    <ArrowUpIcon />
                    Egreso
                  </Button>
                </>
              )}
              {puede('caja.cerrar') && (
                <Button size="sm" onClick={() => setCerrar(turno)}>
                  <LockIcon />
                  Cerrar turno
                </Button>
              )}
            </CardAction>
          </CardHeader>
          <CardContent>
            <Resumen t={turno} />
          </CardContent>
        </Card>
      ) : (
        <AbrirTurno cajas={actual.data.cajas} />
      )}
      <DataTable queryKey={cajaKeys.turnos} fetcher={cajaApi.turnos} columns={columnas} buscador={false} defaultSort="-id" vacio="Todavía no hay turnos." />
      {ver !== null && (
        <TurnoDialog
          id={ver}
          onCerrar={() => setVer(null)}
          puedeCerrar={(t) => (t.usuario?.id === usuario ? puede('caja.cerrar') : puede('caja.cerrar') && puede('caja.cerrar_ajeno'))}
          onCerrarTurno={(t) => {
            setVer(null)
            setCerrar(t)
          }}
        />
      )}
      {mover && <MovimientoDialog tipo={mover} onCerrar={() => setMover(null)} />}
      {cerrar && <CerrarDialog turno={cerrar} onCerrar={() => setCerrar(null)} />}
    </>
  )
}

function useCajero() {
  const s = useSesion()
  return { puede: s.puede, usuario: s.sesion?.user.id }
}

function Diferencia({ valor }: { valor: string | null }) {
  if (valor === null) return '—'
  const n = Number(valor)
  return <span className={n === 0 ? 'tabular-nums' : 'text-destructive font-medium tabular-nums'}>{n > 0 ? '+' : ''}{formatMoneda(n)}</span>
}

function Resumen({ t }: { t: TurnoDetalle }) {
  const filas = Object.entries(t.resumen.metodos) as [Metodo, { ingresos: string; egresos: string }][]
  return (
    <dl className="grid max-w-md gap-1.5 text-sm tabular-nums">
      <div className="flex justify-between">
        <dt className="text-muted-foreground">Efectivo inicial</dt>
        <dd>{formatMoneda(t.monto_apertura)}</dd>
      </div>
      {filas.map(([m, x]) => (
        <div key={m} className="flex justify-between">
          <dt className="text-muted-foreground">{METODOS[m]}</dt>
          <dd>
            +{formatMoneda(x.ingresos)}
            {Number(x.egresos) > 0 && ` · −${formatMoneda(x.egresos)}`}
          </dd>
        </div>
      ))}
      <div className="flex justify-between border-t pt-1.5 text-base font-semibold">
        <dt>Efectivo que debe haber</dt>
        <dd>{formatMoneda(t.resumen.efectivo)}</dd>
      </div>
    </dl>
  )
}

interface TurnoDialogProps {
  id: number
  onCerrar: () => void
  puedeCerrar: (t: TurnoDetalle) => boolean
  onCerrarTurno: (t: TurnoDetalle) => void
}

function TurnoDialog({ id, onCerrar, puedeCerrar, onCerrarTurno }: TurnoDialogProps) {
  const q = useQuery({ queryKey: cajaKeys.turno(id), queryFn: () => cajaApi.turno(id), staleTime: 0 })
  const t = q.data
  const columnas: DataTableColumn<Movimiento>[] = [
    { id: 'fecha', header: 'Fecha', sortKey: 'id', cell: ({ row: { original: m } }) => formatFechaHora(m.created_at) },
    {
      header: 'Concepto',
      cell: ({ row: { original: m } }) => (
        <div className="grid leading-tight">
          <span>{m.concepto}</span>
          <span className="text-muted-foreground text-xs">{[METODOS[m.metodo], m.referencia, m.usuario?.name].filter(Boolean).join(' · ')}</span>
        </div>
      ),
    },
    {
      header: 'Monto',
      cell: ({ row: { original: m } }) => (
        <span className={m.tipo === 'egreso' ? 'text-destructive tabular-nums' : 'tabular-nums'}>
          {m.tipo === 'egreso' ? '−' : '+'}
          {formatMoneda(m.monto)}
        </span>
      ),
    },
  ]

  return (
    <Dialog open onOpenChange={(v) => !v && onCerrar()}>
      <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-2xl">
        <DialogHeader>
          <DialogTitle>{t ? `${t.caja.nombre} · ${t.usuario?.name ?? ''}` : 'Turno'}</DialogTitle>
          <DialogDescription>
            {t ? `${formatFechaHora(t.abierto_at)} — ${t.cerrado_at ? formatFechaHora(t.cerrado_at) : 'abierto'}` : 'Cargando…'}
          </DialogDescription>
        </DialogHeader>
        {q.error && (
          <Alert variant="destructive">
            <AlertDescription>{mensajeError(q.error)}</AlertDescription>
          </Alert>
        )}
        {t && (
          <div className="grid min-w-0 gap-4">
            <Resumen t={t} />
            {t.cerrado_at ? (
              <p className="text-sm">
                Se contaron {formatMoneda(t.monto_declarado ?? 0)}. Diferencia: <Diferencia valor={t.diferencia} />.
                {t.cerrado_por && ` Cerró ${t.cerrado_por.name}.`} {t.observacion}
              </p>
            ) : (
              puedeCerrar(t) && (
                <Button className="justify-self-start" size="sm" onClick={() => onCerrarTurno(t)}>
                  <LockIcon />
                  Cerrar turno
                </Button>
              )
            )}
            <DataTable
              queryKey={[...cajaKeys.turno(id), 'movimientos']}
              fetcher={(p) => cajaApi.movimientos(id, p)}
              columns={columnas}
              defaultSort="-id"
              buscador="Buscar por concepto u operación…"
              vacio="Sin movimientos."
            />
          </div>
        )}
      </DialogContent>
    </Dialog>
  )
}

const movimientoSchema = z.object({
  metodo: z.string(),
  monto: importe.refine((v) => Number(v) > 0, 'Debe ser mayor que cero.'),
  concepto: z.string().trim().min(1, 'Indique el motivo.').max(150),
  referencia: z.string().trim().max(50),
})

function MovimientoDialog({ tipo, onCerrar }: { tipo: 'ingreso' | 'egreso'; onCerrar: () => void }) {
  const clave = useRef({ datos: '', valor: '' })
  const form = useForm<z.infer<typeof movimientoSchema>>({
    resolver: zodResolver(movimientoSchema),
    defaultValues: { metodo: 'efectivo', monto: '', concepto: '', referencia: '' },
  })
  return (
    <FormDialog
      form={form}
      queryKey={cajaKeys.todo}
      titulo={tipo === 'ingreso' ? 'Registrar ingreso' : 'Registrar egreso'}
      descripcion="No se puede editar ni borrar; un error se corrige con el movimiento contrario."
      onCerrar={onCerrar}
      guardar={(v) => {
        // Reintentar lo mismo conserva la clave: el servidor no lo registra dos veces.
        const datos = JSON.stringify(v)
        if (clave.current.datos !== datos) clave.current = { datos, valor: nuevaIdempotencyKey() }
        return cajaApi.mover({ ...v, tipo, referencia: v.referencia || null }, clave.current.valor)
      }}
    >
      <CampoTexto control={form.control} name="monto" label="Monto (S/)" inputMode="decimal" autoComplete="off" autoFocus />
      <CampoSelect control={form.control} name="metodo" label="Medio" opciones={Object.entries(METODOS).map(([value, label]) => ({ value, label }))} />
      <CampoTexto control={form.control} name="concepto" label="Motivo" maxLength={150} className="sm:col-span-2" />
      <CampoTexto control={form.control} name="referencia" label="N.º de operación (opcional)" maxLength={50} className="sm:col-span-2" />
    </FormDialog>
  )
}

const cierreSchema = z.object({ monto_declarado: importe, observacion: z.string().trim().max(250) })

function CerrarDialog({ turno, onCerrar }: { turno: TurnoDetalle; onCerrar: () => void }) {
  const queryClient = useQueryClient()
  const form = useForm<z.infer<typeof cierreSchema>>({ resolver: zodResolver(cierreSchema), defaultValues: { monto_declarado: '', observacion: '' } })
  const contado = useWatch({ control: form.control, name: 'monto_declarado' })
  const valido = importe.safeParse(contado).success
  const diferencia = Math.round(Number(contado) * 100 - Number(turno.resumen.efectivo) * 100) / 100
  return (
    <FormDialog
      form={form}
      queryKey={cajaKeys.todo}
      titulo={`Cerrar turno · ${turno.caja.nombre}`}
      descripcion="Cuente el efectivo del cajón, incluido el inicial. Después de cerrar no se puede reabrir."
      onCerrar={onCerrar}
      guardar={async (v) => {
        await cajaApi.cerrar(turno.id, { ...v, observacion: v.observacion || null })
        queryClient.invalidateQueries({ queryKey: ventasKeys.opciones })
      }}
    >
      <CampoTexto control={form.control} name="monto_declarado" label="Efectivo contado (S/)" inputMode="decimal" autoComplete="off" autoFocus className="sm:col-span-2" />
      <p className="text-sm tabular-nums sm:col-span-2" role="status">
        Debe haber {formatMoneda(turno.resumen.efectivo)}.{' '}
        {valido && (diferencia === 0 ? 'Cuadra.' : `${diferencia > 0 ? 'Sobran' : 'Faltan'} ${formatMoneda(Math.abs(diferencia))}.`)}
      </p>
      <CampoTexto
        control={form.control}
        name="observacion"
        label={valido && diferencia !== 0 ? 'Motivo de la diferencia' : 'Observación (opcional)'}
        maxLength={250}
        className="sm:col-span-2"
      />
    </FormDialog>
  )
}
