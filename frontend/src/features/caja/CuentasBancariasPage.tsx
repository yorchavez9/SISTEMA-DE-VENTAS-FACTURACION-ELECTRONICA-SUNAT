import { useState } from 'react'
import { useForm, useWatch } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { PencilIcon, PlusIcon, Trash2Icon } from 'lucide-react'
import { cuentasBancariasApi, cuentasBancariasKeys, METODOS, METODOS_BANCO, type CuentaBancaria } from './api'
import { useSesion } from '@/features/auth/sesion-context'
import { CampoSelect, CampoSwitch, CampoTexto } from '@/components/shared/Campos'
import { ConfirmDialog } from '@/components/shared/ConfirmDialog'
import { DataTable, type DataTableColumn } from '@/components/shared/DataTable'
import { FormDialog } from '@/components/shared/FormDialog'
import { PageHeader } from '@/components/shared/PageHeader'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Field, FieldDescription, FieldLabel } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/skeleton'
import { mensajeError } from '@/lib/errors'
import { formatFechaHora, formatMoneda } from '@/lib/format'

const schema = z.object({
  banco: z.string().trim().min(1, 'Indique el banco.').max(60),
  numero: z
    .string()
    .trim()
    .regex(/^[0-9-]+$/, 'Solo números y guiones.')
    .max(30),
  cci: z
    .string()
    .trim()
    .regex(/^(\d{20})?$/, 'El CCI tiene 20 dígitos.'),
  moneda: z.enum(['PEN', 'USD']),
  metodos: z.array(z.string()),
  activo: z.boolean(),
})
type Valores = z.infer<typeof schema>

/** Cuentas bancarias: los cobros y pagos que no son en efectivo quedan en la cuenta de su medio de pago. */
export function CuentasBancariasPage() {
  const { puede } = useSesion()
  const gestiona = puede('caja.cuentas_bancarias')
  const qc = useQueryClient()
  const q = useQuery({ queryKey: cuentasBancariasKeys.todo, queryFn: cuentasBancariasApi.listar })
  const [edicion, setEdicion] = useState<CuentaBancaria | null | undefined>(undefined)
  const [estado, setEstado] = useState<CuentaBancaria | null>(null)

  const columnas: DataTableColumn<CuentaBancaria>[] = [
    {
      id: 'cuenta',
      header: 'Cuenta',
      cell: ({ row: { original: c } }) => (
        <button type="button" className="text-left" onClick={() => setEstado(c)}>
          <span className="font-medium underline-offset-4 hover:underline">{c.banco}</span> <span className="font-mono text-sm">{c.numero}</span>
          <span className="text-muted-foreground block text-xs">
            {c.moneda === 'USD' ? 'Dólares' : 'Soles'}
            {c.cci && ` · CCI ${c.cci}`}
            {!c.activo && ' · Inactiva'}
          </span>
        </button>
      ),
    },
    {
      id: 'recibe',
      header: 'Recibe',
      cell: ({ row: { original: c } }) => (
        <div className="flex flex-wrap gap-1">
          {c.metodos.length === 0 ? (
            <span className="text-muted-foreground text-sm">-</span>
          ) : (
            c.metodos.map((m) => (
              <Badge key={m} variant="secondary">
                {METODOS[m]}
              </Badge>
            ))
          )}
        </div>
      ),
    },
    { id: 'ingresos', header: 'Ingresos', alinear: 'derecha', cell: ({ row }) => <span className="tabular-nums">{formatMoneda(row.original.ingresos)}</span> },
    { id: 'egresos', header: 'Egresos', alinear: 'derecha', cell: ({ row }) => <span className="tabular-nums">{formatMoneda(row.original.egresos)}</span> },
    {
      id: 'saldo',
      header: 'Saldo',
      alinear: 'derecha',
      cell: ({ row }) => <span className="font-medium tabular-nums">{formatMoneda(row.original.saldo)}</span>,
    },
    {
      id: 'acciones',
      header: '',
      alinear: 'derecha',
      cell: ({ row: { original: c } }) =>
        gestiona && (
          <div className="flex justify-end gap-1">
            <Button variant="ghost" size="icon" aria-label={`Editar ${c.banco} ${c.numero}`} onClick={() => setEdicion(c)}>
              <PencilIcon />
            </Button>
            <ConfirmDialog
              trigger={
                <Button variant="ghost" size="icon" aria-label={`Eliminar ${c.banco} ${c.numero}`}>
                  <Trash2Icon />
                </Button>
              }
              titulo="¿Eliminar la cuenta?"
              descripcion="Solo se elimina si no tiene movimientos; si los tiene, desactívela."
              textoConfirmar="Eliminar"
              destructivo
              onConfirmar={async () => {
                try {
                  await cuentasBancariasApi.eliminar(c.id)
                  toast.success('Cuenta eliminada.')
                  void qc.invalidateQueries({ queryKey: cuentasBancariasKeys.todo })
                } catch (e) {
                  toast.error(mensajeError(e))
                }
              }}
            />
          </div>
        ),
    },
  ]

  return (
    <>
      <PageHeader
        titulo="Cuentas bancarias"
        descripcion="Lo cobrado o pagado con tarjeta, Yape, Plin o transferencia queda en la cuenta de ese medio."
        acciones={
          gestiona && (
            <Button onClick={() => setEdicion(null)}>
              <PlusIcon />
              Nueva cuenta
            </Button>
          )
        }
      />
      {q.isError ? (
        <Alert variant="destructive">
          <AlertDescription>{mensajeError(q.error)}</AlertDescription>
        </Alert>
      ) : !q.data ? (
        <Skeleton className="h-48" />
      ) : q.data.length === 0 ? (
        <Alert>
          <AlertDescription>Aún no hay cuentas. Mientras tanto, los cobros que no son en efectivo quedan solo en la caja.</AlertDescription>
        </Alert>
      ) : (
        <DataTable datos={q.data} columns={columnas} claseFila={(c) => (c.activo ? '' : 'opacity-60')} />
      )}
      <p className="text-muted-foreground text-sm">El saldo es lo registrado en el sistema, no el del banco.</p>
      {edicion !== undefined && <CuentaDialog cuenta={edicion} onCerrar={() => setEdicion(undefined)} />}
      {estado && <EstadoDialog cuenta={estado} onCerrar={() => setEstado(null)} />}
    </>
  )
}

function CuentaDialog({ cuenta, onCerrar }: { cuenta: CuentaBancaria | null; onCerrar: () => void }) {
  const form = useForm<Valores>({
    resolver: zodResolver(schema),
    defaultValues: {
      banco: cuenta?.banco ?? '',
      numero: cuenta?.numero ?? '',
      cci: cuenta?.cci ?? '',
      moneda: cuenta?.moneda ?? 'PEN',
      metodos: cuenta?.metodos ?? [],
      activo: cuenta?.activo ?? true,
    },
  })
  const [moneda, metodos, activo] = useWatch({ control: form.control, name: ['moneda', 'metodos', 'activo'] })

  return (
    <FormDialog
      form={form}
      queryKey={cuentasBancariasKeys.todo}
      titulo={cuenta ? 'Editar cuenta' : 'Nueva cuenta bancaria'}
      descripcion="Un medio de pago va a una sola cuenta: elegirlo aquí lo quita de la otra."
      guardar={(v) => cuentasBancariasApi.guardar(cuenta?.id ?? null, { ...v, cci: v.cci || null, ...(v.moneda === 'USD' && { metodos: undefined }) })}
      onCerrar={onCerrar}
    >
      <CampoTexto control={form.control} name="banco" label="Banco" placeholder="BCP" />
      <CampoTexto control={form.control} name="numero" label="Número de cuenta" inputMode="numeric" />
      <CampoTexto control={form.control} name="cci" label="CCI (opcional)" inputMode="numeric" maxLength={20} />
      <CampoSelect
        control={form.control}
        name="moneda"
        label="Moneda"
        opciones={[
          { value: 'PEN', label: 'Soles' },
          { value: 'USD', label: 'Dólares' },
        ]}
        alCambiar={(v) => v === 'USD' && form.setValue('metodos', [])}
      />
      {moneda === 'PEN' && activo && (
        <Field className="sm:col-span-2">
          <FieldLabel>Recibe</FieldLabel>
          <div className="flex flex-wrap gap-4">
            {METODOS_BANCO.map((m) => (
              <label key={m} className="flex items-center gap-2 text-sm">
                <Checkbox
                  checked={metodos.includes(m)}
                  onCheckedChange={(c) => form.setValue('metodos', c ? [...metodos, m] : metodos.filter((x) => x !== m), { shouldDirty: true })}
                />
                {METODOS[m]}
              </label>
            ))}
          </div>
          <FieldDescription>La caja maneja soles: solo una cuenta en soles recibe cobros.</FieldDescription>
        </Field>
      )}
      <CampoSwitch control={form.control} name="activo" label="Activa" className="sm:col-span-2" />
    </FormDialog>
  )
}

type MovimientoCuenta = Awaited<ReturnType<typeof cuentasBancariasApi.movimientos>>['data'][number]

const columnasMovimientos: DataTableColumn<MovimientoCuenta>[] = [
  { id: 'fecha', header: 'Fecha', cell: ({ row }) => <span className="whitespace-nowrap">{formatFechaHora(row.original.created_at)}</span> },
  {
    id: 'concepto',
    header: 'Concepto',
    cell: ({ row: { original: m } }) => (
      <>
        {m.concepto}
        {m.referencia && <span className="text-muted-foreground block text-xs">{m.referencia}</span>}
      </>
    ),
  },
  { id: 'medio', header: 'Medio', cell: ({ row }) => METODOS[row.original.metodo] },
  { id: 'caja', header: 'Caja', cell: ({ row }) => row.original.turno?.caja?.nombre ?? '' },
  {
    id: 'monto',
    header: 'Monto',
    alinear: 'derecha',
    cell: ({ row: { original: m } }) => (
      <span className={`tabular-nums ${m.tipo === 'egreso' ? 'text-destructive' : ''}`}>
        {m.tipo === 'egreso' ? '-' : ''}
        {formatMoneda(m.monto)}
      </span>
    ),
  },
]

function EstadoDialog({ cuenta, onCerrar }: { cuenta: CuentaBancaria; onCerrar: () => void }) {
  const [desde, setDesde] = useState('')
  const [hasta, setHasta] = useState('')
  const [pagina, setPagina] = useState(1)
  const params = { page: pagina, per_page: 25, ...(desde && { desde }), ...(hasta && { hasta }) }
  const q = useQuery({
    queryKey: cuentasBancariasKeys.movimientos(cuenta.id, params),
    queryFn: () => cuentasBancariasApi.movimientos(cuenta.id, params),
    placeholderData: keepPreviousData,
  })

  return (
    <Dialog open onOpenChange={(v) => !v && onCerrar()}>
      <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-3xl">
        <DialogHeader>
          <DialogTitle>
            {cuenta.banco} {cuenta.numero}
          </DialogTitle>
          <DialogDescription>Movimientos registrados en caja con esta cuenta. Saldo {formatMoneda(cuenta.saldo)}.</DialogDescription>
        </DialogHeader>
        <div className="flex flex-wrap items-center gap-2">
          <Input
            type="date"
            className="w-40"
            aria-label="Desde"
            value={desde}
            max={hasta || undefined}
            onChange={(e) => (setDesde(e.target.value), setPagina(1))}
          />
          <Input
            type="date"
            className="w-40"
            aria-label="Hasta"
            value={hasta}
            min={desde || undefined}
            onChange={(e) => (setHasta(e.target.value), setPagina(1))}
          />
        </div>
        {q.isError ? (
          <Alert variant="destructive">
            <AlertDescription>{mensajeError(q.error)}</AlertDescription>
          </Alert>
        ) : !q.data ? (
          <Skeleton className="h-40" />
        ) : q.data.data.length === 0 ? (
          <p className="text-muted-foreground py-6 text-center text-sm">Sin movimientos.</p>
        ) : (
          <DataTable datos={q.data.data} columns={columnasMovimientos} porPagina={false} />
        )}
        {q.data && q.data.meta.last_page > 1 && (
          <div className="flex items-center justify-end gap-2 text-sm">
            <Button variant="outline" size="sm" disabled={pagina <= 1} onClick={() => setPagina((p) => p - 1)}>
              Anterior
            </Button>
            <span>
              {pagina} de {q.data.meta.last_page}
            </span>
            <Button variant="outline" size="sm" disabled={pagina >= q.data.meta.last_page} onClick={() => setPagina((p) => p + 1)}>
              Siguiente
            </Button>
          </div>
        )}
      </DialogContent>
    </Dialog>
  )
}
