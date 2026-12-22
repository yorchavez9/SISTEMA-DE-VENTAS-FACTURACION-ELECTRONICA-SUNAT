import { useMemo, useState } from 'react'
import { Controller, useForm, useWatch } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { useNavigate } from 'react-router'
import { PencilIcon, PlusIcon } from 'lucide-react'
import { ESTADOS_CUENTA, MEDIOS_PAGO, plataformaApi, saasKeys, type CuentaAdmin, type PlanAdmin, type Tasa } from './api'
import { FichaCuentaDialog } from './FichaCuentaDialog'
import { useSesion } from '@/features/auth/sesion-context'
import { CampoCheck, CampoSelect, CampoTexto } from '@/components/shared/Campos'
import { ConfirmDialog } from '@/components/shared/ConfirmDialog'
import { DataTable, type DataTableColumn } from '@/components/shared/DataTable'
import { FormDialog } from '@/components/shared/FormDialog'
import { PageHeader } from '@/components/shared/PageHeader'
import { SinAcceso } from '@/components/shared/SinAcceso'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import { Field, FieldContent, FieldDescription, FieldLabel, FieldSet, FieldLegend } from '@/components/ui/field'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { mensajeError } from '@/lib/errors'
import { formatFecha, formatLimite, formatMoneda, hoyLima } from '@/lib/format'

const TIPOS_TASA = [
  { value: 'detraccion', label: 'Detracción' },
  { value: 'percepcion', label: 'Percepción' },
  { value: 'retencion', label: 'Retención' },
]

export function PlataformaPage() {
  const { sesion } = useSesion()
  if (!sesion?.user.es_superadmin) return <SinAcceso />

  return (
    <>
      <PageHeader titulo="Plataforma" descripcion="Clientes, planes y tablas tributarias generales." />
      <Metricas />
      <Tabs defaultValue="cuentas">
        <TabsList>
          <TabsTrigger value="cuentas">Cuentas</TabsTrigger>
          <TabsTrigger value="planes">Planes</TabsTrigger>
          <TabsTrigger value="tasas">Tasas tributarias</TabsTrigger>
        </TabsList>
        <TabsContent value="cuentas" className="pt-2">
          <Cuentas />
        </TabsContent>
        <TabsContent value="planes" className="pt-2">
          <Planes />
        </TabsContent>
        <TabsContent value="tasas" className="pt-2">
          <Tasas />
        </TabsContent>
      </Tabs>
    </>
  )
}

function Metricas() {
  const { data } = useQuery({ queryKey: saasKeys.metricas, queryFn: plataformaApi.metricas })
  const items = [
    ['En prueba', data?.en_prueba],
    ['De pago', data?.de_pago],
    ['Vencen en 7 días', data?.por_vencer_7_dias],
    ['Vencidas', data?.vencidas],
    ['Suspendidas', data?.suspendidas],
    ['Por cobrar', data ? formatMoneda(data.por_cobrar) : undefined],
  ] as const

  return (
    <div className="grid grid-cols-2 gap-4 md:grid-cols-3 xl:grid-cols-6">
      {items.map(([titulo, valor]) => (
        <Card key={titulo}>
          <CardHeader>
            <CardDescription>{titulo}</CardDescription>
            <CardTitle className="text-2xl tabular-nums">{valor ?? '-'}</CardTitle>
          </CardHeader>
        </Card>
      ))}
    </div>
  )
}

const monto = z.string().regex(/^\d{1,6}(\.\d{1,2})?$/, 'Monto inválido.')

// ---------- Cuentas ----------

function Cuentas() {
  const queryClient = useQueryClient()
  const [suscribir, setSuscribir] = useState<CuentaAdmin | null>(null)
  const [suspender, setSuspender] = useState<CuentaAdmin | null>(null)
  const [entrar, setEntrar] = useState<CuentaAdmin | null>(null)
  const [ficha, setFicha] = useState<number | null>(null)
  const { impersonar } = useSesion()
  const navigate = useNavigate()
  const reactivar = suspender?.estado === 'suspendida'

  const columns = useMemo<DataTableColumn<CuentaAdmin>[]>(
    () => [
      {
        id: 'nombre',
        header: 'Cuenta',
        sortKey: 'nombre',
        cell: ({ row: { original: c } }) => (
          <div className="grid justify-items-start leading-tight">
            <button type="button" className="font-medium hover:underline" onClick={() => setFicha(c.id)}>
              {c.nombre}
            </button>
            <span className="text-muted-foreground text-xs">{c.propietario ? `${c.propietario.name} · ${c.propietario.email}` : c.email}</span>
          </div>
        ),
      },
      {
        id: 'estado',
        header: 'Estado',
        cell: ({ row: { original: c } }) => (
          <Badge variant={c.estado === 'activa' ? 'default' : c.estado === 'trial' ? 'secondary' : 'destructive'}>{ESTADOS_CUENTA[c.estado]}</Badge>
        ),
      },
      {
        id: 'plan',
        header: 'Plan',
        cell: ({ row: { original: c } }) =>
          c.suscripcion ? (
            <div className="grid leading-tight">
              <span>
                {c.suscripcion.plan} ({c.suscripcion.ciclo})
              </span>
              <span className="text-muted-foreground text-xs">Vence el {formatFecha(c.suscripcion.fin)}</span>
            </div>
          ) : (
            'Sin plan'
          ),
      },
      { id: 'uso', header: 'Empresas / usuarios', movil: 'ocultar', cell: ({ row }) => `${row.original.empresas_count} / ${row.original.usuarios_count}` },
      {
        id: 'saldo',
        header: 'Saldo',
        alinear: 'derecha',
        cell: ({ row: { original: c } }) =>
          Number(c.saldo) > 0 ? <span className="text-destructive">Debe {formatMoneda(c.saldo)}</span> : <span className="text-muted-foreground">Al día</span>,
      },
      {
        id: 'acciones',
        header: '',
        cell: ({ row: { original: c } }) => (
          <div className="flex flex-wrap justify-end gap-2">
            <Button variant="outline" size="sm" onClick={() => setFicha(c.id)}>
              Ficha
            </Button>
            <Button variant="outline" size="sm" onClick={() => setSuscribir(c)}>
              Asignar plan
            </Button>
            {c.propietario && c.estado !== 'suspendida' && (
              <Button variant="ghost" size="sm" onClick={() => setEntrar(c)}>
                Entrar
              </Button>
            )}
            <Button variant="ghost" size="sm" onClick={() => setSuspender(c)}>
              {c.estado === 'suspendida' ? 'Reactivar' : 'Suspender'}
            </Button>
          </div>
        ),
      },
    ],
    [],
  )

  return (
    <>
      <DataTable queryKey={saasKeys.cuentas} fetcher={plataformaApi.cuentas} columns={columns} defaultSort="-created_at" buscador="Buscar cuenta o correo…" />
      {suscribir && <SuscripcionDialog cuenta={suscribir} onCerrar={() => setSuscribir(null)} />}
      {ficha !== null && <FichaCuentaDialog key={ficha} id={ficha} onCerrar={() => setFicha(null)} />}
      <ConfirmDialog
        abierto={entrar !== null}
        onAbiertoChange={(v) => !v && setEntrar(null)}
        titulo={`¿Entrar a "${entrar?.nombre ?? ''}" como su propietario?`}
        descripcion="Para dar soporte. Verá y podrá hacer lo mismo que el propietario; el cliente verá en su auditoría que soporte entró y lo que hizo."
        textoConfirmar="Entrar"
        onConfirmar={async () => {
          if (!entrar) return
          try {
            await impersonar(entrar.id)
            navigate('/', { replace: true })
          } catch (e) {
            toast.error(mensajeError(e))
          }
        }}
      />
      <ConfirmDialog
        abierto={suspender !== null}
        onAbiertoChange={(v) => !v && setSuspender(null)}
        titulo={`¿${reactivar ? 'Reactivar' : 'Suspender'} "${suspender?.nombre ?? ''}"?`}
        descripcion={reactivar ? 'Sus usuarios podrán volver a ingresar.' : 'Ningún usuario de la cuenta podrá ingresar. Sus datos se conservan.'}
        textoConfirmar={reactivar ? 'Reactivar' : 'Suspender'}
        destructivo={!reactivar}
        onConfirmar={async () => {
          if (!suspender) return
          try {
            await plataformaApi.suspender(suspender.id, !reactivar)
            await queryClient.invalidateQueries({ queryKey: saasKeys.plataforma })
          } catch (e) {
            toast.error(mensajeError(e))
          }
        }}
      />
    </>
  )
}

const suscripcionSchema = z.object({
  plan_id: z.string().min(1, 'Seleccione un plan.'),
  ciclo: z.enum(['mensual', 'anual']),
  inicio: z.string().min(1, 'Indique la fecha.'),
  monto,
  referencia: z.string().trim().max(150),
  pagado: z.boolean(),
  medio: z.string(),
})

function SuscripcionDialog({ cuenta, onCerrar }: { cuenta: CuentaAdmin; onCerrar: () => void }) {
  const planes = useQuery({
    queryKey: [...saasKeys.planes, 'opciones'],
    queryFn: () => plataformaApi.planes({ per_page: 100 }),
  })
  const form = useForm<z.infer<typeof suscripcionSchema>>({
    resolver: zodResolver(suscripcionSchema),
    defaultValues: { plan_id: String(cuenta.suscripcion?.plan_id ?? ''), ciclo: 'mensual', inicio: hoyLima(), monto: '', referencia: '', pagado: true, medio: 'transferencia' },
  })
  const pagado = useWatch({ control: form.control, name: 'pagado' })

  return (
    <FormDialog
      form={form}
      queryKey={saasKeys.plataforma}
      titulo={`Asignar plan a ${cuenta.nombre}`}
      descripcion="Reemplaza la suscripción actual desde la fecha de inicio. Si aún no pagó, el monto queda como deuda del cliente."
      guardar={(v) => plataformaApi.suscribir(cuenta.id, { ...v, plan_id: Number(v.plan_id), medio: v.pagado ? v.medio : null })}
      onCerrar={onCerrar}
    >
      <CampoSelect
        control={form.control}
        name="plan_id"
        label="Plan"
        opciones={(planes.data?.data ?? []).map((p) => ({ value: String(p.id), label: `${p.nombre} (${formatMoneda(p.precio_mensual)} / ${formatMoneda(p.precio_anual)})` }))}
        className="sm:col-span-2"
      />
      <CampoSelect
        control={form.control}
        name="ciclo"
        label="Periodo"
        opciones={[
          { value: 'mensual', label: 'Mensual' },
          { value: 'anual', label: 'Anual' },
        ]}
      />
      <CampoTexto control={form.control} name="inicio" label="Inicio" type="date" />
      <CampoTexto control={form.control} name="monto" label="Monto cobrado (S/)" inputMode="decimal" />
      <CampoTexto control={form.control} name="referencia" label="N.º de operación" />
      <CampoCheck control={form.control} name="pagado" label="Pago recibido" descripcion="Lo registra en los pagos del cliente." />
      {pagado && <CampoSelect control={form.control} name="medio" label="Medio de pago" opciones={MEDIOS_PAGO} />}
    </FormDialog>
  )
}

// ---------- Planes ----------

function Planes() {
  const [edicion, setEdicion] = useState<PlanAdmin | null | undefined>()
  const columns = useMemo<DataTableColumn<PlanAdmin>[]>(
    () => [
      { id: 'nombre', header: 'Plan', sortKey: 'nombre', cell: ({ row }) => <span className="font-medium">{row.original.nombre}</span> },
      {
        id: 'precio',
        header: 'Mensual / anual',
        sortKey: 'precio_mensual',
        cell: ({ row: { original: p } }) => `${formatMoneda(p.precio_mensual)} / ${formatMoneda(p.precio_anual)}`,
      },
      { id: 'empresas', header: 'Empresas', cell: ({ row }) => formatLimite(row.original.max_empresas) },
      { id: 'usuarios', header: 'Usuarios', cell: ({ row }) => formatLimite(row.original.max_usuarios) },
      { id: 'sucursales', header: 'Sucursales', cell: ({ row }) => formatLimite(row.original.max_sucursales) },
      { id: 'comprobantes', header: 'Comprob./mes', cell: ({ row }) => formatLimite(row.original.max_comprobantes_mes) },
      {
        id: 'modulos',
        header: 'Módulos',
        cell: ({ row: { original: p } }) => (p.modulos === null ? 'Todos' : `${p.modulos.length} opcionales`),
      },
      { id: 'clientes', header: 'Clientes', cell: ({ row }) => row.original.suscripciones_vigentes_count },
      { id: 'activo', header: 'Estado', cell: ({ row }) => <Badge variant={row.original.activo ? 'default' : 'outline'}>{row.original.activo ? 'En venta' : 'Oculto'}</Badge> },
      {
        id: 'acciones',
        header: '',
        cell: ({ row: { original: p } }) => (
          <Button variant="ghost" size="icon-sm" aria-label={`Editar ${p.nombre}`} onClick={() => setEdicion(p)}>
            <PencilIcon />
          </Button>
        ),
      },
    ],
    [],
  )

  return (
    <>
      <DataTable
        queryKey={saasKeys.planes}
        fetcher={plataformaApi.planes}
        columns={columns}
        defaultSort="precio_mensual"
        toolbar={
          <Button className="ml-auto" onClick={() => setEdicion(null)}>
            <PlusIcon />
            Nuevo plan
          </Button>
        }
      />
      {edicion !== undefined && <PlanDialog plan={edicion} onCerrar={() => setEdicion(undefined)} />}
    </>
  )
}

const limite = z.string().regex(/^([1-9]\d{0,5})?$/, 'Número mayor que 0, o vacío.')
const planSchema = z.object({
  nombre: z.string().trim().min(1, 'Campo obligatorio.').max(80),
  descripcion: z.string().trim().max(250),
  precio_mensual: monto,
  precio_anual: monto,
  max_empresas: limite,
  max_usuarios: limite,
  max_sucursales: limite,
  max_comprobantes_mes: limite,
  activo: z.boolean(),
  todos_los_modulos: z.boolean(),
  modulos: z.array(z.string()),
})
const aNumero = (v: string) => (v === '' ? null : Number(v))

function PlanDialog({ plan, onCerrar }: { plan: PlanAdmin | null; onCerrar: () => void }) {
  const form = useForm<z.infer<typeof planSchema>>({
    resolver: zodResolver(planSchema),
    defaultValues: {
      nombre: plan?.nombre ?? '',
      descripcion: plan?.descripcion ?? '',
      precio_mensual: plan?.precio_mensual ?? '',
      precio_anual: plan?.precio_anual ?? '',
      max_empresas: plan?.max_empresas?.toString() ?? '',
      max_usuarios: plan?.max_usuarios?.toString() ?? '',
      max_sucursales: plan?.max_sucursales?.toString() ?? '',
      max_comprobantes_mes: plan?.max_comprobantes_mes?.toString() ?? '',
      activo: plan?.activo ?? true,
      todos_los_modulos: (plan?.modulos ?? null) === null,
      modulos: plan?.modulos ?? [],
    },
  })
  const opcionales = useQuery({ queryKey: saasKeys.modulos, queryFn: plataformaApi.modulos, staleTime: Infinity })
  const todos = useWatch({ control: form.control, name: 'todos_los_modulos' })

  return (
    <FormDialog
      form={form}
      queryKey={saasKeys.plataforma}
      titulo={plan ? 'Editar plan' : 'Nuevo plan'}
      descripcion="Deje un límite vacío para que sea ilimitado. Los cambios de límite también rigen para los clientes actuales del plan."
      guardar={(v) =>
        plataformaApi.guardarPlan(plan?.id ?? null, {
          ...v,
          max_empresas: aNumero(v.max_empresas),
          max_usuarios: aNumero(v.max_usuarios),
          max_sucursales: aNumero(v.max_sucursales),
          max_comprobantes_mes: aNumero(v.max_comprobantes_mes),
          todos_los_modulos: undefined,
          modulos: v.todos_los_modulos ? null : v.modulos,
        })
      }
      onCerrar={onCerrar}
    >
      <CampoTexto control={form.control} name="nombre" label="Nombre" />
      <CampoTexto control={form.control} name="descripcion" label="Descripción" />
      <CampoTexto control={form.control} name="precio_mensual" label="Precio mensual (S/)" inputMode="decimal" />
      <CampoTexto control={form.control} name="precio_anual" label="Precio anual (S/)" inputMode="decimal" />
      <CampoTexto control={form.control} name="max_empresas" label="Empresas" inputMode="numeric" />
      <CampoTexto control={form.control} name="max_usuarios" label="Usuarios" inputMode="numeric" />
      <CampoTexto control={form.control} name="max_sucursales" label="Sucursales por empresa" inputMode="numeric" />
      <CampoTexto control={form.control} name="max_comprobantes_mes" label="Comprobantes al mes" inputMode="numeric" />
      <CampoCheck control={form.control} name="activo" label="Disponible para nuevos clientes" className="sm:col-span-2" />
      <FieldSet className="sm:col-span-2">
        <FieldLegend variant="label">Módulos</FieldLegend>
        <FieldDescription>Ventas, caja, inventario y configuración van en todos los planes. Lo que el plan no incluye se oculta y se bloquea, también al administrador.</FieldDescription>
        <Controller
          control={form.control}
          name="todos_los_modulos"
          render={({ field }) => (
            <Field orientation="horizontal">
              <Checkbox
                id="todos_los_modulos"
                checked={field.value}
                onCheckedChange={(v) => {
                  field.onChange(v === true)
                  // Al limitar el plan se parte de todos marcados: se desmarca lo que no incluye.
                  if (v !== true && form.getValues('modulos').length === 0) form.setValue('modulos', (opcionales.data ?? []).map((m) => m.modulo))
                }}
              />
              <FieldContent>
                <FieldLabel htmlFor="todos_los_modulos" className="font-normal">
                  Todos los módulos
                </FieldLabel>
              </FieldContent>
            </Field>
          )}
        />
        {!todos && (
          <Controller
            control={form.control}
            name="modulos"
            render={({ field }) => (
              <div className="grid gap-3 sm:grid-cols-2">
                {(opcionales.data ?? []).map((m) => (
                  <Field key={m.modulo} orientation="horizontal">
                    <Checkbox
                      id={`modulo-${m.modulo}`}
                      checked={field.value.includes(m.modulo)}
                      onCheckedChange={(v) => field.onChange(v === true ? [...field.value, m.modulo] : field.value.filter((x) => x !== m.modulo))}
                    />
                    <FieldContent>
                      <FieldLabel htmlFor={`modulo-${m.modulo}`} className="font-normal">
                        {m.label}
                      </FieldLabel>
                    </FieldContent>
                  </Field>
                ))}
              </div>
            )}
          />
        )}
      </FieldSet>
    </FormDialog>
  )
}

// ---------- Tasas ----------

function Tasas() {
  const [edicion, setEdicion] = useState<Tasa | null | undefined>()
  const columns = useMemo<DataTableColumn<Tasa>[]>(
    () => [
      { id: 'tipo', header: 'Tipo', cell: ({ row }) => TIPOS_TASA.find((t) => t.value === row.original.tipo)?.label },
      { id: 'codigo', header: 'Código', sortKey: 'codigo', cell: ({ row }) => <span className="font-mono">{row.original.codigo}</span> },
      { id: 'descripcion', header: 'Descripción', sortKey: 'descripcion', cell: ({ row }) => row.original.descripcion },
      { id: 'porcentaje', header: 'Tasa', cell: ({ row }) => `${Number(row.original.porcentaje)}%` },
      { id: 'umbral', header: 'Desde', cell: ({ row }) => (row.original.umbral ? `Más de ${formatMoneda(row.original.umbral)}` : '-') },
      { id: 'activo', header: 'Estado', cell: ({ row }) => <Badge variant={row.original.activo ? 'default' : 'outline'}>{row.original.activo ? 'Activa' : 'Inactiva'}</Badge> },
      {
        id: 'acciones',
        header: '',
        cell: ({ row: { original: t } }) => (
          <Button variant="ghost" size="icon-sm" aria-label={`Editar ${t.descripcion}`} onClick={() => setEdicion(t)}>
            <PencilIcon />
          </Button>
        ),
      },
    ],
    [],
  )

  return (
    <>
      <DataTable
        queryKey={saasKeys.tasas}
        fetcher={plataformaApi.tasas}
        columns={columns}
        defaultSort="codigo"
        toolbar={
          <Button className="ml-auto" onClick={() => setEdicion(null)}>
            <PlusIcon />
            Nueva tasa
          </Button>
        }
      />
      {edicion !== undefined && <TasaDialog tasa={edicion} onCerrar={() => setEdicion(undefined)} />}
    </>
  )
}

const tasaSchema = z.object({
  tipo: z.string().min(1, 'Seleccione el tipo.'),
  codigo: z.string().regex(/^\d{2,3}$/, '2 o 3 dígitos.'),
  descripcion: z.string().trim().min(1, 'Campo obligatorio.').max(200),
  porcentaje: z.string().refine((v) => Number(v) > 0 && Number(v) <= 100, 'Mayor que 0 y hasta 100.'),
  umbral: z.union([z.literal(''), monto]),
  activo: z.boolean(),
})

function TasaDialog({ tasa, onCerrar }: { tasa: Tasa | null; onCerrar: () => void }) {
  const form = useForm<z.infer<typeof tasaSchema>>({
    resolver: zodResolver(tasaSchema),
    defaultValues: {
      tipo: tasa?.tipo ?? 'detraccion',
      codigo: tasa?.codigo ?? '',
      descripcion: tasa?.descripcion ?? '',
      porcentaje: tasa ? String(Number(tasa.porcentaje)) : '',
      umbral: tasa?.umbral ?? '',
      activo: tasa?.activo ?? true,
    },
  })

  return (
    <FormDialog
      form={form}
      queryKey={saasKeys.tasas}
      titulo={tasa ? 'Editar tasa' : 'Nueva tasa'}
      descripcion="Afecta a todos los clientes. Verifique la norma vigente antes de cambiarla."
      guardar={(v) => plataformaApi.guardarTasa(tasa?.id ?? null, { ...v, porcentaje: Number(v.porcentaje), umbral: aNumero(v.umbral) })}
      onCerrar={onCerrar}
    >
      <CampoSelect control={form.control} name="tipo" label="Tipo" opciones={TIPOS_TASA} disabled={!!tasa} />
      <CampoTexto control={form.control} name="codigo" label="Código SUNAT" maxLength={3} readOnly={!!tasa} />
      <CampoTexto control={form.control} name="descripcion" label="Descripción" className="sm:col-span-2" />
      <CampoTexto control={form.control} name="porcentaje" label="Tasa (%)" inputMode="decimal" />
      <CampoTexto control={form.control} name="umbral" label="Aplica si supera (S/)" inputMode="decimal" />
      <CampoCheck control={form.control} name="activo" label="Activa" />
    </FormDialog>
  )
}
