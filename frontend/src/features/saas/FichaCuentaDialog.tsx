import { useRef, useState, type ReactNode } from 'react'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { CalendarClockIcon, PencilIcon, PlusIcon, ShieldOffIcon, Trash2Icon } from 'lucide-react'
import { ESTADOS_CUENTA, MEDIOS_PAGO, plataformaApi, saasKeys, type FichaCuenta } from './api'
import { CampoSelect, CampoTexto } from '@/components/shared/Campos'
import { ConfirmDialog } from '@/components/shared/ConfirmDialog'
import { ContrasenaConfirmDialog } from '@/components/shared/ContrasenaConfirmDialog'
import { DataTable, type DataTableColumn } from '@/components/shared/DataTable'
import { FormDialog } from '@/components/shared/FormDialog'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Skeleton } from '@/components/ui/skeleton'
import { mensajeError } from '@/lib/errors'
import { nuevaIdempotencyKey } from '@/lib/http'
import { formatFecha, formatFechaHora, formatLimite, formatMoneda, hoyLima } from '@/lib/format'

type Pago = FichaCuenta['pagos'][number]

const CICLOS: Record<string, string> = { prueba: 'Prueba', mensual: 'Mensual', anual: 'Anual' }
const medio = (m: string) => MEDIOS_PAGO.find((x) => x.value === m)?.label ?? m

/** Ficha del cliente: datos, uso del plan, empresas, usuarios, suscripciones y pagos. */
export function FichaCuentaDialog({ id, onCerrar }: { id: number; onCerrar: () => void }) {
  const q = useQuery({ queryKey: saasKeys.ficha(id), queryFn: () => plataformaApi.ficha(id) })
  const [abierto, setAbierto] = useState<'datos' | 'vigencia' | 'pago' | 'dos-pasos' | null>(null)
  const queryClient = useQueryClient()
  const c = q.data

  return (
    <Dialog open onOpenChange={(v) => !v && onCerrar()}>
      <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-4xl">
        <DialogHeader>
          <DialogTitle>{c?.nombre ?? 'Cliente'}</DialogTitle>
          <DialogDescription>
            {c ? `${c.propietario ? `${c.propietario.name} · ` : ''}${c.email}${c.telefono ? ` · ${c.telefono}` : ''}` : 'Cargando…'}
          </DialogDescription>
        </DialogHeader>
        {q.error ? (
          <Alert variant="destructive">
            <AlertDescription>{mensajeError(q.error)}</AlertDescription>
          </Alert>
        ) : !c ? (
          <Skeleton className="h-64" />
        ) : (
          <div className="grid min-w-0 gap-6 text-sm">
            <div className="flex flex-wrap items-center gap-2">
              <Badge variant={c.estado === 'activa' ? 'default' : c.estado === 'trial' ? 'secondary' : 'destructive'}>{ESTADOS_CUENTA[c.estado]}</Badge>
              {c.created_at && <span className="text-muted-foreground">Cliente desde el {formatFecha(c.created_at)}</span>}
              <span className="flex-1" />
              <Button size="sm" variant="outline" onClick={() => setAbierto('datos')}>
                <PencilIcon />
                Editar datos
              </Button>
              {c.suscripcion && (
                <Button size="sm" variant="outline" onClick={() => setAbierto('vigencia')}>
                  <CalendarClockIcon />
                  Cambiar vigencia
                </Button>
              )}
              {c.propietario?.dos_pasos && (
                <Button size="sm" variant="outline" onClick={() => setAbierto('dos-pasos')}>
                  <ShieldOffIcon />
                  Quitar dos pasos al propietario
                </Button>
              )}
              <Button size="sm" onClick={() => setAbierto('pago')}>
                <PlusIcon />
                Registrar pago
              </Button>
            </div>

            <div className="grid gap-4 sm:grid-cols-3">
              <Dato titulo="Plan">
                {c.suscripcion ? `${c.suscripcion.plan} (${CICLOS[c.suscripcion.ciclo] ?? c.suscripcion.ciclo})` : 'Sin plan'}
                {c.suscripcion && (
                  <span className="text-muted-foreground block text-xs">
                    Del {formatFecha(c.suscripcion.inicio)} al {formatFecha(c.suscripcion.fin)}
                  </span>
                )}
              </Dato>
              <Dato titulo="Saldo">
                <span className={Number(c.saldo) > 0 ? 'text-destructive' : undefined}>
                  {Number(c.saldo) > 0 ? `Debe ${formatMoneda(c.saldo)}` : Number(c.saldo) < 0 ? `A favor ${formatMoneda(-Number(c.saldo))}` : 'Al día'}
                </span>
              </Dato>
              <Dato titulo="Módulos fuera del plan">{c.modulos_fuera_del_plan.length ? c.modulos_fuera_del_plan.join(', ') : 'Ninguno'}</Dato>
            </div>

            <Seccion titulo="Uso del plan">
              <div className="grid gap-4 sm:grid-cols-3">
                {c.uso.map((u) => (
                  <Dato key={u.recurso} titulo={u.recurso}>
                    <span className={u.maximo !== null && u.usado >= u.maximo ? 'text-destructive' : undefined}>
                      {u.usado} de {formatLimite(u.maximo)}
                    </span>
                  </Dato>
                ))}
              </div>
            </Seccion>

            <Seccion titulo="Empresas">
              <DataTable datos={c.empresas} columns={columnasEmpresas} porPagina={false} />
            </Seccion>
            <Seccion titulo="Usuarios">
              <DataTable datos={c.usuarios} columns={columnasUsuarios} porPagina={false} />
            </Seccion>
            <Seccion titulo="Suscripciones">
              <DataTable datos={c.suscripciones} columns={columnasSuscripciones} porPagina={false} />
            </Seccion>
            <Seccion titulo="Pagos">
              <Pagos cuenta={c} />
            </Seccion>
          </div>
        )}
        {c && abierto === 'datos' && <DatosDialog cuenta={c} onCerrar={() => setAbierto(null)} />}
        {c && abierto === 'vigencia' && <VigenciaDialog cuenta={c} onCerrar={() => setAbierto(null)} />}
        {c && abierto === 'pago' && <PagoDialog cuenta={c} onCerrar={() => setAbierto(null)} />}
        {c && abierto === 'dos-pasos' && (
          <ContrasenaConfirmDialog
            titulo="¿Quitar la verificación en dos pasos al propietario?"
            descripcion={`Solo si ${c.propietario?.name ?? 'el propietario'} perdió su teléfono y sus códigos de recuperación, y verificó su identidad por otro medio. Queda en la auditoría y le llega un aviso a su correo.`}
            textoConfirmar="Quitar verificación"
            onCerrar={() => setAbierto(null)}
            onConfirmar={async (password) => {
              await plataformaApi.quitarDosPasos(c.id, password)
              toast.success('Se quitó la verificación en dos pasos del propietario.')
              await queryClient.invalidateQueries({ queryKey: saasKeys.ficha(c.id) })
            }}
          />
        )}
      </DialogContent>
    </Dialog>
  )
}

function Seccion({ titulo, children }: { titulo: string; children: ReactNode }) {
  return (
    <section className="grid min-w-0 gap-2">
      <h3 className="font-semibold">{titulo}</h3>
      {children}
    </section>
  )
}

function Dato({ titulo, children }: { titulo: string; children: ReactNode }) {
  return (
    <div className="grid gap-0.5">
      <span className="text-muted-foreground text-xs">{titulo}</span>
      <span className="font-medium">{children}</span>
    </div>
  )
}

const columnasEmpresas: DataTableColumn<FichaCuenta['empresas'][number]>[] = [
  { id: 'razon_social', header: 'Empresa', movil: 'titulo', cell: ({ row: { original: e } }) => e.nombre_comercial ?? e.razon_social },
  { id: 'ruc', header: 'RUC', cell: ({ row }) => <span className="font-mono">{row.original.ruc}</span> },
  { id: 'entorno', header: 'Entorno', cell: ({ row }) => (row.original.entorno === 'production' ? 'Producción' : 'Beta') },
  { id: 'sucursales', header: 'Sucursales', alinear: 'derecha', cell: ({ row }) => row.original.sucursales },
  {
    id: 'estado',
    header: 'Estado',
    cell: ({ row }) => (
      <Badge variant={row.original.estado === 'activa' ? 'default' : 'outline'}>{row.original.estado === 'activa' ? 'Activa' : 'Inactiva'}</Badge>
    ),
  },
]

const columnasUsuarios: DataTableColumn<FichaCuenta['usuarios'][number]>[] = [
  {
    id: 'name',
    header: 'Usuario',
    movil: 'titulo',
    cell: ({ row: { original: u } }) => (
      <div className="grid leading-tight">
        <span>
          {u.name}
          {u.es_propietario && <span className="text-muted-foreground"> · propietario</span>}
        </span>
        <span className="text-muted-foreground text-xs">{u.email}</span>
      </div>
    ),
  },
  { id: 'acceso', header: 'Último ingreso', cell: ({ row }) => (row.original.ultimo_acceso_at ? formatFechaHora(row.original.ultimo_acceso_at) : 'Nunca') },
  {
    id: 'estado',
    header: 'Estado',
    cell: ({ row }) => (
      <Badge variant={row.original.estado === 'activo' ? 'default' : 'outline'}>{row.original.estado === 'activo' ? 'Activo' : 'Inactivo'}</Badge>
    ),
  },
]

const columnasSuscripciones: DataTableColumn<FichaCuenta['suscripciones'][number]>[] = [
  { id: 'plan', header: 'Plan', movil: 'titulo', cell: ({ row: { original: s } }) => `${s.plan} (${CICLOS[s.ciclo] ?? s.ciclo})` },
  { id: 'periodo', header: 'Periodo', cell: ({ row: { original: s } }) => `${formatFecha(s.inicio)} – ${formatFecha(s.fin)}` },
  { id: 'monto', header: 'Monto', alinear: 'derecha', cell: ({ row }) => formatMoneda(row.original.monto) },
  { id: 'referencia', header: 'Referencia', movil: 'ocultar', cell: ({ row }) => row.original.referencia ?? '-' },
  {
    id: 'estado',
    header: 'Estado',
    cell: ({ row }) => (
      <Badge variant={row.original.estado === 'vigente' ? 'default' : 'outline'}>{row.original.estado === 'vigente' ? 'Vigente' : 'Reemplazada'}</Badge>
    ),
  },
]

function Pagos({ cuenta }: { cuenta: FichaCuenta }) {
  const queryClient = useQueryClient()
  const [eliminar, setEliminar] = useState<Pago | null>(null)
  const columnas: DataTableColumn<Pago>[] = [
    { id: 'fecha', header: 'Fecha', cell: ({ row }) => formatFecha(row.original.fecha) },
    { id: 'monto', header: 'Monto', alinear: 'derecha', movil: 'titulo', cell: ({ row }) => formatMoneda(row.original.monto) },
    { id: 'medio', header: 'Medio', cell: ({ row }) => medio(row.original.medio) },
    { id: 'referencia', header: 'Referencia', cell: ({ row }) => row.original.referencia ?? '-' },
    { id: 'nota', header: 'Nota', movil: 'ocultar', cell: ({ row }) => row.original.nota ?? '-' },
    { id: 'registrado_por', header: 'Registró', movil: 'ocultar', cell: ({ row }) => row.original.registrado_por ?? '-' },
    {
      id: 'acciones',
      header: '',
      cell: ({ row: { original: p } }) => (
        <Button variant="ghost" size="icon-sm" aria-label={`Eliminar pago del ${formatFecha(p.fecha)}`} onClick={() => setEliminar(p)}>
          <Trash2Icon />
        </Button>
      ),
    },
  ]

  return (
    <>
      <DataTable datos={cuenta.pagos} columns={columnas} porPagina={false} />
      <ConfirmDialog
        abierto={eliminar !== null}
        onAbiertoChange={(v) => !v && setEliminar(null)}
        titulo={`¿Eliminar el pago de ${eliminar ? formatMoneda(eliminar.monto) : ''}?`}
        descripcion="Úselo para corregir un pago mal registrado: el saldo del cliente vuelve a subir. Queda en la auditoría."
        textoConfirmar="Eliminar"
        destructivo
        onConfirmar={async () => {
          if (!eliminar) return
          try {
            await plataformaApi.eliminarPago(cuenta.id, eliminar.id)
            await queryClient.invalidateQueries({ queryKey: saasKeys.plataforma })
          } catch (e) {
            toast.error(mensajeError(e))
          }
        }}
      />
    </>
  )
}

const datosSchema = z.object({
  nombre: z.string().trim().min(1, 'Campo obligatorio.').max(150),
  email: z.string().trim().email('Correo inválido.').max(150),
  telefono: z.string().trim().max(30),
})

function DatosDialog({ cuenta, onCerrar }: { cuenta: FichaCuenta; onCerrar: () => void }) {
  const form = useForm<z.infer<typeof datosSchema>>({
    resolver: zodResolver(datosSchema),
    defaultValues: { nombre: cuenta.nombre, email: cuenta.email, telefono: cuenta.telefono ?? '' },
  })
  return (
    <FormDialog
      form={form}
      queryKey={saasKeys.plataforma}
      titulo="Datos del cliente"
      descripcion="Contacto de la cuenta. El correo y la contraseña de cada usuario no cambian aquí."
      guardar={(v) => plataformaApi.actualizarCuenta(cuenta.id, { ...v, telefono: v.telefono || null })}
      onCerrar={onCerrar}
    >
      <CampoTexto control={form.control} name="nombre" label="Nombre" className="sm:col-span-2" />
      <CampoTexto control={form.control} name="email" label="Correo" type="email" />
      <CampoTexto control={form.control} name="telefono" label="Teléfono" inputMode="tel" />
    </FormDialog>
  )
}

const vigenciaSchema = z.object({ fin: z.string().min(1, 'Indique la fecha.') })

function VigenciaDialog({ cuenta, onCerrar }: { cuenta: FichaCuenta; onCerrar: () => void }) {
  const s = cuenta.suscripcion!
  const form = useForm<z.infer<typeof vigenciaSchema>>({ resolver: zodResolver(vigenciaSchema), defaultValues: { fin: s.fin } })
  return (
    <FormDialog
      form={form}
      queryKey={saasKeys.plataforma}
      titulo="Cambiar vigencia"
      descripcion={`${s.plan} (${CICLOS[s.ciclo] ?? s.ciclo}) desde el ${formatFecha(s.inicio)}. Sirve para extender la prueba, dar días de gracia o corregir la fecha; no registra cobros.`}
      guardar={(v) => plataformaApi.vigencia(cuenta.id, v.fin)}
      onCerrar={onCerrar}
    >
      <CampoTexto control={form.control} name="fin" label="Vence el (inclusive)" type="date" min={s.inicio} />
    </FormDialog>
  )
}

const pagoSchema = z.object({
  fecha: z.string().min(1, 'Indique la fecha.'),
  monto: z
    .string()
    .regex(/^\d{1,6}(\.\d{1,2})?$/, 'Monto inválido.')
    .refine((v) => Number(v) > 0, 'Mayor que 0.'),
  medio: z.string().min(1, 'Seleccione el medio.'),
  referencia: z.string().trim().max(150),
  nota: z.string().trim().max(250),
})

function PagoDialog({ cuenta, onCerrar }: { cuenta: FichaCuenta; onCerrar: () => void }) {
  const debe = Number(cuenta.saldo) > 0 ? cuenta.saldo : ''
  const form = useForm<z.infer<typeof pagoSchema>>({
    resolver: zodResolver(pagoSchema),
    defaultValues: { fecha: hoyLima(), monto: debe, medio: 'transferencia', referencia: '', nota: '' },
  })
  // Un doble clic no registra el pago dos veces. Tras un error se usa otra clave (los datos pueden cambiar).
  const clave = useRef(nuevaIdempotencyKey())
  const guardar = async (v: z.infer<typeof pagoSchema>) => {
    try {
      await plataformaApi.registrarPago(cuenta.id, { ...v, referencia: v.referencia || null, nota: v.nota || null }, clave.current)
    } catch (e) {
      clave.current = nuevaIdempotencyKey()
      throw e
    }
  }
  return (
    <FormDialog
      form={form}
      queryKey={saasKeys.plataforma}
      titulo="Registrar pago"
      descripcion={`${cuenta.nombre}${Number(cuenta.saldo) > 0 ? ` debe ${formatMoneda(cuenta.saldo)}` : ' está al día'}. El pago no cambia la vigencia: para renovar, asigne el plan.`}
      guardar={guardar}
      onCerrar={onCerrar}
    >
      <CampoTexto control={form.control} name="fecha" label="Fecha" type="date" max={hoyLima()} />
      <CampoTexto control={form.control} name="monto" label="Monto (S/)" inputMode="decimal" />
      <CampoSelect control={form.control} name="medio" label="Medio" opciones={MEDIOS_PAGO} />
      <CampoTexto control={form.control} name="referencia" label="N.º de operación" />
      <CampoTexto control={form.control} name="nota" label="Nota" className="sm:col-span-2" />
    </FormDialog>
  )
}
